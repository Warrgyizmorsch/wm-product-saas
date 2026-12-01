<?php

namespace App\Domains\Projects\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Query-backed variant of ProjectReportExport so Excel downloads stream
 * rows in chunks via FromQuery instead of preloading full collections.
 */
class ProjectReportQueryExport implements FromQuery, ShouldAutoSize, WithCustomChunkSize, WithEvents, WithHeadings, WithMapping, WithStyles, WithTitle, WithStrictNullComparison
{
    private readonly ProjectReportExport $formatter;

    public function __construct(
        string $reportType,
        private readonly Builder $query,
    ) {
        $this->formatter = new ProjectReportExport($reportType);
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function title(): string
    {
        return $this->formatter->title();
    }

    public function headings(): array
    {
        return $this->formatter->headings();
    }

    public function map($row): array
    {
        return $this->formatter->map($row);
    }

    public function styles(Worksheet $sheet): array
    {
        return $this->formatter->styles($sheet);
    }

    public function registerEvents(): array
    {
        return $this->formatter->registerEvents();
    }
}
