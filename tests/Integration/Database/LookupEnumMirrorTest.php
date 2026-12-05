<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use Tests\Support\DatabaseTestCase;

/**
 * Config and translations that mirror seeded lookup tables must match the
 * rows exactly (decisions.md D-023).
 */
final class LookupEnumMirrorTest extends DatabaseTestCase
{
    public function testLocaleConfigMatchesLocalesTable(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/i18n.php';
        $customer = $this->pdo->query('SELECT code FROM locales WHERE is_active AND is_customer_facing ORDER BY sort_position')->fetchAll(\PDO::FETCH_COLUMN);
        $dashboard = $this->pdo->query('SELECT code FROM locales WHERE is_active AND is_dashboard ORDER BY sort_position')->fetchAll(\PDO::FETCH_COLUMN);

        self::assertSame($config['customer_locales'], $customer);
        self::assertSame($config['dashboard_locales'], $dashboard);
    }

    public function testEveryAppointmentStatusHasEnglishAndSwahiliLabels(): void
    {
        $en = require dirname(__DIR__, 3) . '/lang/en/lookup.php';
        $sw = require dirname(__DIR__, 3) . '/lang/sw/lookup.php';
        $codes = $this->pdo->query('SELECT code FROM appointment_statuses ORDER BY sort_position')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotEmpty($codes);
        foreach ($codes as $code) {
            self::assertArrayHasKey($code, $en['appointment_status']);
            self::assertArrayHasKey($code, $sw['appointment_status']);
        }
    }

    public function testBookingPolicyDefaultsCoverEveryPolicyColumn(): void
    {
        $defaults = require dirname(__DIR__, 3) . '/config/booking.php';
        $columns = $this->pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'booking_policies' AND IS_NULLABLE = 'YES'
               AND EXTRA NOT LIKE '%GENERATED%'
               AND COLUMN_NAME NOT IN ('branch_id', 'deposit_value')",
        )->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($columns as $column) {
            self::assertArrayHasKey($column, $defaults, "config/booking.php must define a platform default for booking_policies.{$column}");
        }
    }
}
