<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A CSV to download, safe to open in a spreadsheet: a cell people typed that starts like a formula is kept as text.
 */
class Csv
{
    public static function download(string $name, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows) {
            $out = fopen('php://output', 'w');
            // the BOM tells Excel it's UTF-8, so accented names come out right
            fwrite($out, "\u{FEFF}");

            foreach ([$headings, ...$rows] as $row) {
                // escape is passed explicitly: leaving it out is deprecated, and the notice ends up in the file
                fputcsv($out, array_map(self::cell(...), $row), escape: '');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function cell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/\A\s*[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
