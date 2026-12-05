<?php

declare(strict_types=1);

namespace Tests\Integration\Scheduling;

use App\Core\Config\Config;
use App\Modules\Appointments\Repositories\AppointmentRepository;
use App\Modules\Appointments\Services\TransitionException;
use App\Modules\Booking\Repositories\BookingHoldRepository;
use App\Modules\Booking\Repositories\BookingPageRepository;
use App\Modules\Booking\Services\AvailabilityService;
use App\Modules\Booking\Services\BookingHoldService;
use App\Shared\Time\DateTimeService;
use Tests\Integration\Support\Phase2TestCase;

/**
 * The public slot grid must only offer times the hold/booking path will
 * accept. Both reserve the buffer-inclusive range, so the grid has to account
 * for the service's own buffers — otherwise customers pick a time, fill in
 * their details, and get SLOT_UNAVAILABLE.
 */
final class AvailabilityBufferTest extends Phase2TestCase
{
    protected bool $wrapInTransaction = false;

    private int $tenantId;
    private int $branchId;
    private int $serviceId;
    private int $staffId;

    private const DAY = '2030-01-14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock->set('2030-01-13 12:00:00');

        $this->tenantId = $this->provision($this->createUser($this->uniqueEmail('buffer')))['tenant_id'];
        $this->branchId = $this->insert('branches', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId, 'name' => 'CBD',
        ]);
        $this->serviceId = $this->insert('services', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId, 'name' => 'Facial',
            'duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 15,
            'price_type' => 'fixed', 'price_amount_minor' => 250000, 'currency' => 'KES',
        ]);
        $this->staffId = $this->insert('staff', [
            'uuid' => $this->uuids->generate(), 'tenant_id' => $this->tenantId,
            'first_name' => 'Wanjiru', 'last_name' => 'K', 'display_name' => 'Wanjiru',
        ]);
        $this->insert('staff_branches', [
            'tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'branch_id' => $this->branchId,
        ]);
        $this->insert('staff_services', [
            'tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'service_id' => $this->serviceId,
        ]);
        for ($weekday = 1; $weekday <= 7; $weekday += 1) {
            $this->insert('staff_schedules', [
                'tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'branch_id' => $this->branchId,
                'weekday' => $weekday, 'starts_at' => '08:00:00', 'ends_at' => '18:00:00',
            ]);
            $this->insert('business_hours', [
                'tenant_id' => $this->tenantId, 'branch_id' => $this->branchId,
                'weekday' => $weekday, 'opens_at' => '08:00:00', 'closes_at' => '18:00:00',
            ]);
        }
    }

    private function availability(): AvailabilityService
    {
        return new AvailabilityService(new BookingPageRepository($this->db), new DateTimeService($this->clock));
    }

    private function holds(): BookingHoldService
    {
        return new BookingHoldService(
            $this->db,
            new BookingHoldRepository($this->db),
            new AppointmentRepository($this->db),
            new BookingPageRepository($this->db),
            $this->availability(),
            new DateTimeService($this->clock),
            new Config(['booking' => ['max_active_holds_per_client' => 50, 'hold_ttl_seconds' => 300]]),
        );
    }

    /** @return array<string, mixed> the row the public booking page uses */
    private function publicService(): array
    {
        foreach ((new BookingPageRepository($this->db))->services($this->tenantId) as $row) {
            if ((int) $row['id'] === $this->serviceId) {
                return $row;
            }
        }
        self::fail('Service not listed on the booking page.');
    }

    /** @return array<string, mixed> */
    private function branch(): array
    {
        return ['id' => $this->branchId, 'timezone' => 'Africa/Nairobi'];
    }

    /** @return list<string> */
    private function offeredTimes(): array
    {
        return array_map(
            static fn(array $s): string => $s['start_time'],
            $this->availability()->slots($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, 'Africa/Nairobi'),
        );
    }

    public function testBookingPageServiceRowCarriesBuffers(): void
    {
        $row = $this->publicService();
        self::assertSame(0, (int) $row['buffer_before_minutes']);
        self::assertSame(15, (int) $row['buffer_after_minutes']);
    }

    public function testGridHidesTimesWhoseBufferCollidesWithAnExistingHold(): void
    {
        // Occupies 10:00–11:15 local (60 min + 15 min after-buffer).
        $this->holds()->create($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '10:00', 'fp-existing');

        $times = $this->offeredTimes();
        self::assertContains('08:30', $times);    // 08:30–09:30, buffer to 09:45: fits
        self::assertNotContains('09:00', $times); // 09:00–10:00, buffer to 10:15: collides
        self::assertNotContains('09:30', $times);
        self::assertNotContains('11:00', $times); // inside the existing buffer
        self::assertContains('11:15', $times);   // first start once the buffer clears

        try {
            $this->holds()->create($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '09:00', 'fp-x');
            self::fail('09:00 must be rejected: its after-buffer overlaps the 10:00 hold.');
        } catch (TransitionException $e) {
            self::assertSame('SLOT_UNAVAILABLE', $e->apiCode);
        }
    }

    public function testEveryOfferedTimeCanActuallyBeHeld(): void
    {
        $this->holds()->create($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '12:00', 'fp-seed');

        foreach ($this->offeredTimes() as $i => $time) {
            // Each probe is released so it does not affect the next one.
            $hold = $this->holds()->create($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, $time, 'fp-' . $i);
            $this->holds()->release($this->tenantId, $hold['hold_token']);
        }
        $this->addToAssertionCount(1);
    }

    public function testDayAvailabilityShortCircuitsToTheSameAnswer(): void
    {
        self::assertSame([self::DAY => true], $this->availability()->availableDays($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, self::DAY, 'Africa/Nairobi'));
        self::assertTrue($this->availability()->slotAvailableForStaff($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '08:00', 'Africa/Nairobi'));
        self::assertFalse($this->availability()->slotAvailableForStaff($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '08:10', 'Africa/Nairobi'));
    }

    public function testCalendarRangeMatchesDayByDaySlots(): void
    {
        // A closure, a staff day off and a booking inside a three-day range.
        $this->insert('schedule_overrides', ['tenant_id' => $this->tenantId, 'branch_id' => $this->branchId, 'local_date' => '2030-01-15', 'is_closed' => 1]);
        $this->insert('schedule_overrides', ['tenant_id' => $this->tenantId, 'staff_id' => $this->staffId, 'local_date' => '2030-01-16', 'is_closed' => 0, 'opens_at' => '09:00:00', 'closes_at' => '10:15:00']);
        $this->holds()->create($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, '2030-01-16', '09:00', 'fp-range');

        $days = $this->availability()->availableDays($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, self::DAY, '2030-01-16', 'Africa/Nairobi');
        self::assertSame(['2030-01-14' => true, '2030-01-15' => false, '2030-01-16' => false], $days);
        foreach ($days as $date => $open) {
            $slots = $this->availability()->slots($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, $date, 'Africa/Nairobi');
            self::assertSame($open, $slots !== [], $date);
        }
        self::assertSame('2030-01-17', $this->availability()->firstAvailableDay($this->tenantId, $this->branch(), $this->publicService(), $this->staffId, '2030-01-15', 7, 'Africa/Nairobi'));
    }
}
