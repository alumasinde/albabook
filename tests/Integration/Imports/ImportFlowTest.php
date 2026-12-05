<?php

declare(strict_types=1);

namespace Tests\Integration\Imports;

use App\Core\Application;
use App\Modules\Auth\Context\MembershipContext;
use App\Modules\Auth\Services\MembershipContextFactory;
use App\Modules\Imports\Services\ImportService;
use App\Modules\Imports\Spreadsheet\SpreadsheetException;
use App\Modules\Imports\Spreadsheet\SpreadsheetReader;
use App\Modules\Imports\Spreadsheet\SpreadsheetWriter;
use Tests\Integration\Support\Phase2TestCase;
use Tests\Support\ArrayCurrencyCatalog;

/**
 * Spreadsheet import end to end on a real database: upload → guessed
 * mapping → preview (no writes) → batched run → counts and skipped-rows file.
 */
final class ImportFlowTest extends Phase2TestCase
{
    protected bool $wrapInTransaction = false;

    private Application $app;
    private ImportService $imports;
    private int $tenantId;
    private int $userId;
    private int $branchId;
    private MembershipContext $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $boot = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $boot([\App\Shared\Money\CurrencyCatalog::class => new ArrayCurrencyCatalog([new \App\Shared\Money\Currency('KES', 'KSh', 2)])]);
        $this->imports = $this->app->container()->get(ImportService::class);

