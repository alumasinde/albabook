<?php

declare(strict_types=1);

namespace App\Modules\Imports\Services;

use App\Core\Container;
use App\Core\Database\Database;
use App\Modules\Auth\Context\MembershipContext;
use App\Modules\Auth\Services\MembershipContextFactory;
use App\Modules\Imports\Importers\AppointmentImporter;
use App\Modules\Imports\Importers\CustomerImporter;
use App\Modules\Imports\Importers\ImportRowException;
use App\Modules\Imports\Importers\RowImporter;
use App\Modules\Imports\Importers\ServiceImporter;
use App\Modules\Imports\Importers\StaffImporter;
use App\Modules\Imports\Repositories\ImportJobRepository;
use App\Modules\Imports\Spreadsheet\SpreadsheetReader;
use App\Modules\Imports\Spreadsheet\SpreadsheetWriter;
use App\Modules\Imports\Support\ColumnGuesser;
use App\Modules\Imports\Support\ImportContext;
use App\Modules\Imports\Support\RowResult;
use App\Shared\Support\UuidFactory;
use App\Tenancy\TenantRepository;
use Psr\Log\LoggerInterface;

/**
 * Spreadsheet import workflow: upload → map columns → preview (nothing is
 * written) → run in batches. A batch is driven by the open browser tab and,
 * if the tab is closed, by the scheduler; a lease on the job row keeps the
 * two from processing the same rows.
 */
final class ImportService
{
    public const TYPES = ['customers', 'services', 'staff', 'appointments'];
    public const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    /** Rows per batch: appointments run the full booking engine per row. */
    private const BATCH = ['customers' => 250, 'services' => 250, 'staff' => 100, 'appointments' => 40];
    private const LEASE_SECONDS = 60;
    private const PREVIEW_ERRORS = 50;

    /** Permissions the importers consult, copied from the member onto the context. */
    private const CONTEXT_PERMISSIONS = [
        'customers.create', 'customers.update', 'customers.view_notes',
        'services.manage', 'staff.manage', 'appointments.create', 'appointments.override_policy',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly ImportJobRepository $jobs,
        private readonly ImportStorage $storage,
        private readonly Container $container,
        private readonly MembershipContextFactory $memberships,
        private readonly TenantRepository $tenants,
        private readonly UuidFactory $uuids,
        private readonly LoggerInterface $logger,
    ) {}

    public function importer(string $type): RowImporter
    {
        return match ($type) {
            'customers' => $this->container->get(CustomerImporter::class),
            'services' => $this->container->get(ServiceImporter::class),
            'staff' => $this->container->get(StaffImporter::class),
            'appointments' => $this->container->get(AppointmentImporter::class),
            default => throw new \InvalidArgumentException("Unknown import type {$type}."),
        };
    }

