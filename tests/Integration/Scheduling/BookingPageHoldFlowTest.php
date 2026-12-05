<?php

declare(strict_types=1);

namespace Tests\Integration\Scheduling;

use App\Core\Application;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Shared\Money\ArrayCurrencyCatalog;
use App\Shared\Money\Currency;
use App\Shared\Money\CurrencyCatalog;
use Tests\Integration\Support\Phase2TestCase;

/**
 * End-to-end booking page flow over HTTP (book.* host): pick a time → hold
 * it → keep it alive → book with the hold. Conflicts come back with nearby
 * alternatives, and a closed day points at the next open one.
 */
final class BookingPageHoldFlowTest extends Phase2TestCase
{
    protected bool $wrapInTransaction = false;

    private const HOST = 'book.albabook.test';

    private Application $app;
    private string $slug;
    private int $tenantId;
    private int $serviceId;
    private int $staffId;
    private string $csrf = '';
    private string $monday;
    private string $sunday;

    protected function setUp(): void
    {
        parent::setUp();
        $boot = require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $this->app = $boot([CurrencyCatalog::class => new ArrayCurrencyCatalog([new Currency('KES', 'KSh', 2)])]);

        // The app runs on the real clock: book a Monday a few weeks out.
        $monday = new \DateTimeImmutable('monday next week', new \DateTimeZone('Africa/Nairobi'));
        $this->monday = $monday->modify('+14 days')->format('Y-m-d');
        $this->sunday = $monday->modify('+13 days')->format('Y-m-d');

        $this->slug = $this->uniqueSlug('flow');
        $this->tenantId = $this->provision($this->createUser($this->uniqueEmail('flow')), $this->slug)['tenant_id'];
        $this->pdo->prepare('INSERT INTO booking_page_settings (tenant_id, is_enabled) VALUES (?, 1)
                             ON DUPLICATE KEY UPDATE is_enabled = 1')->execute([$this->tenantId]);
        $branchId = $this->insert('branches', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId, 'name' => 'CBD', 'timezone' => 'Africa/Nairobi',
        ]);
        $this->serviceId = $this->insert('services', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId, 'name' => 'Braids',
            'duration_minutes' => 60, 'price_type' => 'fixed', 'price_amount_minor' => 150000, 'currency' => 'KES',
        ]);
        $this->staffId = $this->insert('staff', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId,
            'first_name' => 'Akinyi', 'last_name' => 'O', 'display_name' => 'Akinyi',
        ]);
        $this->insert('staff_branches', ['tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'branch_id' => $branchId]);
        $this->insert('staff_services', ['tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'service_id' => $this->serviceId]);
        // Open Monday–Friday only, so Sunday is closed.
        for ($weekday = 1; $weekday <= 5; $weekday++) {
            $this->insert('staff_schedules', [
                'tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'branch_id' => $branchId,
                'weekday' => $weekday, 'starts_at' => '09:00:00', 'ends_at' => '17:00:00',
            ]);
            $this->insert('business_hours', [
                'tenant_id' => $this->tenantId, 'branch_id' => $branchId,
                'weekday' => $weekday, 'opens_at' => '09:00:00', 'closes_at' => '17:00:00',
            ]);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, json: array<string, mixed>}
     */
    private function call(string $method, string $path, array $body = []): array
    {
        $headers = ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
        $cookies = [];
        if ($this->csrf !== '') {
            $headers['X-CSRF-Token'] = $this->csrf;
            $cookies['albabook_csrf'] = $this->csrf;
        }
        $response = $this->app->handle(Request::create($method, 'http://' . self::HOST . '/' . $this->slug . $path, $body, $headers, $cookies));
        $this->csrf = $this->cookie($response, 'albabook_csrf') ?? $this->csrf;
        $json = json_decode($response->body(), true);

        return ['status' => $response->status(), 'json' => is_array($json) ? $json : []];
    }

    private function cookie(Response $response, string $name): ?string
    {
        foreach ($response->cookies() as $cookie) {
            if ($cookie->name === $name) {
                return $cookie->value;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function times(string $date): array
    {
        $r = $this->call('GET', "/availability?service={$this->serviceId}&date={$date}");
        self::assertSame(200, $r['status'], json_encode($r['json']) ?: '');

        return array_values(array_map(static fn(array $s): string => (string) $s['start_time'], $r['json']['data']['slots']));
    }

    /** @return array{status: int, json: array<string, mixed>} */
    private function hold(string $time, string $clientId, ?string $replace = null): array
    {
        return $this->call('POST', '/hold', array_filter([
            'service' => $this->serviceId, 'staff' => $this->staffId,
            'date' => $this->monday, 'time' => $time, 'client_id' => $clientId, 'replace' => $replace,
        ], static fn($v): bool => $v !== null));
    }

    public function testHoldExtendAndBookWithTheHold(): void
    {
        self::assertContains('10:00', $this->times($this->monday));

        $hold = $this->hold('10:00', 'tab-aaaaaaaa');
        self::assertSame(201, $hold['status'], json_encode($hold['json']) ?: '');
        $token = $hold['json']['data']['hold_token'];
        self::assertGreaterThan(0, $hold['json']['data']['expires_in']);

        // The held time disappears for everyone else.
        self::assertNotContains('10:00', $this->times($this->monday));

        $extended = $this->call('POST', '/hold/extend', ['hold_token' => $token]);
        self::assertSame(200, $extended['status']);
        self::assertTrue($extended['json']['data']['extended']);
        self::assertGreaterThan(0, $extended['json']['data']['expires_in']);

        $booked = $this->call('POST', '/book', [
            'service' => $this->serviceId, 'staff' => $this->staffId, 'date' => $this->monday, 'time' => '10:00',
            'name' => 'Grace Wanjiku', 'phone' => '+254712345678', 'hold_token' => $token,
            'idempotency_key' => 'flow-' . bin2hex(random_bytes(6)),
        ]);
        self::assertSame(201, $booked['status'], json_encode($booked['json']) ?: '');

        // A converted hold cannot be extended any more.
        self::assertSame(410, $this->call('POST', '/hold/extend', ['hold_token' => $token])['status']);
    }

    public function testExtensionsAreCapped(): void
    {
        $token = $this->hold('16:00', 'tab-extender')['json']['data']['hold_token'];
        for ($i = 0; $i < \App\Modules\Booking\Services\BookingHoldService::MAX_EXTENSIONS; $i++) {
            self::assertTrue($this->call('POST', '/hold/extend', ['hold_token' => $token])['json']['data']['extended']);
        }
        $spent = $this->call('POST', '/hold/extend', ['hold_token' => $token]);
        self::assertSame(200, $spent['status']);
        self::assertFalse($spent['json']['data']['extended']);
        self::assertGreaterThan(0, $spent['json']['data']['expires_in'], 'still held until it runs out');
    }

    public function testCompetingHoldGetsNearbyAlternatives(): void
    {
        self::assertSame(201, $this->hold('11:00', 'tab-first111')['status']);

        $lost = $this->hold('11:00', 'tab-second22');
        self::assertSame(409, $lost['status']);
        self::assertSame('SLOT_UNAVAILABLE', $lost['json']['error']['code']);
        $alternatives = array_column($lost['json']['error']['fields']['alternatives'], 'start_time');
        self::assertNotEmpty($alternatives);
        self::assertNotContains('11:00', $alternatives);
        self::assertContains('12:00', $alternatives); // nearest free start after the held hour
    }

    public function testChangingTheTimeReplacesTheOldHold(): void
    {
        $first = $this->hold('13:00', 'tab-changer1');
        self::assertSame(201, $first['status']);
        $second = $this->hold('14:00', 'tab-changer1', $first['json']['data']['hold_token']);
        self::assertSame(201, $second['status']);

        $times = $this->times($this->monday);
        self::assertContains('13:00', $times, 'the replaced hold is released');
        self::assertNotContains('14:00', $times);

        // Release is idempotent.
        $token = $second['json']['data']['hold_token'];
        $released = $this->call('POST', '/hold/release', ['hold_token' => $token]);
        $again = $this->call('POST', '/hold/release', ['hold_token' => $token]);
        self::assertSame([200, 200], [$released['status'], $again['status']]);
        self::assertContains('14:00', $this->times($this->monday));
    }

    public function testClosedDayPointsAtTheNextOpenDay(): void
    {
        $r = $this->call('GET', "/availability?service={$this->serviceId}&date={$this->sunday}");
        self::assertSame(200, $r['status']);
        self::assertSame([], $r['json']['data']['slots']);
        self::assertSame($this->monday, $r['json']['data']['next_available']);
    }

    public function testBookingATakenTimeWithoutAHoldOffersAlternatives(): void
    {
        self::assertSame(201, $this->hold('15:00', 'tab-blocker1')['status']);

        $r = $this->call('POST', '/book', [
            'service' => $this->serviceId, 'date' => $this->monday, 'time' => '15:00',
            'name' => 'Brian Otieno', 'phone' => '+254722000111',
        ]);
        self::assertSame(409, $r['status']);
        self::assertNotEmpty($r['json']['error']['fields']['alternatives']);
    }
}
