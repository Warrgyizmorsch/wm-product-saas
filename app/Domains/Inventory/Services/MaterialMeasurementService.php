<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Models\Product;
use App\Domains\Inventory\Models\Uom;
use InvalidArgumentException;

class MaterialMeasurementService
{
    public const TYPE_COUNT = 'count';
    public const TYPE_WEIGHT = 'weight';
    public const TYPE_LINEAR = 'linear';
    public const TYPE_SHEET = 'sheet';

    public const VALID_TYPES = [
        self::TYPE_COUNT,
        self::TYPE_WEIGHT,
        self::TYPE_LINEAR,
        self::TYPE_SHEET,
    ];

    private function toGrams(float $value, string $unit): float
    {
        return match (strtolower(trim($unit))) {
            'mg', 'milligram', 'milligrams' => $value / 1000.0,
            'g', 'gram', 'grams' => $value,
            'kg', 'kilogram', 'kilograms' => $value * 1000.0,
            'ton', 'tons', 't', 'mt', 'tonne', 'tonnes' => $value * 1000000.0,
            'lb', 'lbs', 'pound', 'pounds' => $value * 453.59237,
            default => throw new InvalidArgumentException("Unsupported weight unit [{$unit}]. Supported: mg, g, kg, ton, lbs."),
        };
    }

    private function toMillimeters(float $value, ?string $unit): float
    {
        return match (strtolower(trim($unit ?: 'mm'))) {
            'mm', 'millimeter', 'millimeters' => $value,
            'cm', 'centimeter', 'centimeters' => $value * 10.0,
            'm', 'mtr', 'meter', 'meters' => $value * 1000.0,
            'in', 'inch', 'inches' => $value * 25.4,
            'ft', 'foot', 'feet' => $value * 304.8,
            default => throw new InvalidArgumentException("Unsupported dimension unit [{$unit}]. Supported: mm, cm, m/mtr, inch, ft."),
        };
    }

