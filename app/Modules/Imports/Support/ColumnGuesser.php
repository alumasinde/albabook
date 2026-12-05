<?php

declare(strict_types=1);

namespace App\Modules\Imports\Support;

/**
 * Suggests which AlbaBook field each spreadsheet column holds, from its
 * header ("Phone No." → phone, "Jina" → name). The owner confirms or fixes
 * every suggestion on the mapping screen, so a wrong guess costs one click.
 */
final class ColumnGuesser
{
    /**
     * @param list<string> $headers
     * @param list<array{key: string, label: string, aliases: list<string>}> $fields
     * @return array<int, string> column index => field key ('' = ignore)
     */
    public static function guess(array $headers, array $fields): array
    {
        $candidates = [];
        foreach ($headers as $column => $header) {
            $h = ImportValues::key($header);
            if ($h === '') {
                continue;
            }
            // "Phone No. 2" → "phone": numbering words do not name the column.
            $core = trim((string) preg_replace('/( (\d+|no|number|nr|num))+$/', '', $h));
            foreach ($fields as $field) {
                $names = array_merge([$field['key'], $field['label']], $field['aliases']);
                foreach ($names as $name) {
                    $n = ImportValues::key(str_replace('_', ' ', $name));
                    if ($n === '') {
                        continue;
                    }
                    $score = 0;
                    if ($h === $n) {
                        $score = 1000;
                    } elseif ($core === $n || preg_match('/(^| )' . preg_quote($n, '/') . '$/', $core) === 1) {
                        // The last words name the column: "Customer Phone" is a
                        // phone, "Client Name" a name. Longer matches win.
                        $score = 100 + strlen($n);
                    }
                    if ($score > 0) {
                        $candidates[] = ['score' => $score, 'column' => $column, 'field' => $field['key']];
                    }
                }
            }
        }
        usort($candidates, static fn(array $a, array $b): int => [$b['score'], $a['column']] <=> [$a['score'], $b['column']]);

        $mapping = array_fill(0, count($headers), '');
        $taken = [];
        foreach ($candidates as $c) {
            if ($mapping[$c['column']] !== '' || isset($taken[$c['field']])) {
                continue;
            }
            $mapping[$c['column']] = $c['field'];
            $taken[$c['field']] = true;
        }

        return $mapping;
    }
}