        $this->userId = $this->createUser($this->uniqueEmail('importer'));
        $this->tenantId = $this->provision($this->userId)['tenant_id'];
        $this->branchId = $this->insert('branches', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId, 'name' => 'Westlands', 'timezone' => 'Africa/Nairobi',
        ]);
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $this->insert('business_hours', [
                'tenant_id' => $this->tenantId, 'branch_id' => $this->branchId,
                'weekday' => $weekday, 'opens_at' => '08:00:00', 'closes_at' => '18:00:00',
            ]);
        }
        $owner = $this->app->container()->get(MembershipContextFactory::class)->build($this->userId, $this->tenantId);
        self::assertNotNull($owner);
        $this->owner = $owner;
    }

    /**
     * @param list<list<string>> $rows header first
     * @return array<string, mixed> job
     */
    private function upload(string $type, array $rows, string $format = 'csv'): array
    {
        $bytes = $format === 'xlsx' ? SpreadsheetWriter::xlsx($rows) : SpreadsheetWriter::csv($rows);

        return $this->imports->upload($this->tenantId, $this->userId, $type, 'file.' . $format, $bytes);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed> finished job
     */
    private function runImport(array $job): array
    {
        $fresh = $this->app->container()->get(\App\Modules\Imports\Repositories\ImportJobRepository::class)->findById((int) $job['id']);
        self::assertNotNull($fresh);
        self::assertTrue($this->imports->start($fresh));
        for ($i = 0; $i < 50; $i++) {
            $fresh = $this->imports->runBatch((int) $job['id']);
            self::assertNotNull($fresh);
            if (!in_array($fresh['status'], ['queued', 'running'], true)) {
                return $fresh;
            }
        }
        self::fail('Import did not finish.');
    }

    /**
     * @param array<string, mixed> $job
     * @return list<list<string>>
     */
    private function skippedRows(array $job): array
    {
        $path = tempnam(sys_get_temp_dir(), 'skp');
        self::assertIsString($path);
        file_put_contents($path, $this->imports->skippedFile($job, 'xlsx'));
        $sheet = SpreadsheetReader::read($path, 'xlsx');
        unlink($path);

        return $sheet['rows'];
    }

    private function scalar(string $sql, int ...$params): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public function testCustomersFromExcelWithGuessedColumnsDuplicatesAndBadRows(): void
    {
        $this->insert('customers', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId,
            'first_name' => 'Existing', 'last_name' => 'Client', 'phone_e164' => '+254700000001', 'email' => 'keep@example.com',
        ]);

        $job = $this->upload('customers', [
            ['Jina', 'Phone No.', 'Barua pepe', 'Maelezo'],
            ['Grace Wanjiku', '0712 345 678', 'grace@example.com', 'Allergic to latex'],
            ['Brian Otieno', '254722000111', '', ''],
            ['Grace W. (again)', '+254 712 345 678', '', ''],     // same phone as row 2
            ['Existing Client', '0700 000 001', '', 'VIP'],          // already in AlbaBook
            ['No Contact', '', '', ''],
            ['Bad Phone', '0712', '', ''],
            ['', '0733 000 000', '', ''],
        ], 'xlsx');

        $screen = $this->imports->mappingScreen($job);
        self::assertSame(['full_name', 'phone', 'email', 'notes'], $screen['mapping']);

        $preview = $this->imports->preview($job, $this->owner, $screen['mapping'], ['duplicates' => 'skip']);
        self::assertTrue($preview['ok']);
        self::assertSame(['new' => 2, 'update' => 0, 'duplicate' => 2, 'invalid' => 3], $preview['counts']);
        self::assertSame([
            ['row' => 6, 'reason' => 'No phone or email'],
            ['row' => 7, 'reason' => 'Phone "0712" is not a valid number'],
            ['row' => 8, 'reason' => 'No name'],
        ], $preview['errors']);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', $this->tenantId), 'preview writes nothing');

        $done = $this->runImport($job);
        self::assertSame('completed', $done['status']);
        self::assertSame([2, 0, 5], [(int) $done['created_count'], (int) $done['updated_count'], (int) $done['skipped_count']]);
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', $this->tenantId));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM customer_match_keys WHERE tenant_id = ? AND match_value = '+254712345678'", $this->tenantId), 'booking flow will recognise her');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND notes = 'Allergic to latex' AND last_name = 'Wanjiku'", $this->tenantId));

        $skipped = $this->skippedRows($done);
        self::assertSame(['4', 'Already in AlbaBook — skipped', 'Grace W. (again)', '+254 712 345 678', '', ''], $skipped[0]);
        self::assertSame(['6', 'No phone or email', 'No Contact', '', '', ''], $skipped[2]);
        self::assertCount(5, $skipped);
    }

    public function testUpdatingDuplicatesFillsInButNeverBlanksOut(): void
    {
        $this->insert('customers', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId,
            'first_name' => 'Mary', 'last_name' => 'Achieng', 'phone_e164' => '+254711111111', 'email' => 'mary@example.com', 'notes' => 'Old note',
        ]);
        $job = $this->upload('customers', [
            ['First name', 'Surname', 'Mobile', 'Email', 'Notes'],
            ['Mary', '', '0711 111 111', '', 'Prefers Saturdays'],
        ]);
        $preview = $this->imports->preview($job, $this->owner, ['first_name', 'last_name', 'phone', 'email', 'notes'], ['duplicates' => 'update']);
        self::assertSame(1, $preview['counts']['update']);

        $done = $this->runImport($job);
        self::assertSame(1, (int) $done['updated_count']);
        $row = $this->pdo->query("SELECT last_name, email, notes FROM customers WHERE tenant_id = {$this->tenantId}")->fetch();
        self::assertSame(['last_name' => 'Achieng', 'email' => 'mary@example.com', 'notes' => 'Prefers Saturdays'], $row);
    }

    public function testServicesWithPriceFormatsCategoriesAndRanges(): void
    {
        $job = $this->upload('services', [
            ['Huduma', 'Bei', 'Muda', 'Aina'],
            ['Box braids', 'KSh 2,500', '2h 30m', 'Hair'],
            ['Manicure', 'from 800', '45', 'Nails'],
            ['Facial', '1500-3000', '1:00', 'Hair'],
            ['Massage', 'free', '60', ''],
            ['Quick trim', '300', '2', ''],
        ]);
        $mapping = $this->imports->mappingScreen($job)['mapping'];
        self::assertSame(['name', 'price', 'duration', 'category'], $mapping);

        $done = $this->runImport($this->withPreview($job, $mapping));
        self::assertSame([3, 2], [(int) $done['created_count'], (int) $done['skipped_count']]);
        $services = $this->pdo->query("SELECT name, price_type, price_amount_minor, min_amount_minor, max_amount_minor, duration_minutes
            FROM services WHERE tenant_id = {$this->tenantId} ORDER BY name")->fetchAll();
        self::assertSame([
            ['name' => 'Box braids', 'price_type' => 'fixed', 'price_amount_minor' => 250000, 'min_amount_minor' => null, 'max_amount_minor' => null, 'duration_minutes' => 150],
            ['name' => 'Facial', 'price_type' => 'range', 'price_amount_minor' => null, 'min_amount_minor' => 150000, 'max_amount_minor' => 300000, 'duration_minutes' => 60],
            ['name' => 'Manicure', 'price_type' => 'from', 'price_amount_minor' => null, 'min_amount_minor' => 80000, 'max_amount_minor' => null, 'duration_minutes' => 45],
        ], $services);
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM service_categories WHERE tenant_id = ?', $this->tenantId), 'Hair created once');
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM service_branches WHERE tenant_id = ?', $this->tenantId));
    }

    public function testStaffGetServicesAndBusinessHoursAndAppointmentsBookWithoutClashes(): void
    {
        $this->runImport($this->withPreview($job = $this->upload('services', [
            ['Service', 'Price', 'Duration'], ['Box braids', '2500', '120'], ['Manicure', '800', '45'],
        ]), $this->imports->mappingScreen($job)['mapping']));

        $staffJob = $this->upload('staff', [
            ['Name', 'Phone', 'Services'],
            ['Amina Otieno', '0722 000 111', 'Box braids, Manicure'],
            ['Peter Kamau', '', 'Pedicure'],
        ]);
        $done = $this->runImport($this->withPreview($staffJob, $this->imports->mappingScreen($staffJob)['mapping']));
        self::assertSame([1, 1], [(int) $done['created_count'], (int) $done['skipped_count']]);
        self::assertSame('Unknown service "Pedicure" — import or add it first', $this->skippedRows($done)[0][1]);
        self::assertSame(7, $this->scalar('SELECT COUNT(*) FROM staff_schedules WHERE tenant_id = ?', $this->tenantId), 'works the branch hours');
        self::assertSame('Amina O.', $this->pdo->query("SELECT display_name FROM staff WHERE tenant_id = {$this->tenantId}")->fetchColumn());

        $day = (new \DateTimeImmutable('+10 days', new \DateTimeZone('Africa/Nairobi')))->format('d/m/Y');
        $rows = [
            ['Date', 'Time', 'Service', 'Client', 'Phone', 'Stylist'],
            [$day, '10:00', 'Box braids', 'Grace Wanjiku', '0712345678', 'Amina O.'],
            [$day, '11:00', 'Manicure', 'Brian Otieno', '0722333444', 'Amina'],   // clashes with the braids
            [$day, '2:00 PM', 'Manicure', 'Faith Njeri', '0733555666', ''],     // any staff
            ['01/01/2020', '10:00', 'Manicure', 'Old Booking', '0700111222', ''],
        ];
        $apptJob = $this->upload('appointments', $rows);
        $mapping = $this->imports->mappingScreen($apptJob)['mapping'];
        self::assertSame(['date', 'time', 'service', 'customer_name', 'phone', 'staff'], $mapping);
        $done = $this->runImport($this->withPreview($apptJob, $mapping));
        self::assertSame([2, 2], [(int) $done['created_count'], (int) $done['skipped_count']]);
        $reasons = array_column($this->skippedRows($done), 1);
        self::assertSame('Clashes with another booking for that staff member', $reasons[0]);
        self::assertStringContainsString('has already passed', $reasons[1]);

        self::assertSame(2, $this->scalar("SELECT COUNT(*) FROM appointments WHERE tenant_id = ? AND booking_source = 'import'", $this->tenantId));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM notification_queue WHERE tenant_id = ?', $this->tenantId), 'no second confirmation');
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', $this->tenantId), 'customers created by the booking engine');

        // Uploading the same file again books nothing twice.
        $again = $this->upload('appointments', $rows);
        $preview = $this->imports->preview($again, $this->owner, $mapping, []);
        self::assertSame(2, $preview['counts']['duplicate']);
        $done = $this->runImport($again);
        self::assertSame(0, (int) $done['created_count']);
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM appointments WHERE tenant_id = ?', $this->tenantId));
    }

    public function testMissingRequiredColumnsAreReportedBeforeAnythingRuns(): void
    {
        $job = $this->upload('services', [['Service', 'Notes'], ['Cut', 'x']]);
        $preview = $this->imports->preview($job, $this->owner, ['name', ''], []);
        self::assertFalse($preview['ok']);
        self::assertSame(['Price', 'Duration'], $preview['missing']);
        self::assertFalse($this->imports->start($job), 'cannot start without a successful preview');
    }

    public function testOldXlsAndEmptyFilesAreRejectedWithAClearMessage(): void
    {
        try {
            $this->imports->upload($this->tenantId, $this->userId, 'customers', 'old.xls', "\xD0\xCF\x11\xE0" . str_repeat("\0", 100));
            self::fail('xls must be rejected');
        } catch (SpreadsheetException $e) {
            self::assertStringContainsString('Save As', $e->getMessage());
        }
        $this->expectException(SpreadsheetException::class);
        $this->imports->upload($this->tenantId, $this->userId, 'customers', 'empty.csv', "\n\n");
    }

    public function testTheSchedulerFinishesAnImportWhoseTabWasClosed(): void
    {
        $rows = [['Name', 'Phone']];
        for ($i = 0; $i < 300; $i++) {
            $rows[] = ['Client ' . $i, sprintf('07%08d', 10000000 + $i)];
        }
        $job = $this->withPreview($this->upload('customers', $rows), ['full_name', 'phone']);
        self::assertTrue($this->imports->start($job));
        // Nobody calls runBatch from a browser: the scheduler sweep does it.
        for ($i = 0; $i < 5 && $this->scalar("SELECT COUNT(*) FROM import_jobs WHERE id = ? AND status = 'completed'", (int) $job['id']) === 0; $i++) {
            $this->imports->sweep(10);
        }
        self::assertSame(300, $this->scalar('SELECT created_count FROM import_jobs WHERE id = ?', (int) $job['id']));
        self::assertSame(300, $this->scalar('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', $this->tenantId));
    }

    /**
     * @param array<string, mixed> $job
     * @param list<string> $mapping
     * @return array<string, mixed>
     */
    private function withPreview(array $job, array $mapping): array
    {
        $preview = $this->imports->preview($job, $this->owner, $mapping, []);
        self::assertTrue($preview['ok'], json_encode($preview) ?: '');

        return $job;
    }
}
