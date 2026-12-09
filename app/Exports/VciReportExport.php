<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

class VciReportExport implements FromArray, ShouldAutoSize, WithStrictNullComparison, WithTitle
{
    public function __construct(
        private readonly array $report,
    ) {
    }

    public function title(): string
    {
        return mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], ' ', $this->report['code'] . ' ' . $this->report['name']), 0, 31);
    }

    public function array(): array
    {
        $rows = [[$this->report['title']]];

        foreach ($this->report['meta'] as $line) {
            $rows[] = $line;
        }

        foreach ($this->report['sections'] as $section) {
            $rows[] = [];
            $rows[] = [$section['title']];
            $rows[] = $section['header'];

            foreach ([...$section['rows'], ...$section['footer']] as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