    /**
     * Derive canonical product UOM quantity from measurement type and physical inputs.
     * Enforces strict type-safety and explicit conversion rules.
     */
    public function calculateCanonicalQuantity(Product $product, string $measurementType, array $measurements): float
    {
        $uom = $product->uom ?? ($product->uom_id ? Uom::find($product->uom_id) : null);
        $uomCode = strtolower(trim($uom->code ?? $uom->name ?? 'pcs'));
        $inputDimUnit = $measurements['dimension_unit'] ?? 'mm';
        $productDimUnit = $product->dimension_unit ?: 'mm';

        switch ($measurementType) {
            case self::TYPE_COUNT:
                $pieces = (float) ($measurements['pieces'] ?? $measurements['quantity'] ?? 1);
                if ($pieces <= 0) {
                    throw new InvalidArgumentException("Count measurement pieces must be greater than zero.");
                }
                return round($pieces, 4);

            case self::TYPE_WEIGHT:
                $weight = (float) ($measurements['weight'] ?? 0);
                $unit = strtolower(trim($measurements['weight_unit'] ?? 'kg'));

                if ($weight <= 0) {
                    throw new InvalidArgumentException("Weight measurement must be greater than zero.");
                }

                $inputGrams = $this->toGrams($weight, $unit);

                if (in_array($uomCode, ['mg', 'milligram', 'milligrams'], true)) {
                    return round($inputGrams * 1000.0, 4);
                }
                if (in_array($uomCode, ['g', 'gram', 'grams'], true)) {
                    return round($inputGrams, 4);
                }
                if (in_array($uomCode, ['kg', 'kilogram', 'kilograms'], true)) {
                    return round($inputGrams / 1000.0, 4);
                }
                if (in_array($uomCode, ['ton', 'tons', 't', 'mt', 'tonne', 'tonnes'], true)) {
                    return round($inputGrams / 1000000.0, 4);
                }
                if (in_array($uomCode, ['lb', 'lbs', 'pound', 'pounds'], true)) {
                    return round($inputGrams / 453.59237, 4);
                }

                throw new InvalidArgumentException(
                    "Product [{$product->name}] has UOM [{$uomCode}], which is not a supported weight unit (mg, g, kg, ton, lbs)."
                );

            case self::TYPE_LINEAR:
                $lengthRaw = (float) ($measurements['length'] ?? 0);
                $pieces = max(1, (int) ($measurements['pieces'] ?? 1));

                if ($lengthRaw <= 0) {
                    throw new InvalidArgumentException("Linear measurement length must be greater than zero.");
                }

                $totalMm = $this->toMillimeters($lengthRaw, $inputDimUnit) * $pieces;

                if (in_array($uomCode, ['mtr', 'meter', 'meters', 'm'], true)) {
                    return round($totalMm / 1000.0, 4);
                }
                if (in_array($uomCode, ['cm', 'centimeter', 'centimeters'], true)) {
                    return round($totalMm / 10.0, 4);
                }
                if (in_array($uomCode, ['mm', 'millimeter', 'millimeters'], true)) {
                    return round($totalMm, 4);
                }
                if (in_array($uomCode, ['in', 'inch', 'inches'], true)) {
                    return round($totalMm / 25.4, 4);
                }
                if (in_array($uomCode, ['ft', 'foot', 'feet'], true)) {
                    return round($totalMm / 304.8, 4);
                }

                if (in_array($uomCode, ['pcs', 'pieces', 'pc'], true)) {
                    $standardLengthRaw = (float) ($product->length ?? 0);
                    if ($standardLengthRaw <= 0) {
                        throw new InvalidArgumentException(
                            "Product [{$product->name}] is measured in Pieces but has no standard length defined."
                        );
                    }
                    $standardLengthMm = $this->toMillimeters($standardLengthRaw, $productDimUnit);
                    return round($totalMm / $standardLengthMm, 4);
                }

                throw new InvalidArgumentException(
                    "Product [{$product->name}] has UOM [{$uomCode}], which does not support linear conversion (expected Mtr, cm, mm, inch, ft, or Pieces)."
                );

            case self::TYPE_SHEET:
                $lengthRaw = (float) ($measurements['length'] ?? 0);
                $widthRaw = (float) ($measurements['width'] ?? 0);
                $pieces = max(1, (int) ($measurements['pieces'] ?? 1));

                if ($lengthRaw <= 0 || $widthRaw <= 0) {
                    throw new InvalidArgumentException("Sheet measurement length and width must be greater than zero.");
                }

                $lengthMm = $this->toMillimeters($lengthRaw, $inputDimUnit);
                $widthMm = $this->toMillimeters($widthRaw, $inputDimUnit);
                $areaM2 = ($lengthMm / 1000.0) * ($widthMm / 1000.0) * $pieces;

                if (in_array($uomCode, ['sqm', 'm2', 'sq.m', 'square meter', 'square meters'], true)) {
                    return round($areaM2, 4);
                }

                if (in_array($uomCode, ['sqft', 'sq.ft', 'square foot', 'square feet'], true)) {
                    return round($areaM2 * 10.7639104, 4);
                }

                if (in_array($uomCode, ['pcs', 'pieces', 'pc'], true)) {
                    $stdLengthRaw = (float) ($product->length ?? 0);
                    $stdWidthRaw = (float) ($product->width ?? 0);
                    if ($stdLengthRaw <= 0 || $stdWidthRaw <= 0) {
                        throw new InvalidArgumentException(
                            "Product [{$product->name}] is measured in Pieces but has no standard length and width defined."
                        );
                    }
                    $standardArea = $this->toMillimeters($stdLengthRaw, $productDimUnit) * $this->toMillimeters($stdWidthRaw, $productDimUnit);
                    $actualArea = $lengthMm * $widthMm * $pieces;
                    return round($actualArea / $standardArea, 4);
                }

                throw new InvalidArgumentException(
                    "Product [{$product->name}] has UOM [{$uomCode}], which does not support sheet conversion (expected SqM, SqFt, or Pieces with standard dimensions)."
                );

            default:
                throw new InvalidArgumentException("Unsupported measurement type [{$measurementType}].");
        }
    }

    /**
     * Automatically infer the appropriate measurement type from product UOM and dimension attributes.
     */
    public function inferMeasurementType(Product $product): string
    {
        $uom = $product->uom ?? ($product->uom_id ? Uom::find($product->uom_id) : null);
        $uomCode = strtolower(trim($uom->code ?? $uom->name ?? 'pcs'));

        if (in_array($uomCode, ['mtr', 'meter', 'meters', 'm', 'mm', 'cm', 'inch', 'ft'], true)) {
            return self::TYPE_LINEAR;
        }

        if (in_array($uomCode, ['sqm', 'm2', 'sq.m', 'sqft', 'sq.ft', 'square meter', 'square meters'], true)) {
            return self::TYPE_SHEET;
        }

        if (in_array($uomCode, ['kg', 'kilogram', 'kilograms', 'g', 'gram', 'grams', 'ton', 'lbs', 'mg'], true)) {
            return self::TYPE_WEIGHT;
        }

        // Discrete items (pieces / units): check dimensional attributes
        $length = (float) ($product->length ?? 0);
        $width = (float) ($product->width ?? 0);

        if ($length > 0 && $width > 0) {
            return self::TYPE_SHEET;
        }

        if ($length > 0 && $width <= 0) {
            return self::TYPE_LINEAR;
        }

        $weight = (float) ($product->weight ?? 0);
        if ($weight > 0 && !empty($product->weight_unit)) {
            return self::TYPE_WEIGHT;
        }

        return self::TYPE_COUNT;
    }
}
