<?php

declare(strict_types=1);

namespace App\Modules\Booking\Services;

use App\Modules\Booking\Repositories\BookingPageRepository;

/**
 * Everything the slot engine reads for a branch, a set of staff and a run of
 * local dates, loaded with one query per table and answered per day in
 * memory. A single day and a 62-day calendar cost the same eight queries,
 * and both go through exactly the same per-day filters as before (weekday,
 * effective dates, the day's UTC window).
 */
final class AvailabilityData
{
    /** @var array<string, array<string, mixed>> local date => branch override */
    private array $branchOverrides = [];
    /** @var array<string, list<array<string, mixed>>> local date => staff overrides */
    private array $staffOverrides = [];

    /**
     * @param list<array<string, mixed>> $businessHours
     * @param list<array<string, mixed>> $schedules
     * @param list<array<string, mixed>> $breaks
     * @param list<array<string, mixed>> $branchOverrides
     * @param list<array<string, mixed>> $staffOverrides
     * @param list<array<string, mixed>> $occupied
     * @param list<array<string, mixed>> $absences
     * @param list<array<string, mixed>> $branchBlocked
     */
    private function __construct(
        private readonly array $businessHours,
        private readonly array $schedules,
        private readonly array $breaks,
        array $branchOverrides,
        array $staffOverrides,
        private readonly array $occupied,
        private readonly array $absences,
        private readonly array $branchBlocked,
    ) {
        foreach ($branchOverrides as $row) {
            $this->branchOverrides[(string) $row['local_date']] = $row;
        }
        foreach ($staffOverrides as $row) {
            $this->staffOverrides[(string) $row['local_date']][] = $row;
        }
    }

    /**
     * @param list<int> $staffIds
     * @param string $fromUtc start of the first day (DB format, UTC)
     * @param string $toUtc   end of the last day (DB format, UTC)
     * @param bool $withBusy  false skips bookings, leave and blocks (hours-only checks)
     */
    public static function load(
        BookingPageRepository $pages,
        int $tenantId,
        int $branchId,
        array $staffIds,
        string $fromDate,
        string $toDate,
        string $fromUtc,
        string $toUtc,
        bool $withBusy = true,
    ): self {
        return new self(
            $pages->businessHoursAll($tenantId, $branchId),
            $pages->staffSchedulesAll($tenantId, $staffIds, $branchId),
            $pages->staffBreaksAll($tenantId, $staffIds),
            $pages->branchOverridesBetween($tenantId, $branchId, $fromDate, $toDate),
            $pages->staffOverridesBetween($tenantId, $staffIds, $fromDate, $toDate),
            $withBusy ? $pages->occupiedRanges($tenantId, $staffIds, $fromUtc, $toUtc) : [],
            $withBusy ? $pages->staffAbsences($tenantId, $staffIds, $fromUtc, $toUtc) : [],
            $withBusy ? $pages->branchBlockedRanges($tenantId, $branchId, $fromUtc, $toUtc) : [],
        );
    }

    /** @return array<string, mixed>|null */
    public function branchOverride(string $date): ?array
    {
        return $this->branchOverrides[$date] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function staffOverrides(string $date): array
    {
        return $this->staffOverrides[$date] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function businessHours(int $weekday, string $date): array
    {
        return self::onDay($this->businessHours, $weekday, $date);
    }

    /** @return list<array<string, mixed>> */
    public function schedules(int $weekday, string $date): array
    {
        return self::onDay($this->schedules, $weekday, $date);
    }

    /** @return list<array<string, mixed>> */
    public function breaks(int $weekday, string $date): array
    {
        return self::onDay($this->breaks, $weekday, $date);
    }

    /** @return list<array<string, mixed>> appointments and holds overlapping [from, to) */
    public function occupied(string $fromUtc, string $toUtc): array
    {
        return self::overlapping($this->occupied, 'occupied_start_at', 'occupied_end_at', $fromUtc, $toUtc);
    }

    /** @return list<array<string, mixed>> approved leave and staff blocks overlapping [from, to) */
    public function absences(string $fromUtc, string $toUtc): array
    {
        return self::overlapping($this->absences, 'starts_at', 'ends_at', $fromUtc, $toUtc);
    }

    /** @return list<array<string, mixed>> branch-wide blocks overlapping [from, to) */
    public function branchBlocked(string $fromUtc, string $toUtc): array
    {
        return self::overlapping($this->branchBlocked, 'starts_at', 'ends_at', $fromUtc, $toUtc);
    }

    /**
     * Rows for this ISO weekday whose effective window covers the date
     * (same rule as the per-day SQL it replaces).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function onDay(array $rows, int $weekday, string $date): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ((int) $row['weekday'] !== $weekday) {
                continue;
            }
            if ($row['effective_from'] !== null && (string) $row['effective_from'] > $date) {
                continue;
            }
            if ($row['effective_to'] !== null && (string) $row['effective_to'] < $date) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * DB datetimes are fixed-width "Y-m-d H:i:s" strings, so string order is
     * time order.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function overlapping(array $rows, string $startKey, string $endKey, string $fromUtc, string $toUtc): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ((string) $row[$startKey] < $toUtc && (string) $row[$endKey] > $fromUtc) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
