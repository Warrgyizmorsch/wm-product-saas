<?php

namespace App\Domains\Projects\Exports\Concerns;

trait SanitizesFormulaCells
{
    /**
     * Neutralize spreadsheet formula injection (CWE-1236) across a mapped export row
     * while preserving negative numeric strings (e.g. "-1,250.00").
     *
     * @param array<int|string, mixed> $row
     * @return array<int|string, mixed>
     */
    protected function sanitizeExportRow(array $row): array
    {
        return array_map($this->sanitizeExportCell(...), $row);
    }

    protected function sanitizeExportCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        if (preg_match('/^-[\d,]+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        if (preg_match('/^\s*[=+\-@\t\r]/', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }
}
