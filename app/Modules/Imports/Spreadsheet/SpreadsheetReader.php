<?php

declare(strict_types=1);

namespace App\Modules\Imports\Spreadsheet;

/**
 * Reads the first sheet of an .xlsx file or a .csv file into a header row
 * plus data rows of plain strings. Deliberately small: no formulas are
 * evaluated (Excel stores the last computed value, which is what we read),
 * no styles are loaded, and the sheet is streamed with XMLReader so a large
 * workbook does not need to fit in memory as a DOM.
 *
 * Numbers come back as Excel stores them, e.g. a date cell is "46361" and a
 * time is "0.4375"; the field parsers (ImportValues) understand both.
 */
final class SpreadsheetReader
{
    public const MAX_ROWS = 10000;
    public const MAX_COLUMNS = 60;
    /** Uncompressed size cap per XML part: stops "zip bomb" uploads. */
    private const MAX_PART_BYTES = 60 * 1024 * 1024;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     * @throws SpreadsheetException
     */
    public static function read(string $path, string $format): array
    {
        $raw = $format === 'xlsx' ? self::readXlsx($path) : self::readCsv($path);

        // Drop fully empty rows anywhere (spacer rows are common), then take
        // the first remaining row as the header.
        $raw = array_values(array_filter(
            $raw,
            static fn(array $row): bool => implode('', array_map('trim', $row)) !== '',
        ));
        if ($raw === []) {
            throw new SpreadsheetException('The file is empty.');
        }

        $headers = array_map(static fn(string $h): string => trim(preg_replace('/\s+/u', ' ', $h) ?? $h), array_shift($raw));
        // Trailing empty header cells are formatting noise, not columns.
        while ($headers !== [] && $headers[array_key_last($headers)] === '') {
            array_pop($headers);
        }
        if ($headers === []) {
            throw new SpreadsheetException('The first row must contain column names.');
        }
        if (count($headers) > self::MAX_COLUMNS) {
            throw new SpreadsheetException('The file has more than ' . self::MAX_COLUMNS . ' columns.');
        }
        if (count($raw) > self::MAX_ROWS) {
            throw new SpreadsheetException('The file has more than ' . number_format(self::MAX_ROWS) . ' rows. Split it into smaller files.');
        }

        $width = count($headers);
        $rows = [];
        foreach ($raw as $row) {
            $row = array_slice(array_pad($row, $width, ''), 0, $width);
            $rows[] = array_map(static fn(string $v): string => trim($v), $row);
        }
        foreach ($headers as $i => $header) {
            if ($header === '') {
                $headers[$i] = 'Column ' . self::columnLetter($i);
            }
        }

        return ['headers' => array_values($headers), 'rows' => $rows];
    }

