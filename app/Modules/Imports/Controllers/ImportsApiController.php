<?php

declare(strict_types=1);

namespace App\Modules\Imports\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Auth\Context\MembershipContext;
use App\Modules\Imports\Repositories\ImportJobRepository;
use App\Modules\Imports\Services\ImportService;
use App\Modules\Imports\Spreadsheet\SpreadsheetException;
use App\Shared\Http\ApiResponse;
use App\Shared\Security\RateLimiter;
use App\Tenancy\TenantContext;

/**
 * Spreadsheet import API (dashboard). The upload is the raw file body
 * (`POST /api/imports?type=customers&filename=clients.xlsx`), so no
 * multipart parsing is involved; every other call is JSON.
 */
final class ImportsApiController
{
    private const UPLOADS_PER_HOUR = 30;

    public function __construct(
        private readonly ImportService $imports,
        private readonly ImportJobRepository $jobs,
        private readonly RateLimiter $limiter,
    ) {}

    /** Recent imports for the history list.
     * @param array<string, string> $params */
    public function list(Request $request, array $params): Response
    {
        [$tenant, $member] = $this->context($request);
        $rows = array_values(array_filter(
            $this->jobs->recent($tenant->tenantId),
            // Uploads that were never started are not history, just abandoned drafts.
            fn(array $job): bool => !in_array($job['status'], ['mapping', 'ready'], true)
                && $this->allowed($member, (string) $job['type']),
        ));

        return ApiResponse::ok(['imports' => array_map(self::present(...), $rows)]);
    }

    /** @param array<string, string> $params */
    public function upload(Request $request, array $params): Response
    {
        [$tenant, $member] = $this->context($request);
        $type = (string) $request->query('type', '');
        if (!in_array($type, ImportService::TYPES, true)) {
            return ApiResponse::error('VALIDATION', 'Choose what to import.', 422, ['type' => 'Choose what to import.']);
        }
        if (!$this->allowed($member, $type)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have permission to import ' . $type . '.', 403);
        }
        if (!$this->limiter->hit('import-upload:' . $tenant->tenantId, self::UPLOADS_PER_HOUR, 3600)->allowed) {
            return ApiResponse::error('RATE_LIMITED', 'Too many uploads. Try again in a while.', 429);
        }

        $bytes = $request->rawBody();
        if ($bytes === '') {
            return ApiResponse::error('VALIDATION', 'Choose a file to upload.', 422, ['file' => 'Choose a file to upload.']);
        }
        if (strlen($bytes) > ImportService::MAX_UPLOAD_BYTES) {
            return ApiResponse::error('VALIDATION', 'The file is larger than 5 MB. Split it into smaller files.', 422, ['file' => 'File is too large.']);
        }
        $filename = trim((string) $request->query('filename', 'upload.csv'));
        if (!preg_match('/\.(csv|xlsx|txt|xls)$/i', $filename)) {
            return ApiResponse::error('VALIDATION', 'Upload an Excel (.xlsx) or CSV file.', 422, ['file' => 'Upload an .xlsx or .csv file.']);
        }

        try {
            $job = $this->imports->upload($tenant->tenantId, $member->userId, $type, $filename, $bytes);
        } catch (SpreadsheetException $e) {
            return ApiResponse::error('UNREADABLE_FILE', $e->getMessage(), 422, ['file' => $e->getMessage()]);
        }

        return ApiResponse::ok(['import' => self::present($job), 'mapping' => $this->imports->mappingScreen($job)], 201);
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        $data = ['import' => self::present($job)];
        if (in_array($job['status'], ['mapping', 'ready'], true)) {
            try {
                $data['mapping'] = $this->imports->mappingScreen($job);
            } catch (\RuntimeException $e) {
                return ApiResponse::error('UNREADABLE_FILE', $e->getMessage(), 410);
            }
        }

        return ApiResponse::ok($data);
    }

    /** @param array<string, string> $params */
    public function preview(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        if (!in_array($job['status'], ['mapping', 'ready'], true)) {
            return ApiResponse::error('IMPORT_STARTED', 'This import has already started.', 409);
        }
        $body = $request->body();
        $mapping = is_array($body['mapping'] ?? null) ? array_values(array_map(static fn($v): string => is_string($v) ? $v : '', $body['mapping'])) : [];
        $options = is_array($body['options'] ?? null) ? $body['options'] : [];

        try {
            $summary = $this->imports->preview($job, $member, $mapping, [
                'duplicates' => is_string($options['duplicates'] ?? null) ? $options['duplicates'] : 'skip',
                'allow_outside_hours' => !empty($options['allow_outside_hours']),
            ]);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('UNREADABLE_FILE', $e->getMessage(), 410);
        }
        if ($summary['ok'] === false) {
            return ApiResponse::error('MAPPING_INCOMPLETE', 'Match a column to: ' . implode(', ', $summary['missing']) . '.', 422, ['mapping' => $summary['missing']]);
        }

        return ApiResponse::ok(['preview' => $summary]);
    }

