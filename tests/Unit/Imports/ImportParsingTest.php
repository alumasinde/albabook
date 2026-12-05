<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Modules\Imports\Spreadsheet\SpreadsheetException;
use App\Modules\Imports\Spreadsheet\SpreadsheetReader;
use App\Modules\Imports\Spreadsheet\SpreadsheetWriter;
use App\Modules\Imports\Support\ColumnGuesser;
use App\Modules\Imports\Support\ImportValues;
use PHPUnit\Framework\TestCase;

final class ImportParsingTest extends TestCase
{
    public function testDatesAsKenyansTypeThemAndAsExcelStoresThem(): void
    {
        foreach (['2026-12-20', '20/12/2026', '20-12-26', '20.12.2026', '46376', '20 Dec 2026', 'Dec 20, 2026', '20 Desemba 2026', '12/20/2026'] as $input) {
            self::assertSame('2026-12-20', ImportValues::calendarDate($input), $input);
        }
        self::assertSame('2026-04-03', ImportValues::calendarDate('03/04/2026'), 'day first');
        self::assertNull(ImportValues::calendarDate('31/02/2026'));
        self::assertNull(ImportValues::calendarDate('tomorrow'));
    }

    public function testTimes(): void
    {
        foreach (['14:30' => '14:30', '2:30 PM' => '14:30', '2.30pm' => '14:30', '1430' => '14:30', '9am' => '09:00', '0.4375' => '10:30', '12am' => '00:00'] as $in => $out) {
            self::assertSame($out, ImportValues::time((string) $in), (string) $in);
        }
        self::assertNull(ImportValues::time('9'), 'a bare hour is ambiguous');
        self::assertNull(ImportValues::time('25:00'));
    }

    public function testMoneyPricesAndDurations(): void
    {
        self::assertSame(150000, ImportValues::money('KSh 1,500.00'));
        self::assertSame(150000, ImportValues::money('1500/-'));
        self::assertNull(ImportValues::money('free'));
        self::assertSame(['range', null, 150000, 250000], ImportValues::price('1500 - 2500'));
        self::assertSame(['from', null, 80000, null], ImportValues::price('Kuanzia 800'));
        self::assertNull(ImportValues::price('2500-1500'));
        self::assertSame(90, ImportValues::minutes('1h 30m'));
        self::assertSame(90, ImportValues::minutes('1:30'));
        self::assertSame(60, ImportValues::minutes('saa 1'));
        self::assertNull(ImportValues::minutes('long'));
    }

    public function testHeadersInEnglishAndKiswahiliAreGuessed(): void
    {
        $fields = [
            ['key' => 'full_name', 'label' => 'Full name', 'aliases' => ['name', 'jina', 'customer']],
            ['key' => 'first_name', 'label' => 'First name', 'aliases' => []],
            ['key' => 'phone', 'label' => 'Phone', 'aliases' => ['phone', 'phone no', 'simu']],
            ['key' => 'email', 'label' => 'Email', 'aliases' => ['barua pepe']],
        ];
        self::assertSame(['full_name', 'phone', 'email', ''], ColumnGuesser::guess(['Jina', 'Phone No.', 'Barua Pepe', 'Birthday'], $fields));
        self::assertSame(['first_name', 'phone', ''], ColumnGuesser::guess(['First Name', 'Customer Phone', 'Customer Phone 2'], $fields), 'each field once');
    }

    public function testXlsxRoundTripKeepsTextLeadingZerosAndUnicode(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'x');
        self::assertIsString($path);
        file_put_contents($path, SpreadsheetWriter::xlsx([['Name', 'Phone'], ['Wanjirũ & Co <b>', '0712345678'], ['', ''], ['Brian', '+254722000111']]));
        $sheet = SpreadsheetReader::read($path, 'xlsx');
        unlink($path);
        self::assertSame(['Name', 'Phone'], $sheet['headers']);
        self::assertSame([['Wanjirũ & Co <b>', '0712345678'], ['Brian', '+254722000111']], $sheet['rows'], 'blank rows dropped');
    }

    public function testCsvSemicolonsCp1252AndFormulaInjection(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'c');
        self::assertIsString($path);
        file_put_contents($path, (string) mb_convert_encoding("Jina;Simu\r\nJosé;0712 345 678\r\n", 'Windows-1252', 'UTF-8'));
        self::assertSame([['José', '0712 345 678']], SpreadsheetReader::read($path, 'csv')['rows']);

        file_put_contents($path, SpreadsheetWriter::csv([['Name'], ['=HYPERLINK("x")'], ['+254712345678']]));
        $rows = SpreadsheetReader::read($path, 'csv')['rows'];
        unlink($path);
        self::assertSame("'=HYPERLINK(\"x\")", $rows[0][0], 'formulas are neutralised in exported files');
        self::assertSame('+254712345678', $rows[1][0], 'phone numbers are left alone');
    }

    public function testBinaryJunkIsNotACsv(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'b');
        self::assertIsString($path);
        file_put_contents($path, "a,b\n\0\0\0\x01");
        try {
            $this->expectException(SpreadsheetException::class);
            SpreadsheetReader::read($path, 'csv');
        } finally {
            unlink($path);
        }
    }
}
