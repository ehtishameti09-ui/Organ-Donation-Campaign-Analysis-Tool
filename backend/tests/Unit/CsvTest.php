<?php

namespace Tests\Unit;

use App\Support\Csv;
use PHPUnit\Framework\TestCase;

/** App\Support\Csv: exported cells must not run as spreadsheet formulas. */
class CsvTest extends TestCase
{
    public function test_formula_starts_are_turned_into_text(): void
    {
        foreach (['=1+1', '+1+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1", '=HYPERLINK("http://x","Verify")'] as $value) {
            $this->assertSame("'".$value, Csv::neutralise($value), json_encode($value));
        }
    }

    public function test_ordinary_text_and_numbers_are_unchanged(): void
    {
        $this->assertSame('CMH Rawalpindi', Csv::neutralise('CMH Rawalpindi'));
        $this->assertSame('a=b', Csv::neutralise('a=b'));
        $this->assertSame('-3', Csv::neutralise('-3'));
        $this->assertSame('-12.5', Csv::neutralise(-12.5));
        $this->assertSame('42', Csv::neutralise(42));
        $this->assertSame('<10', Csv::neutralise('<10'));
        $this->assertSame('', Csv::neutralise(null));
        $this->assertSame('2026-12-20', Csv::neutralise('2026-12-20'));
    }

    public function test_cells_are_quoted_and_quotes_escaped_once(): void
    {
        $this->assertSame('"He said ""hi"""', Csv::cell('He said "hi"'));
        $this->assertSame('"\'=HYPERLINK(""http://x"",""Verify"")"', Csv::cell('=HYPERLINK("http://x","Verify")'));
        $this->assertSame('"a","\'-b","3"', Csv::line(['a', '-b', 3]));
    }
}
