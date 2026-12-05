<?php

declare(strict_types=1);

namespace App\Modules\Imports\Support;

/**
 * Lenient parsers for values typed by people into spreadsheets. Each returns
 * null when the value cannot be understood, so the row can be reported with
 * a clear reason instead of being imported wrong.
 */
final class ImportValues
{
    /** Excel stores dates as days since 1899-12-30 (the 1900 leap-year bug included). */
    private const EXCEL_EPOCH = '1899-12-30';

    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
        // Kiswahili month names.
        'januari' => 1, 'februari' => 2, 'machi' => 3, 'aprili' => 4, 'mei' => 5, 'juni' => 6,
        'julai' => 7, 'agosti' => 8, 'septemba' => 9, 'oktoba' => 10, 'novemba' => 11, 'desemba' => 12,
    ];

    /**
     * Y-m-d from 2026-12-20, 20/12/2026, 20-12-2026, 20.12.26, 20 Dec 2026,
     * Dec 20, 2026 or an Excel date serial. Slashed dates are read day-first,
     * as written in Kenya.
     */
    public static function calendarDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // Excel serial (optionally with a time fraction).
        if (preg_match('/^\d{5}(\.\d+)?$/', $value) === 1) {
            $days = (int) floor((float) $value);
            if ($days < 20000 || $days > 80000) {
                return null;
            }

            return (new \DateTimeImmutable(self::EXCEL_EPOCH, new \DateTimeZone('UTC')))
                ->modify("+{$days} days")->format('Y-m-d');
        }
        // Date with a time part from some exports: keep the date.
        $value = (string) preg_replace('/[T ]\d{1,2}:\d{2}(:\d{2})?.*$/', '', $value);

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m) === 1) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $value, $m) === 1) {
            [$day, $month] = [(int) $m[1], (int) $m[2]];
            // Day-first unless that is impossible (US-style 12/20/2026).
            if ($month > 12 && $day <= 12) {
                [$day, $month] = [$month, $day];
            }

            return self::ymd(self::year($m[3]), $month, $day);
        }
        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?[\s-]+([a-z]+)\.?,?[\s-]+(\d{2}|\d{4})$/i', $value, $m) === 1) {
            $month = self::MONTHS[strtolower($m[2])] ?? self::MONTHS[strtolower(substr($m[2], 0, 3))] ?? null;

            return $month === null ? null : self::ymd(self::year($m[3]), $month, (int) $m[1]);
        }
        if (preg_match('/^([a-z]+)\.?[\s-]+(\d{1,2})(?:st|nd|rd|th)?,?[\s-]+(\d{2}|\d{4})$/i', $value, $m) === 1) {
            $month = self::MONTHS[strtolower($m[1])] ?? self::MONTHS[strtolower(substr($m[1], 0, 3))] ?? null;

            return $month === null ? null : self::ymd(self::year($m[3]), $month, (int) $m[2]);
        }

        return null;
    }

    /** H:i from 14:30, 2:30 PM, 2.30pm, 1430, 9am or an Excel time fraction. */
    public static function time(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^0?\.\d+$/', $value) === 1 || $value === '0') {
            $minutes = (int) round((float) $value * 1440);

            return $minutes >= 0 && $minutes < 1440 ? sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) : null;
        }
        // Excel datetime serial: take the fraction.
        if (preg_match('/^\d{5}\.\d+$/', $value) === 1) {
            return self::time('0.' . explode('.', $value)[1]);
        }
        $value = str_replace(['a.m.', 'p.m.', ' '], ['am', 'pm', ''], $value);
        if (preg_match('/^(\d{1,2})(?:[:.h](\d{2}))?(?::\d{2})?(am|pm)?$/', $value, $m) === 1
            || preg_match('/^(\d{2})(\d{2})(am|pm)?$/', $value, $m) === 1) {
            $hour = (int) $m[1];
            $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
            $ampm = $m[3] ?? '';
            if ($ampm !== '') {
                if ($hour < 1 || $hour > 12) {
                    return null;
                }
                $hour = $hour % 12 + ($ampm === 'pm' ? 12 : 0);
            } elseif (!isset($m[2]) || $m[2] === '') {
                return null; // a bare "9" is too ambiguous
            }
            if ($hour > 23 || $minute > 59) {
                return null;
            }

            return sprintf('%02d:%02d', $hour, $minute);
        }

        return null;
    }

    /**
     * Amount in minor units from "1,500", "KSh 1,500.00", "1500/-", "1 500".
     * Returns null for empty or unreadable values.
     */
    public static function money(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $clean = (string) preg_replace('/(ksh|kes|ush|ugx|tsh|tzs|usd|\$|\/=|\/-|\s)/i', '', $value);
        $clean = str_replace(',', '', $clean);
        if (preg_match('/^\d+(\.\d{1,2})?$/', $clean) !== 1) {
            return null;
        }

        return (int) round((float) $clean * 100);
    }

    /**
     * Price cell → [type, price, min, max]: "1500" fixed, "from 1500" / "1500+"
     * from, "1500-2500" range.
     *
     * @return array{0: string, 1: ?int, 2: ?int, 3: ?int}|null
     */
    public static function price(string $value): ?array
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(from|kuanzia)\s+(.+)$/', $value, $m) === 1 || preg_match('/^(.+?)\s*\+$/', $value, $m) === 1) {
            $amount = self::money($m[count($m) - 1]);

            return $amount === null || $amount <= 0 ? null : ['from', null, $amount, null];
        }
        if (preg_match('/^(.+?)\s*(?:-|–|to|hadi)\s*(.+)$/', $value, $m) === 1) {
            $min = self::money($m[1]);
            $max = self::money($m[2]);
            if ($min !== null && $max !== null && $min > 0 && $min < $max) {
                return ['range', null, $min, $max];
            }

            return null;
        }
        $amount = self::money($value);

        return $amount === null || $amount <= 0 ? null : ['fixed', $amount, null, null];
    }

    /** Minutes from "45", "45 min", "1h", "1h 30m", "1:30", "1.5 hours", "saa 1". */
    public static function minutes(string $value): ?int
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        if (preg_match('/^(\d+):(\d{2})$/', $value, $m) === 1) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(m|min|mins|minutes|dakika)$/', $value, $m) === 1) {
            return (int) round((float) $m[1]);
        }
        if (preg_match('/^(?:saa\s*)?(\d+(?:\.\d+)?)\s*(h|hr|hrs|hour|hours|saa)?(?:\s*(\d+)\s*(m|min|mins|minutes)?)?$/', $value, $m) === 1
            && (($m[2] ?? '') !== '' || str_starts_with($value, 'saa'))) {
            return (int) round((float) $m[1] * 60) + (int) ($m[3] ?? 0);
        }

        return null;
    }

    /** true/false from yes/no, y/n, 1/0, true/false, ndiyo/hapana; null when empty or unknown. */
    public static function bool(string $value): ?bool
    {
        $value = strtolower(trim($value));

        return match ($value) {
            'yes', 'y', '1', 'true', 'ndiyo', 'ndio', 'on', 'active' => true,
            'no', 'n', '0', 'false', 'hapana', 'off', 'inactive' => false,
            default => null,
        };
    }

    /**
     * "Grace Wanjiku Mwangi" → ["Grace", "Wanjiku Mwangi"]; one word → [word, ""].
     *
     * @return array{0: string, 1: string}
     */
    public static function splitName(string $full): array
    {
        $parts = preg_split('/\s+/u', trim($full), 2) ?: [];

        return [(string) ($parts[0] ?? ''), (string) ($parts[1] ?? '')];
    }

    /**
     * "Cut, Wash; Braids" → ["Cut", "Wash", "Braids"]
     *
     * @return list<string>
     */
    public static function list(string $value): array
    {
        $items = preg_split('/\s*[,;|\/]\s*|\n/u', trim($value)) ?: [];

        return array_values(array_filter(array_map('trim', $items), static fn(string $v): bool => $v !== ''));
    }

    /** Lower-case, accents and punctuation removed — for matching names. */
    public static function key(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $value = $ascii === false ? $value : $ascii;

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
    }

    private static function year(string $value): int
    {
        $year = (int) $value;

        return strlen($value) === 2 ? 2000 + $year : $year;
    }

    private static function ymd(int $year, int $month, int $day): ?string
    {
        if ($year < 1900 || $year > 2200 || !checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