    /**
     * Parse an upload and create a job in the "mapping" state.
     *
     * @return array<string, mixed> the job row
     * @throws \App\Modules\Imports\Spreadsheet\SpreadsheetException when the file cannot be read
     */
    public function upload(int $tenantId, int $userId, string $type, string $filename, string $bytes): array
    {
        $format = self::formatOf($filename, $bytes);
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        if ($tmp === false) {
            throw new \RuntimeException('Could not store the upload.');
        }
        try {
            file_put_contents($tmp, $bytes);
            $sheet = SpreadsheetReader::read($tmp, $format);
        } finally {
            @unlink($tmp);
        }

        $uuid = $this->uuids->generate();
        $this->storage->saveSheet($tenantId, $uuid, $sheet);
        $this->jobs->insert([
            'uuid' => $uuid,
            'tenant_id' => $tenantId,
            'created_by_user_id' => $userId,
            'type' => $type,
            'status' => 'mapping',
            'original_filename' => mb_substr(basename(str_replace('\\', '/', $filename)), 0, 255),
            'file_format' => $format,
            'headers' => json_encode($sheet['headers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'total_rows' => count($sheet['rows']),
        ]);

        return $this->jobs->findByUuid($tenantId, $uuid) ?? throw new \RuntimeException('Import not found after upload.');
    }

    /**
     * What the mapping screen needs: columns, a few sample rows, the fields
     * and the suggested mapping (or the saved one).
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function mappingScreen(array $job): array
    {
        $sheet = $this->storage->loadSheet((int) $job['tenant_id'], (string) $job['uuid']);
        $fields = $this->importer((string) $job['type'])->fields();
        $saved = self::json($job['mapping'] ?? null);

        return [
            'headers' => $sheet['headers'],
            'sample' => array_slice($sheet['rows'], 0, 5),
            'fields' => array_map(static fn(array $f): array => [
                'key' => $f['key'], 'label' => $f['label'], 'required' => $f['required'], 'hint' => $f['hint'],
            ], $fields),
            'mapping' => $saved !== [] ? self::mappingList($saved, count($sheet['headers'])) : ColumnGuesser::guess($sheet['headers'], $fields),
        ];
    }

    /**
     * Check every row with the chosen mapping and save it. Writes nothing.
     *
     * @param array<string, mixed> $job
     * @param list<string> $mapping column index => field key ('' = ignore)
     * @param array{duplicates?: string, allow_outside_hours?: bool} $options
     * @return array<string, mixed> summary for the preview screen
     */
    public function preview(array $job, MembershipContext $member, array $mapping, array $options): array
    {
        $type = (string) $job['type'];
        $importer = $this->importer($type);
        $sheet = $this->storage->loadSheet((int) $job['tenant_id'], (string) $job['uuid']);
        $mapping = self::mappingList($mapping, count($sheet['headers']));
        $missing = $this->missingRequired($importer, $mapping, $type);
        if ($missing !== []) {
            return ['ok' => false, 'missing' => $missing];
        }

        $options = [
            'duplicates' => ($options['duplicates'] ?? 'skip') === 'update' && $type !== 'appointments' ? 'update' : 'skip',
            'allow_outside_hours' => $type === 'appointments' && !empty($options['allow_outside_hours']),
        ];
        $context = $this->context((int) $job['tenant_id'], $member, $options);
        $importer->begin($context);

        $counts = ['new' => 0, 'update' => 0, 'duplicate' => 0, 'invalid' => 0];
        $errors = [];
        $seen = [];
        $examples = [];
        foreach ($sheet['rows'] as $i => $cells) {
            $result = $importer->check(self::values($cells, $mapping), $context);
            $rowNumber = $i + 2; // +1 for the header, +1 for 1-based rows
            if ($result->error !== null) {
                $counts['invalid']++;
                if (count($errors) < self::PREVIEW_ERRORS) {
                    $errors[] = ['row' => $rowNumber, 'reason' => $result->error];
                }
                continue;
            }
            $inFile = $result->duplicateOf !== null && isset($seen[$result->duplicateOf]);
            if ($result->duplicateOf !== null) {
                $seen[$result->duplicateOf] ??= $rowNumber;
            }
            if ($result->existingId !== null || $inFile) {
                $counts[$options['duplicates'] === 'update' ? 'update' : 'duplicate']++;
            } else {
                $counts['new']++;
            }
            if (count($examples) < 3) {
                $examples[] = ['row' => $rowNumber, 'values' => self::display($result)];
            }
        }

        $this->jobs->saveMapping((int) $job['tenant_id'], (int) $job['id'], array_map('strval', $mapping), $options);

        return [
            'ok' => true,
            'total' => count($sheet['rows']),
            'counts' => $counts,
            'errors' => $errors,
            'more_errors' => max(0, $counts['invalid'] - count($errors)),
            'examples' => $examples,
            'options' => $options,
        ];
    }

    /** @param array<string, mixed> $job */
    public function start(array $job): bool
    {
        return $this->jobs->queue((int) $job['tenant_id'], (int) $job['id']);
    }

    /**
     * Process the next batch if this caller can take the lease. Returns the
     * job row afterwards (also when another runner holds the lease).
     *
     * @return array<string, mixed>|null
     */
    public function runBatch(int $jobId, int $maxSeconds = 20): ?array
    {
        if (!$this->jobs->acquire($jobId, self::LEASE_SECONDS)) {
            return $this->jobs->findById($jobId);
        }
        $job = $this->jobs->findById($jobId);
        if ($job === null) {
            return null;
        }
        $tenantId = (int) $job['tenant_id'];
        $uuid = (string) $job['uuid'];

        try {
            $member = $job['created_by_user_id'] !== null
                ? $this->memberships->build((int) $job['created_by_user_id'], $tenantId)
                : null;
            $importer = $this->importer((string) $job['type']);
            if ($member === null || !$member->can($importer->permission())) {
                $this->jobs->finish($jobId, 'failed', 'The person who started this import no longer has permission to finish it.');
                $this->storage->deleteSheet($tenantId, $uuid);

                return $this->jobs->findById($jobId);
            }

            $sheet = $this->storage->loadSheet($tenantId, $uuid);
            $mapping = self::mappingList(self::json($job['mapping']), count($sheet['headers']));
            $options = self::json($job['options']);
            $context = $this->context($tenantId, $member, $options);
            $importer->begin($context);

            $deadline = microtime(true) + $maxSeconds;
            $from = (int) $job['processed_rows'];
            $to = min(count($sheet['rows']), $from + self::BATCH[(string) $job['type']]);
            for ($i = $from; $i < $to && microtime(true) < $deadline; $i++) {
                $this->processRow($jobId, $tenantId, $uuid, $i, $sheet['rows'][$i], $mapping, $importer, $context);
            }

            if ($i >= count($sheet['rows'])) {
                $this->jobs->finish($jobId, 'completed');
                $this->storage->deleteSheet($tenantId, $uuid);
            } else {
                $this->jobs->release($jobId);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Import batch failed', ['import' => $uuid, 'exception' => $e]);
            $this->jobs->finish($jobId, 'failed', 'The import stopped unexpectedly. Rows already imported are kept; upload the skipped rows file to continue.');
        }

        return $this->jobs->findById($jobId);
    }

    /** Scheduler entry: continue imports whose browser tab went away. */
    public function sweep(int $limit = 3, int $maxSeconds = 20): int
    {
        $done = 0;
        foreach ($this->jobs->pendingIds($limit) as $jobId) {
            $before = $this->jobs->findById($jobId);
            $after = $this->runBatch($jobId, $maxSeconds);
            if ($before !== null && $after !== null) {
                $done += (int) $after['processed_rows'] - (int) $before['processed_rows'];
            }
        }

        return $done;
    }

    /** Delete files of imports finished more than $days ago (privacy). */
    public function pruneFiles(int $days = 30): int
    {
        $pruned = 0;
        foreach ($this->jobs->expiredFiles($days) as $job) {
            $this->storage->deleteAll((int) $job['tenant_id'], (string) $job['uuid']);
            $this->jobs->markFilesPurged((int) $job['id']);
            $pruned++;
        }

        return $pruned;
    }

    /** @param array<string, mixed> $job */
    public function cancel(array $job): bool
    {
        $cancelled = $this->jobs->cancel((int) $job['tenant_id'], (int) $job['id']);
        if ($cancelled) {
            $this->storage->deleteSheet((int) $job['tenant_id'], (string) $job['uuid']);
        }

        return $cancelled;
    }

    /**
     * Skipped rows with the original columns plus "Row" and "Problem", ready
     * to fix and upload again.
     *
     * @param array<string, mixed> $job
     */
    public function skippedFile(array $job, string $format): string
    {
        $headers = self::json($job['headers']);
        $rows = [array_merge(['Row', 'Problem'], array_map('strval', array_values($headers)))];
        foreach ($this->storage->skipped((int) $job['tenant_id'], (string) $job['uuid']) as $skipped) {
            $rows[] = array_merge([(string) $skipped['row'], $skipped['reason']], $skipped['cells']);
        }

        return $format === 'xlsx' ? SpreadsheetWriter::xlsx($rows, 'Skipped rows') : SpreadsheetWriter::csv($rows);
    }

    /** Blank template with the right headers and one example row. */
    public function template(string $type, string $format): string
    {
        $fields = $this->importer($type)->fields();
        if (in_array($type, ['customers', 'staff'], true)) {
            // Templates use one name column; first/last stay available for mapping.
            $fields = array_values(array_filter($fields, static fn(array $f): bool => !in_array($f['key'], ['first_name', 'last_name'], true)));
        }
        $rows = [
            array_map(static fn(array $f): string => $f['label'], $fields),
            array_map(static fn(array $f): string => $f['example'], $fields),
        ];

        return $format === 'xlsx' ? SpreadsheetWriter::xlsx($rows, ucfirst($type)) : SpreadsheetWriter::csv($rows);
    }

    /**
     * @param list<string> $cells
     * @param list<string> $mapping
     */
    private function processRow(int $jobId, int $tenantId, string $uuid, int $index, array $cells, array $mapping, RowImporter $importer, ImportContext $context): void
    {
        $rowNumber = $index + 2;
        $result = $importer->check(self::values($cells, $mapping), $context);
        $reason = null;
        if ($result->error !== null) {
            $reason = $result->error;
        } elseif ($result->existingId !== null && (!$context->updateDuplicates || $importer instanceof AppointmentImporter)) {
            $reason = $importer instanceof AppointmentImporter ? 'Already imported' : 'Already in AlbaBook — skipped';
        }

        if ($reason !== null) {
            $this->storage->appendSkipped($tenantId, $uuid, $rowNumber, $cells, $reason);
            $this->jobs->advance($jobId, $index + 1, 'skipped', true);

            return;
        }

        if ($importer->ownsTransaction()) {
            try {
                $outcome = $importer->commit($result, $context);
            } catch (ImportRowException $e) {
                $this->storage->appendSkipped($tenantId, $uuid, $rowNumber, $cells, $e->getMessage());
                $this->jobs->advance($jobId, $index + 1, 'skipped', true);

                return;
            }
            if ($outcome === 'skipped') {
                $this->storage->appendSkipped($tenantId, $uuid, $rowNumber, $cells, 'Already imported');
            }
            $this->jobs->advance($jobId, $index + 1, $outcome, $outcome === 'skipped');

            return;
        }

        try {
            // The row and the progress counter commit together: a crash can
            // never import a row twice or count a row that was rolled back.
            $this->db->transaction(function () use ($importer, $result, $context, $jobId, $index): void {
                $outcome = $importer->commit($result, $context);
                $this->jobs->advance($jobId, $index + 1, $outcome, false);
            });
        } catch (ImportRowException $e) {
            $this->storage->appendSkipped($tenantId, $uuid, $rowNumber, $cells, $e->getMessage());
            $this->jobs->advance($jobId, $index + 1, 'skipped', true);
        }
    }

    /**
     * @param array<int|string, mixed> $options
     */
    private function context(int $tenantId, MembershipContext $member, array $options): ImportContext
    {
        $tenant = $this->tenants->findById($tenantId) ?? throw new \RuntimeException('Business not found.');

        return new ImportContext(
            tenantId: $tenantId,
            timezone: (string) $tenant['timezone'],
            currency: (string) $tenant['currency'],
            userId: $member->userId,
            branchIds: $member->branchIds,
            permissions: array_values(array_filter(self::CONTEXT_PERMISSIONS, $member->can(...))),
            updateDuplicates: ($options['duplicates'] ?? 'skip') === 'update',
            allowOutsideHours: !empty($options['allow_outside_hours']),
        );
    }

    /**
     * Labels of required fields that no column is mapped to.
     *
     * @param list<string> $mapping
     * @return list<string>
     */
    private function missingRequired(RowImporter $importer, array $mapping, string $type): array
    {
        $missing = [];
        foreach ($importer->fields() as $field) {
            if ($field['required'] && !in_array($field['key'], $mapping, true)) {
                $missing[] = $field['label'];
            }
        }
        if (in_array($type, ['customers', 'staff'], true)
            && !in_array('full_name', $mapping, true) && !in_array('first_name', $mapping, true)) {
            $missing[] = 'Full name (or First name)';
        }
        if ($type === 'customers' && !in_array('phone', $mapping, true) && !in_array('email', $mapping, true)) {
            $missing[] = 'Phone or Email';
        }

        return $missing;
    }

    /**
     * @param list<string> $cells
     * @param list<string> $mapping
     * @return array<string, string>
     */
    private static function values(array $cells, array $mapping): array
    {
        $values = [];
        foreach ($mapping as $column => $field) {
            if ($field !== '') {
                $values[$field] = (string) ($cells[$column] ?? '');
            }
        }

        return $values;
    }

    /**
     * A cleaned row as the owner will see it in the preview examples.
     *
     * @return array<string, string>
     */
    private static function display(RowResult $result): array
    {
        $out = [];
        foreach ($result->data as $key => $value) {
            if (is_scalar($value) && !in_array($key, ['idempotency_key', 'branches_given', 'services_given', 'timezone', 'branch_id', 'service_id', 'staff_id'], true)) {
                $out[$key] = (string) $value;
            } elseif ($key === 'customer' && is_array($value)) {
                foreach ($value as $k => $v) {
                    $out['customer_' . $k] = (string) $v;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $mapping
     * @return list<string>
     */
    private static function mappingList(array $mapping, int $width): array
    {
        $list = [];
        for ($i = 0; $i < $width; $i++) {
            $field = $mapping[$i] ?? $mapping[(string) $i] ?? '';
            $list[] = is_string($field) && preg_match('/^[a-z_]{0,40}$/', $field) === 1 ? $field : '';
        }

        return $list;
    }

    /** @return array<int|string, mixed> */
    private static function json(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function formatOf(string $filename, string $bytes): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return 'xlsx';
        }
        if ($extension === 'xls' || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            throw new \App\Modules\Imports\Spreadsheet\SpreadsheetException('Old Excel (.xls) files are not supported. In Excel choose File → Save As → Excel Workbook (.xlsx) and upload that.');
        }

        return 'csv';
    }
}
