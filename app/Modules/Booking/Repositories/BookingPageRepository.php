<?php

declare(strict_types=1);

namespace App\Modules\Booking\Repositories;

use App\Core\Database\Database;

/**
 * Read queries for the public booking page and its availability endpoint.
 * Every query is tenant-scoped by the id resolved from the slug — the slug
 * itself is never trusted for anything else. Returns raw rows; presentation
 * belongs to the controller.
 */
final class BookingPageRepository
{
    /** hasFreeResource() runs once per candidate slot: prepare it once per connection. */
    private ?\PDOStatement $freeResourceStmt = null;
    private ?\PDO $freeResourcePdo = null;

    public function __construct(private readonly Database $db) {}

    /** @return array<string, mixed>|null */
    public function pageSettings(int $tenantId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT is_enabled, seo_title, seo_description, booking_flow, staff_selection,
                    branch_selection, service_presentation, show_prices, show_duration, default_locale
             FROM booking_page_settings WHERE tenant_id = :t',
        );
        $stmt->execute(['t' => $tenantId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    public function branding(int $tenantId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT primary_color, secondary_color, accent_color, background_color, text_color, appearance
             FROM tenant_branding WHERE tenant_id = :t',
        );
        $stmt->execute(['t' => $tenantId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /** Section-key => enabled map (tenant override or type default).
     * @return array<string, bool>
     */
    public function sections(int $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT t.code,
                    COALESCE(s.is_enabled, t.enabled_by_default) AS is_enabled
             FROM booking_page_section_types t
             LEFT JOIN booking_page_sections s
               ON s.tenant_id = :t AND s.section_key = t.code
             WHERE t.is_active = 1',
        );
        $stmt->execute(['t' => $tenantId]);

        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(string) $row['code']] = (bool) $row['is_enabled'];
        }

        return $map;
    }

    /** Published FAQs, shown when the `faqs` section is enabled.
     * @return list<array<string, mixed>>
     */
    public function faqs(int $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT question, answer FROM booking_page_faqs
             WHERE tenant_id = :t ORDER BY sort_position, id',
        );
        $stmt->execute(['t' => $tenantId]);

        return array_values($stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function branches(int $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, uuid, name, address_line1, address_line2, county, town, phone, email, timezone
             FROM branches WHERE tenant_id = :t AND is_active = 1 ORDER BY name',
        );
        $stmt->execute(['t' => $tenantId]);

        return array_values($stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function services(int $tenantId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.id, s.uuid, s.name, s.description, s.duration_minutes,
                    s.buffer_before_minutes, s.buffer_after_minutes,
                    s.price_type, s.price_amount_minor, s.min_amount_minor, s.max_amount_minor, s.currency,
                    sc.name AS category_name
             FROM services s
             LEFT JOIN service_categories sc ON sc.tenant_id = s.tenant_id AND sc.id = s.service_category_id
             WHERE s.tenant_id = :t AND s.is_active = 1 AND s.is_bookable_online = 1
             ORDER BY s.sort_position, s.name',
        );
        $stmt->execute(['t' => $tenantId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Staff who can perform a service at a branch and are bookable online.
     * Ordered by booking_priority so "first available" follows tenant policy.
     *
     * @return list<array<string, mixed>>
     */
    public function staffForService(int $tenantId, int $serviceId, int $branchId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.id, s.uuid, s.display_name, s.booking_priority, s.bio
             FROM staff s
             JOIN staff_services ss ON ss.tenant_id = s.tenant_id AND ss.staff_id = s.id
             JOIN staff_branches sb ON sb.tenant_id = s.tenant_id AND sb.staff_id = s.id
             WHERE s.tenant_id = :t AND s.status = \'active\' AND s.is_bookable_online = 1
               AND ss.service_id = :svc AND ss.is_bookable_online = 1
               AND sb.branch_id = :b
             ORDER BY s.booking_priority, s.display_name',
        );
        $stmt->execute(['t' => $tenantId, 'svc' => $serviceId, 'b' => $branchId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Public-facing staff lookup by uuid (D-008 — uuids in API payloads,
     * never auto-increment ids). Only bookable-online staff resolve.
     * @return array<string, mixed>|null
     */
    public function staffByUuid(int $tenantId, string $uuid): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, uuid, display_name FROM staff
             WHERE tenant_id = :t AND uuid = :u AND status = 'active' AND is_bookable_online = 1",
        );
        $stmt->execute(['t' => $tenantId, 'u' => $uuid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Bookable branch resolved by public uuid.
     * @return array<string, mixed>|null
     */
    public function branchByUuid(int $tenantId, string $uuid): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, uuid, name, address_line1, address_line2, county, town, phone, email, timezone
             FROM branches WHERE tenant_id = :t AND uuid = :u AND is_active = 1',
        );
        $stmt->execute(['t' => $tenantId, 'u' => $uuid]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function branch(int $tenantId, int $branchId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, name, timezone FROM branches WHERE tenant_id = :t AND id = :b AND is_active = 1',
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * All effective business-hours rows for a branch, for the public
     * "Opening hours" card.
     *
     * @return list<array{weekday: int, opens_at: string, closes_at: string}>
     */
    public function openingHours(int $tenantId, int $branchId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT weekday, opens_at, closes_at FROM business_hours
             WHERE tenant_id = :t AND branch_id = :b ORDER BY weekday, opens_at',
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Approved leave and staff-scoped blocked periods overlapping a UTC
     * window. Mirrors the write-path check in
     * AppointmentRepository::staffUnavailableConflict.
     *
     * @param list<int> $staffIds
     * @return list<array{staff_id: int, starts_at: string, ends_at: string}>
     */
    public function staffAbsences(int $tenantId, array $staffIds, string $fromUtc, string $toUtc): array
    {
        if ($staffIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $staffIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT staff_id, starts_at, ends_at FROM staff_leave
              WHERE tenant_id = :t AND staff_id IN ({$in}) AND status = 'approved'
                AND starts_at < :to AND ends_at > :from
             UNION ALL
             SELECT staff_id, starts_at, ends_at FROM blocked_periods
              WHERE tenant_id = :t2 AND staff_id IN ({$in})
                AND starts_at < :to2 AND ends_at > :from2",
        );
        $stmt->execute(['t' => $tenantId, 'to' => $toUtc, 'from' => $fromUtc,
            't2' => $tenantId, 'to2' => $toUtc, 'from2' => $fromUtc]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Branch-scoped blocked periods overlapping a UTC window.
     * @return list<array{starts_at: string, ends_at: string}>
     */
    public function branchBlockedRanges(int $tenantId, int $branchId, string $fromUtc, string $toUtc): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT starts_at, ends_at FROM blocked_periods
              WHERE tenant_id = :t AND branch_id = :b
                AND starts_at < :to AND ends_at > :from',
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId, 'to' => $toUtc, 'from' => $fromUtc]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Business hours for every weekday with their effective dates; the
     * availability engine filters per date in memory, so a 62-day calendar
     * costs one query instead of one per day.
     *
     * @return list<array{weekday: int|string, opens_at: string, closes_at: string, effective_from: ?string, effective_to: ?string}>
     */
    public function businessHoursAll(int $tenantId, int $branchId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT weekday, opens_at, closes_at, effective_from, effective_to FROM business_hours
             WHERE tenant_id = :t AND branch_id = :b',
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * @param list<int> $staffIds
     * @return list<array{staff_id: int|string, weekday: int|string, starts_at: string, ends_at: string, effective_from: ?string, effective_to: ?string}>
     */
    public function staffSchedulesAll(int $tenantId, array $staffIds, int $branchId): array
    {
        if ($staffIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $staffIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT staff_id, weekday, starts_at, ends_at, effective_from, effective_to FROM staff_schedules
             WHERE tenant_id = :t AND staff_id IN ({$in}) AND branch_id = :b",
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * @param list<int> $staffIds
     * @return list<array{staff_id: int|string, weekday: int|string, starts_at: string, ends_at: string, effective_from: ?string, effective_to: ?string}>
     */
    public function staffBreaksAll(int $tenantId, array $staffIds): array
    {
        if ($staffIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $staffIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT staff_id, weekday, starts_at, ends_at, effective_from, effective_to FROM staff_breaks
             WHERE tenant_id = :t AND staff_id IN ({$in})",
        );
        $stmt->execute(['t' => $tenantId]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Branch closures and special hours between two local dates (inclusive).
     *
     * @return list<array{local_date: string, is_closed: int|string, opens_at: ?string, closes_at: ?string}>
     */
    public function branchOverridesBetween(int $tenantId, int $branchId, string $fromDate, string $toDate): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT local_date, is_closed, opens_at, closes_at FROM schedule_overrides
              WHERE tenant_id = :t AND branch_id = :b AND local_date BETWEEN :f AND :to',
        );
        $stmt->execute(['t' => $tenantId, 'b' => $branchId, 'f' => $fromDate, 'to' => $toDate]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Staff days off and special hours between two local dates (inclusive).
     *
     * @param list<int> $staffIds
     * @return list<array{staff_id: int|string, local_date: string, is_closed: int|string, opens_at: ?string, closes_at: ?string}>
     */
    public function staffOverridesBetween(int $tenantId, array $staffIds, string $fromDate, string $toDate): array
    {
        if ($staffIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $staffIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT staff_id, local_date, is_closed, opens_at, closes_at FROM schedule_overrides
              WHERE tenant_id = :t AND staff_id IN ({$in}) AND local_date BETWEEN :f AND :to
              ORDER BY id",
        );
        $stmt->execute(['t' => $tenantId, 'f' => $fromDate, 'to' => $toDate]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Occupied ranges (buffer-inclusive) for staff within a UTC window.
     * Mirrors the write-path check in AppointmentRepository::staffOccupied.
     *
     * @param list<int> $staffIds
     * @return list<array{staff_id: int, occupied_start_at: string, occupied_end_at: string}>
     */
    public function occupiedRanges(int $tenantId, array $staffIds, string $fromUtc, string $toUtc): array
    {
        if ($staffIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $staffIds));
        $stmt = $this->db->pdo()->prepare(
            "SELECT ai.staff_id, ai.occupied_start_at, ai.occupied_end_at
             FROM appointment_items ai
             JOIN appointments a ON a.tenant_id = ai.tenant_id AND a.id = ai.appointment_id
             JOIN appointment_statuses ast ON ast.code = a.status AND ast.blocks_time
             WHERE ai.tenant_id = :t AND ai.staff_id IN ({$in})
               AND ai.occupied_start_at < :to AND ai.occupied_end_at > :from
             UNION ALL
             SELECT hi.staff_id, hi.occupied_start_at, hi.occupied_end_at
             FROM booking_hold_items hi
             JOIN booking_holds h ON h.tenant_id = hi.tenant_id AND h.id = hi.hold_id
             WHERE hi.tenant_id = :t2 AND hi.staff_id IN ({$in})
               AND hi.occupied_start_at < :to2 AND hi.occupied_end_at > :from2
               AND h.status = 'active' AND h.expires_at > UTC_TIMESTAMP()",
        );
        $stmt->execute(['t' => $tenantId, 't2' => $tenantId, 'from' => $fromUtc, 'to' => $toUtc, 'from2' => $fromUtc, 'to2' => $toUtc]);

        return array_values($stmt->fetchAll());
    }

    /**
     * Resource types a service requires (service_resource_requirements).
     *
     * @return list<array{resource_type_id: int, quantity: int, occupancy: string}>
     */
    public function serviceRequirements(int $tenantId, int $serviceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT resource_type_id, quantity, occupancy FROM service_resource_requirements
             WHERE tenant_id = :t AND service_id = :s',
        );
        $stmt->execute(['t' => $tenantId, 's' => $serviceId]);

        /** @var list<array{resource_type_id: int, quantity: int, occupancy: string}> */
        return array_values($stmt->fetchAll());
    }

    /**
     * True when at least one active resource of the type has capacity for the
     * whole booking window: scheduled, not blocked/overridden closed, and
     * existing allocations + live holds + the needed quantity fit capacity.
     * Read-only twin of AppointmentRepository::freeResourceForType.
     */
    public function hasFreeResource(
        int $tenantId,
        int $branchId,
        int $typeId,
        string $fromUtc,
        string $toUtc,
        int $weekday,
        string $localStart,
        string $localEnd,
        string $localDate,
        int $quantity,
    ): bool {
        $pdo = $this->db->pdo();
        if ($this->freeResourceStmt === null || $this->freeResourcePdo !== $pdo) {
            $this->freeResourcePdo = $pdo;
            $this->freeResourceStmt = $pdo->prepare(
                "SELECT r.id FROM resources r
             WHERE r.tenant_id = :t AND r.branch_id = :b AND r.resource_type_id = :rt
               AND r.status = 'active'
               AND NOT EXISTS (SELECT 1 FROM blocked_periods bp
                                WHERE bp.tenant_id = :t5 AND bp.resource_id = r.id
                                  AND bp.starts_at < :to3 AND bp.ends_at > :from3)
               AND NOT EXISTS (SELECT 1 FROM schedule_overrides so
                                WHERE so.tenant_id = :t6 AND so.resource_id = r.id
                                  AND so.local_date = :ldate AND so.is_closed = 1)
               AND (
                   NOT EXISTS (SELECT 1 FROM resource_schedules rs
                                WHERE rs.tenant_id = :t3 AND rs.resource_id = r.id AND rs.weekday = :wd1)
                   OR EXISTS (SELECT 1 FROM resource_schedules rs
                               WHERE rs.tenant_id = :t4 AND rs.resource_id = r.id AND rs.weekday = :wd2
                                 AND rs.starts_at <= :lstart AND rs.ends_at >= :lend)
               )
               AND (
                 (SELECT COALESCE(SUM(ar.quantity), 0) FROM appointment_resources ar
                      JOIN appointment_items ai ON ai.tenant_id = ar.tenant_id AND ai.id = ar.appointment_item_id
                      JOIN appointments a ON a.tenant_id = ai.tenant_id AND a.id = ai.appointment_id
                      JOIN appointment_statuses ast ON ast.code = a.status AND ast.blocks_time
                     WHERE ar.tenant_id = :t1 AND ar.resource_id = r.id
                       AND ar.occupied_start_at < :to1 AND ar.occupied_end_at > :from1)
                 + (SELECT COUNT(*) FROM booking_hold_resources hr
                      JOIN booking_holds h ON h.tenant_id = hr.tenant_id AND h.id = hr.hold_id
                     WHERE hr.tenant_id = :t2 AND hr.resource_id = r.id
                       AND hr.occupied_start_at < :to2 AND hr.occupied_end_at > :from2
                       AND h.status = 'active' AND h.expires_at > UTC_TIMESTAMP())
                 + :qty <= r.capacity
               )
             LIMIT 1",
            );
        }
        $stmt = $this->freeResourceStmt;
        $stmt->execute([
            't' => $tenantId, 'b' => $branchId, 'rt' => $typeId,
            't3' => $tenantId, 't4' => $tenantId,
            'wd1' => $weekday, 'wd2' => $weekday, 'lstart' => $localStart, 'lend' => $localEnd,
            't1' => $tenantId, 'from1' => $fromUtc, 'to1' => $toUtc,
            't2' => $tenantId, 'from2' => $fromUtc, 'to2' => $toUtc,
            't5' => $tenantId, 'to3' => $toUtc, 'from3' => $fromUtc,
            't6' => $tenantId, 'ldate' => $localDate,
            'qty' => $quantity,
        ]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * Branch policy row, falling back to the tenant-wide row (branch_scope = 0).
     *
     * @return array<string, mixed>|null
     */
    public function policy(int $tenantId, ?int $branchId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM booking_policies WHERE tenant_id = :t AND branch_scope = :s',
        );
        $stmt->execute(['t' => $tenantId, 's' => $branchId ?? 0]);
        $row = $stmt->fetch();
        if ($row === false && $branchId !== null) {
            $stmt->execute(['t' => $tenantId, 's' => 0]);
            $row = $stmt->fetch();
        }

        return $row ?: null;
    }
}
