<?php

namespace App\Exports\Concerns;

trait SanitizesExportValues
{
    /**
     * Neutralize Excel/OOXML formula injection (CWE-1236) on string cell values.
     * Any string starting with =, +, -, @, \t, or \r (after optional leading whitespace)
     * is prefixed with a single quote so spreadsheet apps treat it as literal text
     * and PhpSpreadsheet does not emit an <f> formula node.
     */
    protected function sanitizeExportCell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        if (preg_match('/^[\t\r\n ]*[=+\-@]|^[\t\r]/', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }
}
