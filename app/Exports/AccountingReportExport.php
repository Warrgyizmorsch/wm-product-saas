<?php

namespace App\Exports;

use App\Domains\Accounting\Support\ReportTables;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * One accounting report as a single sheet: title, filter lines, then each
 * table with its heading, rows and totals. See ReportTables::build().
 */
/**
 * WithStrictNullComparison: without it Laravel Excel treats 0 as empty, so
 * zero balances, totals and differences came out as blank cells.
 */
class AccountingReportExport implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithTitle
{
    public function __construct(
        private readonly array $report,
    ) {
    }

    public function title(): string
    {
        // Excel sheet names are limited to 31 characters and a few symbols.
        return mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], ' ', $this->report['title']), 0, 31);
    }

    public function array(): array
    {
        // Every cell goes through spreadsheet_safe(): descriptions, narrations and
        // master names reach these rows verbatim, so a value starting with =, +,
        // - or @ would otherwise be evaluated as a formula when the file is opened.
        $rows = [[$this->report['title']]];

        foreach ($this->report['meta'] as $line) {
            $rows[] = array_map('spreadsheet_safe', $line);
        }

        foreach ($this->report['sections'] as $section) {
            $rows[] = [];
            $rows[] = [spreadsheet_safe($section['title'])];
            $rows[] = $section['header'];

            foreach ([...$section['rows'], ...$section['footer']] as $row) {
                $rows[] = array_map('spreadsheet_safe', $row);
            }
        }

        return $rows;
    }
}