    public static function columnLetter(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26) . $letters;
        }

        return $letters;
    }

    /** @return list<list<string>> */
    private static function readCsv(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new SpreadsheetException('Could not read the file.');
        }
        // Excel's "CSV UTF-8" adds a BOM; plain "CSV" on Windows is cp1252.
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (!mb_check_encoding($content, 'UTF-8')) {
            $content = (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        if (str_contains(substr($content, 0, 1024), "\0")) {
            throw new SpreadsheetException('That file is not a CSV. Upload a .csv or .xlsx file.');
        }

        $delimiter = self::detectDelimiter($content);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new SpreadsheetException('Could not read the file.');
        }
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            /** @var list<string|null> $row */
            $rows[] = array_map(static fn(?string $v): string => (string) $v, $row);
            if (count($rows) > self::MAX_ROWS + 1) {
                break;
            }
        }
        fclose($stream);

        return $rows;
    }

    /** Comma, semicolon (European Excel) or tab — whichever splits the header line most. */
    private static function detectDelimiter(string $content): string
    {
        $firstLine = strtok($content, "\r\n");
        $firstLine = $firstLine === false ? '' : $firstLine;
        $best = ',';
        $bestCount = 0;
        foreach ([',', ';', "\t"] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /** @return list<list<string>> */
    private static function readXlsx(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new SpreadsheetException('Excel files need the PHP zip extension on the server. Upload a CSV instead.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new SpreadsheetException('That file is not a valid Excel (.xlsx) file. Older .xls files must be saved as .xlsx or CSV first.');
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat !== false && $stat['size'] > self::MAX_PART_BYTES) {
                    throw new SpreadsheetException('The Excel file is too large once unpacked. Split it into smaller files.');
                }
            }
            $sheetPath = self::firstSheetPath($zip);
            $shared = self::sharedStrings($zip);
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false) {
                throw new SpreadsheetException('The Excel file has no readable sheet.');
            }
        } finally {
            $zip->close();
        }

        return self::sheetRows($xml, $shared);
    }

    private static function firstSheetPath(\ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook === false || $rels === false) {
            // Some generators skip the relationships; fall back to the usual name.
            return 'xl/worksheets/sheet1.xml';
        }
        $wb = self::xml($workbook);
        $rs = self::xml($rels);
        $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $wb->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $sheets = $wb->xpath('//m:sheets/m:sheet');
        if ($sheets === false || $sheets === null || $sheets === []) {
            return 'xl/worksheets/sheet1.xml';
        }
        $rid = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $rs->registerXPathNamespace('p', 'http://schemas.openxmlformats.org/package/2006/relationships');
        foreach ($rs->xpath('//p:Relationship') ?: [] as $rel) {
            if ((string) $rel['Id'] === $rid) {
                $target = ltrim((string) $rel['Target'], '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private static function sharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $reader = new \XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $strings = [];
        $current = null;
        $inPhonetic = false;
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $current = '';
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = true; // furigana runs are not cell text
                } elseif ($reader->localName === 't' && $current !== null && !$inPhonetic) {
                    $current .= $reader->readString();
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si') {
                    $strings[] = (string) $current;
                    $current = null;
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = false;
                }
            }
        }
        $reader->close();

        return $strings;
    }

    /**
     * @param list<string> $shared
     * @return list<list<string>>
     */
    private static function sheetRows(string $xml, array $shared): array
    {
        $reader = new \XMLReader();
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $rows = [];
        $row = null;
        $cellIndex = 0;
        $cellType = '';
        $value = '';
        $inCell = false;

        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $row = [];
                        $cellIndex = 0;
                        if ($reader->isEmptyElement) {
                            $rows[] = [];
                            $row = null;
                        }
                        break;
                    case 'c':
                        $ref = (string) $reader->getAttribute('r');
                        $cellIndex = $ref !== '' ? self::columnIndex($ref) : $cellIndex;
                        $cellType = (string) $reader->getAttribute('t');
                        $value = '';
                        $inCell = !$reader->isEmptyElement;
                        if (!$inCell && $row !== null) {
                            $row[$cellIndex] = '';
                            $cellIndex++;
                        }
                        break;
                    case 'v':
                        if ($inCell) {
                            $value = $reader->readString();
                        }
                        break;
                    case 't':
                        if ($inCell && $cellType === 'inlineStr') {
                            $value .= $reader->readString();
                        }
                        break;
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'c' && $inCell && $row !== null) {
                    $row[$cellIndex] = match ($cellType) {
                        's' => $shared[(int) $value] ?? '',
                        'b' => $value === '1' ? 'TRUE' : 'FALSE',
                        'e' => '',
                        default => self::cleanNumber($value, $cellType),
                    };
                    $cellIndex++;
                    $inCell = false;
                } elseif ($reader->localName === 'row' && $row !== null) {
                    $rows[] = self::denseRow($row);
                    $row = null;
                    if (count($rows) > self::MAX_ROWS + 1) {
                        break;
                    }
                }
            }
        }
        $reader->close();

        return $rows;
    }

    /** Excel writes 0.1+0.2 style floats ("1500.0000000002"); show what the user typed. */
    private static function cleanNumber(string $value, string $type): string
    {
        if ($type === 'str' || $type === 'inlineStr' || !is_numeric($value)) {
            return $value;
        }
        if (preg_match('/^-?\d+$/', $value) === 1) {
            return $value;
        }

        return rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
    }

    /**
     * @param array<int, string> $sparse
     * @return list<string>
     */
    private static function denseRow(array $sparse): array
    {
        if ($sparse === []) {
            return [];
        }
        $width = min(max(array_keys($sparse)) + 1, self::MAX_COLUMNS + 1);
        $dense = [];
        for ($i = 0; $i < $width; $i++) {
            $dense[] = $sparse[$i] ?? '';
        }

        return $dense;
    }

    /** "AB12" → 27 (zero-based column). */
    private static function columnIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', strtoupper($ref), $m);
        $index = 0;
        foreach (str_split($m[0] ?? 'A') as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }

    private static function xml(string $content): \SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_use_internal_errors($previous);
        }
        if ($xml === false) {
            throw new SpreadsheetException('The Excel file is damaged and could not be read.');
        }

        return $xml;
    }
}
