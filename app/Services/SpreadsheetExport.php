<?php

namespace App\Services;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Excel (.xlsx) download of a query's rows, for the admin exports.
 *
 * - Header row in bold, frozen, with filter buttons.
 * - Every value is stored as text, so phone numbers and PIN codes are not
 *   turned into 9.19E+11 or lose leading zeros, and text such as "=..." is
 *   never run as a formula.
 * - IDs are numbers and date columns are real Excel dates, so both sort properly.
 * - Long-text columns get a fixed width; other columns fit their content.
 */
class SpreadsheetExport
{
    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Excel refuses longer cell values. */
    private const MAX_CELL_LENGTH = 32767;

    /** Widest a column is allowed to grow when it fits its content. */
    private const MAX_AUTO_WIDTH = 45;

    /**
     * @param array<string, string> $columns     attribute => column heading, in order
     * @param array<int, string>    $dateColumns attributes written as dates
     * @param array<string, int>    $wideColumns long-text attributes => fixed column width
     */
    public static function download(
        Builder $query,
        array $columns,
        string $filename,
        string $sheetTitle,
        array $dateColumns = ['created_at'],
        array $wideColumns = []
    ): StreamedResponse {
        $spreadsheet = self::build($query, $columns, $sheetTitle, $dateColumns, $wideColumns);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => self::CONTENT_TYPE,
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    public static function build(
        Builder $query,
        array $columns,
        string $sheetTitle,
        array $dateColumns = ['created_at'],
        array $wideColumns = []
    ): Spreadsheet {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setCreator('AINET')->setTitle($sheetTitle);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($sheetTitle, 0, 31));

        $keys = array_keys($columns);
        $lastColumn = Coordinate::stringFromColumnIndex(count($keys));

        foreach (array_values($columns) as $index => $heading) {
            $sheet->setCellValue([$index + 1, 1], $heading);
        }

        // Read in batches of 500 so relations from ->with() are loaded per batch.
        // Callers must sort on a unique column last (e.g. ->orderBy('id')): batches
        // are taken by offset, and ties in the sort could otherwise skip or repeat rows.
        $row = 1;
        foreach ($query->lazy(500) as $record) {
            $row++;
            foreach ($keys as $index => $key) {
                $value = $record->{$key};
                if ($value === null || $value === '') {
                    continue;
                }

                $cell = [$index + 1, $row];

                if (in_array($key, $dateColumns, true)) {
                    $date = $value instanceof DateTimeInterface ? $value : Carbon::parse($value);
                    $sheet->setCellValue($cell, ExcelDate::PHPToExcel($date));
                } elseif ($key === 'id' && is_numeric($value)) {
                    $sheet->setCellValue($cell, (int) $value);
                } else {
                    if (is_array($value) || is_object($value)) {
                        $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                    $sheet->setCellValueExplicit($cell, self::cleanText((string) $value), DataType::TYPE_STRING);
                }
            }
        }

        $lastRow = max($row, 1);

        // Header: bold white on AINET ink blue, frozen, with filters.
        $header = $sheet->getStyle("A1:{$lastColumn}1");
        $header->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1D2638');
        $header->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");
        $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        foreach ($keys as $index => $key) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);

            if (in_array($key, $dateColumns, true) && $lastRow > 1) {
                $sheet->getStyle("{$letter}2:{$letter}{$lastRow}")->getNumberFormat()->setFormatCode('dd-mmm-yyyy hh:mm');
            }

            if (isset($wideColumns[$key])) {
                $sheet->getColumnDimension($letter)->setWidth($wideColumns[$key]);
            } else {
                $sheet->getColumnDimension($letter)->setAutoSize(true);
            }
        }

        // Fit columns to their content, but never wider than MAX_AUTO_WIDTH.
        $sheet->calculateColumnWidths();
        foreach ($keys as $index => $key) {
            $dimension = $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1));
            if ($dimension->getAutoSize() && $dimension->getWidth() > self::MAX_AUTO_WIDTH) {
                $dimension->setAutoSize(false);
                $dimension->setWidth(self::MAX_AUTO_WIDTH);
            }
        }

        $sheet->setSelectedCell('A2');

        return $spreadsheet;
    }

    /**
     * Text Excel can store: broken UTF-8 repaired, characters XML forbids
     * removed (e.g. U+FFFE pasted into a form, which makes Excel report the
     * whole file as damaged), and cut to Excel's cell limit.
     */
    private static function cleanText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? $text;

        return mb_substr($text, 0, self::MAX_CELL_LENGTH);
    }
}