    /** @param array<string, string> $params */
    public function start(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        if ($job['status'] !== 'ready' || !$this->imports->start($job)) {
            return ApiResponse::error('IMPORT_NOT_READY', 'Check the preview before starting the import.', 409);
        }
        $updated = $this->imports->runBatch((int) $job['id'], 8) ?? $job;

        return ApiResponse::ok(['import' => self::present($updated)]);
    }

    /** Runs the next batch while the page is open; safe to call repeatedly.
     * @param array<string, string> $params */
    public function continue(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        if (in_array($job['status'], ['queued', 'running'], true)) {
            $job = $this->imports->runBatch((int) $job['id'], 8) ?? $job;
        }

        return ApiResponse::ok(['import' => self::present($job)]);
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        $this->imports->cancel($job);

        return ApiResponse::ok(['import' => self::present($this->jobs->findById((int) $job['id']) ?? $job)]);
    }

    /** @param array<string, string> $params */
    public function skipped(Request $request, array $params): Response
    {
        [$tenant, $member, $job] = $this->job($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        $format = ($params['format'] ?? 'csv') === 'xlsx' ? 'xlsx' : 'csv';
        $base = (string) preg_replace('/\.[^.]+$/', '', (string) $job['original_filename']);
        $name = preg_replace('/[^A-Za-z0-9 _.-]+/', '', $base) . ' - skipped rows.' . $format;

        return self::download($this->imports->skippedFile($job, $format), $name, $format);
    }

    /** @param array<string, string> $params */
    public function template(Request $request, array $params): Response
    {
        [, $member] = $this->context($request);
        $type = (string) ($params['type'] ?? '');
        if (!in_array($type, ImportService::TYPES, true) || !$this->allowed($member, $type)) {
            return ApiResponse::error('NOT_FOUND', 'Template not found.', 404);
        }
        $format = ($params['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx';

        return self::download($this->imports->template($type, $format), 'AlbaBook ' . $type . ' template.' . $format, $format);
    }

    private static function download(string $bytes, string $filename, string $format): Response
    {
        $type = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=utf-8';

        return (new Response($bytes, 200, ['Content-Type' => $type]))
            ->withHeader('Content-Disposition', 'attachment; filename="' . str_replace('"', '', $filename) . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    private function allowed(MembershipContext $member, string $type): bool
    {
        return $member->can($this->imports->importer($type)->permission());
    }

    /**
     * @param array<string, string> $params
     * @return array{0: TenantContext, 1: MembershipContext, 2: array<string, mixed>|Response}
     */
    private function job(Request $request, array $params): array
    {
        [$tenant, $member] = $this->context($request);
        $job = $this->jobs->findByUuid($tenant->tenantId, (string) ($params['uuid'] ?? ''));
        if ($job === null || !$this->allowed($member, (string) $job['type'])) {
            return [$tenant, $member, ApiResponse::error('NOT_FOUND', 'Import not found.', 404)];
        }

        return [$tenant, $member, $job];
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function present(array $job): array
    {
        $total = (int) $job['total_rows'];

        return [
            'uuid' => (string) $job['uuid'],
            'type' => (string) $job['type'],
            'status' => (string) $job['status'],
            'filename' => (string) $job['original_filename'],
            'total' => $total,
            'processed' => (int) $job['processed_rows'],
            'created' => (int) $job['created_count'],
            'updated' => (int) $job['updated_count'],
            'skipped' => (int) $job['skipped_count'],
            'progress' => $total > 0 ? (int) floor((int) $job['processed_rows'] * 100 / $total) : 100,
            'has_skipped_file' => (bool) $job['has_error_file'],
            'error' => $job['error_message'] !== null ? (string) $job['error_message'] : null,
            'created_at' => (string) $job['created_at'],
            'finished_at' => $job['finished_at'] !== null ? (string) $job['finished_at'] : null,
        ];
    }

    /** @return array{0: TenantContext, 1: MembershipContext} */
    private function context(Request $request): array
    {
        $tenant = $request->attribute('tenant');
        $member = $request->attribute('membership');
        if (!$tenant instanceof TenantContext || !$member instanceof MembershipContext) {
            throw new \LogicException('Tenant context required.');
        }

        return [$tenant, $member];
    }
}
