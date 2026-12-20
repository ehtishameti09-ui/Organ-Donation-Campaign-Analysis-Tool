<?php

namespace App\Support;

/**
 * CSV cells that are safe to open in a spreadsheet.
 *
 * Excel, LibreOffice and Google Sheets run a cell that starts with = + - @ (or a
 * tab or carriage return followed by one) as a formula. Several exported values
 * are typed by users (hospital names, notes, reasons), so a value such as
 * =HYPERLINK("http://bad.example","Verify") would become a live phishing link
 * for whoever opens the file. This is CSV (formula) injection.
 *
 * Such a value gets a leading apostrophe, which spreadsheets read as "this is
 * text" and do not show. Real numbers ("-3", "-12.5") are left as numbers.
 * Every CSV the API produces goes through here; src/utils/csv.js is the
 * frontend's copy of the same rule.
 */
final class Csv
{
    private const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    /** The value made formula-safe, unquoted (for fputcsv, which quotes itself). */
    public static function neutralise(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return $value ? '1' : '';
        }

        $s = (string) $value;
        if ($s === '' || is_int($value) || is_float($value) || is_numeric($s)) {
            return $s;
        }

        return in_array($s[0], self::FORMULA_START, true) ? "'".$s : $s;
    }

    /** One formula-safe, quoted cell. */
    public static function cell(mixed $value): string
    {
        return '"'.str_replace('"', '""', self::neutralise($value)).'"';
    }

    /** One CSV line (no line ending). */
    public static function line(array $values): string
    {
        return implode(',', array_map([self::class, 'cell'], $values));
    }
}
