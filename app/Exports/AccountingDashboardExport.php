<?php

namespace App\Exports;

use App\Domains\Accounting\Support\DashboardReport;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * WithStrictNullComparison: without it Laravel Excel treats 0 as empty, so
 * zero KPI figures and aging buckets came out as blank cells — the dashboard
 * PDF renders them as 0.00, so the two exports disagreed.
 */
class AccountingDashboardExport implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithTitle
{
    public function __construct(
        private readonly array $data,
    ) {
    }

    public function title(): string
    {
        return 'Accounting Dashboard';
    }

    public function array(): array
    {
        $report = DashboardReport::build($this->data);
        $rows = [['Accounting Dashboard']];

        foreach ($report['meta'] as $line) {
            $rows[] = array_map('spreadsheet_safe', $line);
        }

        foreach ($report['sections'] as $section) {
            $rows[] = [];
            $rows[] = [spreadsheet_safe($section['title'])];
            $rows[] = $section['header'];

            foreach ($section['rows'] as $row) {
                $rows[] = array_map('spreadsheet_safe', $row);
            }
        }

        return $rows;
    }
}
