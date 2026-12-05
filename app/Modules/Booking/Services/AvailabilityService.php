<?php

declare(strict_types=1);

namespace App\Modules\Booking\Services;

use App\Modules\Booking\Repositories\BookingPageRepository;
use App\Shared\Time\DateTimeService;

/**
 * Public availability for the booking page (booking-engine.md §5): the
 * intersect of business hours and staff shifts, minus breaks and occupied
 * ranges, cut into policy slots. Holds arrive with the Phase 7 lock
 * protocol; the write path re-checks occupancy inside a transaction.
 */
final class AvailabilityService
{
    private const DEFAULT_SLOT_INTERVAL = 30;
    private const DEFAULT_MIN_NOTICE = 30;

    public function __construct(
        private readonly BookingPageRepository $pages,
        private readonly DateTimeService $dates,
    ) {}

    /**
     * Available start times for a service on a local date.
     * When $staffId is null every bookable candidate contributes; duplicate
     * times collapse to the earliest-priority staff member.
     *
     * @param array<string, mixed> $branch  booking-page branch row
     * @param array<string, mixed> $service services row (id, duration_minutes, buffers)
     * @param string|null $onlyTime evaluate just this local HH:MM (single-slot checks)
     * @param int $limit stop after this many slots (0 = all; results then unsorted)
     * @return list<array{start_time: string, end_time: string, staff_id: int, staff_name: string}>
     */
    public function slots(
        int $tenantId,
        array $branch,
        array $service,
        ?int $staffId,
        string $date,
        string $timezone,
        ?string $onlyTime = null,
        int $limit = 0,
    ): array {
        $context = $this->prepare($tenantId, $branch, $service, $staffId, $timezone);
        $data = $context === null ? null : $this->load($context, $date, $date);
        if ($context === null || $data === null) {
            return [];
        }

        return $this->daySlots($context, $data, $date, $onlyTime, $limit);
    }

    /**
     * Which local dates in [$fromDate, $toDate] have at least one bookable
     * slot. Loads the whole range once (eight queries, whatever its length)
     * and stops at the first slot of each day.
     *
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $service
     * @return array<string, bool> Y-m-d => available, in date order
     */
    public function availableDays(
        int $tenantId,
        array $branch,
        array $service,
        ?int $staffId,
        string $fromDate,
        string $toDate,
        string $timezone,
    ): array {
        $dates = self::dates($fromDate, $toDate);
        $days = array_fill_keys($dates, false);
        $context = $this->prepare($tenantId, $branch, $service, $staffId, $timezone);
        $data = $context === null || $dates === [] ? null : $this->load($context, $dates[0], $dates[count($dates) - 1]);
        if ($context === null || $data === null) {
            return $days;
        }
        foreach ($dates as $date) {
            $days[$date] = $this->daySlots($context, $data, $date, null, 1) !== [];
        }

        return $days;
    }

    /**
     * First date in [$fromDate, $fromDate + $days - 1] with a bookable slot.
     *
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $service
     */
    public function firstAvailableDay(
        int $tenantId,
        array $branch,
        array $service,
        ?int $staffId,
        string $fromDate,
        int $days,
        string $timezone,
    ): ?string {
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, new \DateTimeZone('UTC'));
        if ($first === false || $days < 1) {
            return null;
        }
        $to = $first->modify('+' . ($days - 1) . ' days')->format('Y-m-d');
        foreach ($this->availableDays($tenantId, $branch, $service, $staffId, $fromDate, $to, $timezone) as $date => $open) {
            if ($open) {
                return $date;
            }
        }

