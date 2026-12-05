<?php

namespace App\Exports\Concerns;

trait NeutralizesFormulas
{
    /**
     * Prefix a quote so Excel/Calc (and PhpSpreadsheet's auto-size pass) read text that
     * starts with = + - @ tab CR as plain text, never as a formula.
     */
    protected static function neutralizeFormula(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false
            ? "'" . $value
            : $value;
    }
}