        return null;
    }

    /**
     * Whether a concrete service span fits inside the staff member's
     * working window on a local date — the same arithmetic the slot grid
     * uses: (staff shift or staff override ∩ business hours or branch
     * override) − staff breaks. The write path calls this so a staff
     * booking cannot land outside hours in a slot the public grid never
     * showed. Conflicts, leave and blocked periods are separate checks.
     */
    public function fitsWorkingWindow(
        int $tenantId,
        int $branchId,
        int $staffId,
        string $date,
        int $startMinute,
        int $durationMinutes,
        string $branchTz,
    ): bool {
        $localDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone($branchTz));
        if ($localDay === false) {
            return false;
        }
        [$dayStart, $dayEnd] = $this->dates->localDayToUtcRange($date, $branchTz);
        $data = AvailabilityData::load(
            $this->pages,
            $tenantId,
            $branchId,
            [$staffId],
            $date,
            $date,
            $this->dates->toDb($dayStart),
            $this->dates->toDb($dayEnd),
            withBusy: false,
        );
        $windows = $this->workingWindows($data, [$staffId], $date, (int) $localDay->format('N'));
        if ($windows === null) {
            return false;
        }

        foreach ($windows[$staffId] ?? [] as [$wStart, $wEnd]) {
            if ($startMinute >= $wStart && $startMinute + $durationMinutes <= $wEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inputs shared by every day of a request: candidate staff, policy,
     * resource requirements. Null when nobody can take the booking.
     *
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $service
     * @return array<string, mixed>|null
     */
    private function prepare(int $tenantId, array $branch, array $service, ?int $staffId, string $timezone): ?array
    {
        $staff = $this->pages->staffForService($tenantId, (int) $service['id'], (int) $branch['id']);
        if ($staffId !== null) {
            $staff = array_values(array_filter($staff, static fn($s): bool => (int) $s['id'] === $staffId));
        }
        if ($staff === []) {
            return null;
        }
        $branchTz = (string) ($branch['timezone'] ?: $timezone);
        $policy = $this->pages->policy($tenantId, (int) $branch['id']);
        $minNotice = (int) ($policy['min_notice_minutes'] ?? self::DEFAULT_MIN_NOTICE);
        $maxAdvance = $policy['max_advance_days'] ?? null;

        return [
            'tenant_id' => $tenantId,
            'branch_id' => (int) $branch['id'],
            'tz' => $branchTz,
            'staff' => $staff,
            'staff_ids' => array_map(static fn($s): int => (int) $s['id'], $staff),
            'single_staff' => $staffId !== null,
            'interval' => (int) ($policy['slot_interval_minutes'] ?? self::DEFAULT_SLOT_INTERVAL) ?: self::DEFAULT_SLOT_INTERVAL,
            'latest_date' => $maxAdvance === null ? null : $this->dates->now()
                ->setTimezone(new \DateTimeZone($branchTz))
                ->modify('+' . (int) $maxAdvance . ' days')->format('Y-m-d'),
            'earliest' => $this->dates->now()->modify("+{$minNotice} minutes"),
            'duration' => (int) $service['duration_minutes'],
            // The new booking occupies [start - before, end + after] (the hold
            // and the final booking both check that range), so busy ranges are
            // widened by the opposite buffer: a slot is offered only if it
            // will be accepted.
            'buffer_before' => max(0, (int) ($service['buffer_before_minutes'] ?? 0)),
            'buffer_after' => max(0, (int) ($service['buffer_after_minutes'] ?? 0)),
            'requirements' => $this->pages->serviceRequirements($tenantId, (int) $service['id']),
        ];
    }

    /** @param array<string, mixed> $context */
    private function load(array $context, string $fromDate, string $toDate): ?AvailabilityData
    {
        $tz = new \DateTimeZone((string) $context['tz']);
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $tz) === false
            || \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, $tz) === false) {
            return null;
        }
        [$rangeStart] = $this->dates->localDayToUtcRange($fromDate, (string) $context['tz']);
        [, $rangeEnd] = $this->dates->localDayToUtcRange($toDate, (string) $context['tz']);

        return AvailabilityData::load(
            $this->pages,
            (int) $context['tenant_id'],
            (int) $context['branch_id'],
            $context['staff_ids'],
            $fromDate,
            $toDate,
            $this->dates->toDb($rangeStart),
            $this->dates->toDb($rangeEnd),
        );
    }

    /**
     * Slots for one local date from preloaded data.
     *
     * @param array<string, mixed> $context
     * @return list<array{start_time: string, end_time: string, staff_id: int, staff_name: string}>
     */
    private function daySlots(array $context, AvailabilityData $data, string $date, ?string $onlyTime, int $limit): array
    {
        $branchTz = (string) $context['tz'];
        $localDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone($branchTz));
        if ($localDay === false) {
            return [];
        }
        if ($context['latest_date'] !== null && $date > $context['latest_date']) {
            return [];
        }
        $weekday = (int) $localDay->format('N');
        $staffIds = $context['staff_ids'];
        $windows = $this->workingWindows($data, $staffIds, $date, $weekday);
        if ($windows === null) {
            return [];
        }

        [$dayStart, $dayEnd] = $this->dates->localDayToUtcRange($date, $branchTz);
        $from = $this->dates->toDb($dayStart);
        $to = $this->dates->toDb($dayEnd);
        $duration = (int) $context['duration'];
        $interval = (int) $context['interval'];
        $bufferBefore = (int) $context['buffer_before'];
        $bufferAfter = (int) $context['buffer_after'];
        /** @var \DateTimeImmutable $earliest */
        $earliest = $context['earliest'];
        $requirements = $context['requirements'];

        $busy = function (string $start, string $end) use ($dayStart, $branchTz, $bufferBefore, $bufferAfter): array {
            return [
                $this->minutesFromDb($start, $dayStart, $branchTz) - $bufferAfter,
                $this->minutesFromDb($end, $dayStart, $branchTz) + $bufferBefore,
            ];
        };
        $occupiedByStaff = [];
        foreach ($data->occupied($from, $to) as $row) {
            $occupiedByStaff[(int) $row['staff_id']][] = $busy((string) $row['occupied_start_at'], (string) $row['occupied_end_at']);
        }
        foreach ($data->absences($from, $to) as $row) {
            $occupiedByStaff[(int) $row['staff_id']][] = $busy((string) $row['starts_at'], (string) $row['ends_at']);
        }
        foreach ($data->branchBlocked($from, $to) as $row) {
            $range = $busy((string) $row['starts_at'], (string) $row['ends_at']);
            foreach ($staffIds as $sid) {
                $occupiedByStaff[$sid][] = $range;
            }
        }

        $slots = [];
        $seen = [];
        foreach ($context['staff'] as $member) {
            $sid = (int) $member['id'];
            $free = $this->subtract($windows[$sid] ?? [], $occupiedByStaff[$sid] ?? []);

            foreach ($free as [$wStart, $wEnd]) {
                for ($t = $wStart; $t + $duration <= $wEnd; $t += $interval) {
                    $startUtc = $this->localDateTime($date, $t, $branchTz);
                    $endUtc = $this->localDateTime($date, $t + $duration, $branchTz);
                    if ($endUtc <= $earliest || $startUtc > $dayEnd) {
                        continue;
                    }
                    // start_time/end_time are branch-local wall-clock labels;
                    // the client submits them back for slotAvailableForStaff.
                    $key = sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
                    if ($onlyTime !== null && $key !== $onlyTime) {
                        continue;
                    }
                    if (!$context['single_staff'] && isset($seen[$key])) {
                        continue; // earlier-priority staff already covers this time
                    }
                    // Resources are reserved for the buffer-inclusive range,
                    // exactly as BookingHoldService allocates them.
                    if ($requirements !== [] && !$this->resourcesFree(
                        (int) $context['tenant_id'],
                        (int) $context['branch_id'],
                        $requirements,
                        $startUtc->modify('-' . $bufferBefore . ' minutes'),
                        $endUtc->modify('+' . $bufferAfter . ' minutes'),
                        $weekday,
                        $date,
                        $t - $bufferBefore,
                        $duration + $bufferBefore + $bufferAfter,
                    )) {
                        $seen[$key] = true; // no resource capacity at this time for any staff
                        continue;
                    }
                    $seen[$key] = true;
                    $endT = $t + $duration;
                    $slots[] = [
                        'start_time' => $key,
                        'end_time' => sprintf('%02d:%02d', intdiv($endT, 60) % 24, $endT % 60),
                        'staff_id' => $sid,
                        'staff_name' => (string) $member['display_name'],
                    ];
                    if ($limit > 0 && count($slots) >= $limit) {
                        return $slots;
                    }
                }
            }
        }

        usort($slots, static fn($a, $b): int => strcmp($a['start_time'], $b['start_time']));

        return $slots;
    }

    /**
     * Each staff member's working windows on a date, in minutes from local
     * midnight: (shift or staff override) ∩ (business hours or branch
     * override) − breaks. Null when the branch is closed that day.
     *
     * @param list<int> $staffIds
     * @return array<int, list<array{0: int, 1: int}>>|null
     */
    private function workingWindows(AvailabilityData $data, array $staffIds, string $date, int $weekday): ?array
    {
        $branchOverride = $data->branchOverride($date);
        if ($branchOverride !== null && (int) $branchOverride['is_closed'] === 1) {
            return null;
        }
        $business = $branchOverride !== null && $branchOverride['opens_at'] !== null && $branchOverride['closes_at'] !== null
            ? [['opens_at' => $branchOverride['opens_at'], 'closes_at' => $branchOverride['closes_at']]]
            : $data->businessHours($weekday, $date);
        $businessWindows = array_map(
            fn($row): array => $this->window($this->minutes((string) $row['opens_at']), $this->minutes((string) $row['closes_at'])),
            $business,
        );

        $byStaff = [];
        foreach ($data->schedules($weekday, $date) as $row) {
            $byStaff[(int) $row['staff_id']][] = [$this->minutes((string) $row['starts_at']), $this->minutes((string) $row['ends_at'])];
        }
        foreach ($data->staffOverrides($date) as $override) {
            $byStaff[(int) $override['staff_id']] = (int) $override['is_closed'] === 1
                ? []
                : [[$this->minutes((string) $override['opens_at']), $this->minutes((string) $override['closes_at'])]];
        }
        $breaksByStaff = [];
        foreach ($data->breaks($weekday, $date) as $row) {
            $breaksByStaff[(int) $row['staff_id']][] = [$this->minutes((string) $row['starts_at']), $this->minutes((string) $row['ends_at'])];
        }

        $windows = [];
        foreach ($staffIds as $sid) {
            $shift = $this->intersect($byStaff[$sid] ?? [], $businessWindows);
            if ($shift !== []) {
                $windows[$sid] = $this->subtract($shift, $breaksByStaff[$sid] ?? []);
            }
        }

        return $windows;
    }

    /** @return list<string> local dates from..to inclusive (max 400) */
    private static function dates(string $fromDate, string $toDate): array
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, new \DateTimeZone('UTC'));
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $toDate, new \DateTimeZone('UTC'));
        if ($day === false || $last === false) {
            return [];
        }
        $dates = [];
        while ($day <= $last && count($dates) < 400) {
            $dates[] = $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }

        return $dates;
    }

    /**
     * Every resource type the service requires has a free, schedulable
     * resource at this slot. Non-mutating mirror of the write-path check —
     * slot listing cannot know guest_count, so per_guest occupancy is
     * validated as quantity 1 and re-checked for real at booking time.
     *
     * @param list<array{resource_type_id: int, quantity: int, occupancy: string}> $requirements
     */
    private function resourcesFree(
        int $tenantId,
        int $branchId,
        array $requirements,
        \DateTimeImmutable $startUtc,
        \DateTimeImmutable $endUtc,
        int $weekday,
        string $date,
        int $startMinute,
        int $duration,
    ): bool {
        $endMinute = $startMinute + $duration;
        $wrap = static fn(int $m): int => (($m % 1440) + 1440) % 1440;
        $localStart = sprintf('%02d:%02d:00', intdiv($wrap($startMinute), 60), $wrap($startMinute) % 60);
        $localEnd = sprintf('%02d:%02d:00', intdiv($wrap($endMinute), 60), $wrap($endMinute) % 60);
        foreach ($requirements as $req) {
            $qty = (string) $req['occupancy'] === 'per_guest' ? 1 : max(1, (int) $req['quantity']);
            if (!$this->pages->hasFreeResource(
                $tenantId,
                $branchId,
                (int) $req['resource_type_id'],
                $this->dates->toDb($startUtc),
                $this->dates->toDb($endUtc),
                $weekday,
                $localStart,
                $localEnd,
                $date,
                $qty,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Re-verify that a requested start time is still a legal slot for a
     * specific staff member. Used by the public booking write path before it
     * enters the transaction; the row lock inside ManualBookingService is the
     * final arbiter.
     *
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $service
     */
    public function slotAvailableForStaff(
        int $tenantId,
        array $branch,
        array $service,
        int $staffId,
        string $date,
        string $time,
        string $timezone,
    ): bool {
        // Only the requested time is evaluated: no resource queries for the
        // rest of the day.
        $slots = $this->slots($tenantId, $branch, $service, $staffId, $date, $timezone, $time, 1);
        foreach ($slots as $slot) {
            if ($slot['start_time'] === $time) {
                return true;
            }
        }

        return false;
    }

    /**
     * Candidate staff for a service at a branch, in tenant priority order.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(int $tenantId, int $serviceId, int $branchId): array
    {
        return $this->pages->staffForService($tenantId, $serviceId, $branchId);
    }

    /** Minutes after local midnight; normalises "HH:MM[:SS]" and overnight ends. */
    private function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }

    /** Convert a UTC db datetime into minutes after local midnight of the range day. */
    private function minutesFromDb(string $dbUtc, \DateTimeImmutable $dayStartUtc, string $branchTz): int
    {
        $local = $this->dates->fromDb($dbUtc)->setTimezone(new \DateTimeZone($branchTz));
        $dayStartLocal = $dayStartUtc->setTimezone(new \DateTimeZone($branchTz));
        $seconds = $local->getTimestamp() - $dayStartLocal->getTimestamp();

        return (int) floor($seconds / 60);
    }

    /**
     * Normalise an overnight window: end <= start means it crosses midnight.
     *
     * @return array{0: int, 1: int}
     */
    private function window(int $start, int $end): array
    {
        return $end <= $start ? [$start, $end + 1440] : [$start, $end];
    }

    /**
     * Intersect two window lists (each [start, end] in local minutes).
     *
     * @param list<array{0: int, 1: int}> $a
     * @param list<array{0: int, 1: int}> $b
     * @return list<array{0: int, 1: int}>
     */
    private function intersect(array $a, array $b): array
    {
        $out = [];
        foreach ($a as [$s1, $e1]) {
            [$s1, $e1] = $this->window($s1, $e1);
            foreach ($b as [$s2, $e2]) {
                $s = max($s1, $s2);
                $e = min($e1, $e2);
                if ($e > $s) {
                    $out[] = [$s, $e];
                }
            }
        }

        return $out;
    }

    /**
     * Subtract busy windows from free windows.
     *
     * @param list<array{0: int, 1: int}> $free
     * @param list<array{0: int, 1: int}> $busy
     * @return list<array{0: int, 1: int}>
     */
    private function subtract(array $free, array $busy): array
    {
        foreach ($busy as [$bs, $be]) {
            $next = [];
            foreach ($free as [$fs, $fe]) {
                if ($be <= $fs || $bs >= $fe) {
                    $next[] = [$fs, $fe];
                    continue;
                }
                if ($bs > $fs) {
                    $next[] = [$fs, min($bs, $fe)];
                }
                if ($be < $fe) {
                    $next[] = [max($be, $fs), $fe];
                }
            }
            $free = $next;
        }

        return $free;
    }

    private function localDateTime(string $date, int $minutes, string $timezone): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone($timezone));
        if ($day === false) {
            throw new \InvalidArgumentException('Invalid local date.');
        }

        return $day->modify('+' . $minutes . ' minutes')->setTimezone(new \DateTimeZone('UTC'));
    }
}
