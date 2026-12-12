<?php

namespace Database\Seeders\Support;

/**
 * Anand Plaza Mineral demo: every product is a bag. Each product number n (1, 2, 3 ...) is one pack size of one variant:
 *   n 1-4 = variant 1 (25, 50, 500, 1000 kg bag), n 5-8 = variant 2, n 9-12 = variant 3, n 13-16 = variant 4, n 17-20 = variant 5.
 * Name "Mineral Raw Material 2 (50 kg bag)", unit of measure Bag, product weight = the bag weight in kg.
 * Prices are set per kg and multiplied by the bag weight, so the old Kg quantities of the demo orders keep their value
 * when they are turned into bags (bags()).
 */
final class MineralCatalog
{
    /** kg per bag, by position inside a variant */
    private const PACKS = [25, 50, 500, 1000];

    private const LABEL = ['RM' => 'Mineral Raw Material', 'FG' => 'Mineral Finished Goods', 'FFG' => 'Mineral Final Finished Goods'];

    /** variant => [cost per kg, selling per kg] */
    private const RATE = [
        'RM' => [1 => [18, 22.5], 2 => [24, 30], 3 => [31, 38.75], 4 => [42, 52.5], 5 => [55, 68.75]],
        'FG' => [1 => [60, 85], 2 => [75, 105], 3 => [95, 130], 4 => [65, 90], 5 => [80, 110]],
        'FFG' => [1 => [48, 66], 2 => [74, 98], 3 => [104, 136], 4 => [140, 184], 5 => [208, 272]],
    ];

    /** Empty packing bags: key => [name, kg it holds (null = universal, any size), cost of one bag]. */
    private const PACKING_BAGS = [
        'U' => ['Mineral Packing Bag (universal)', null, 9],
        '25' => ['Mineral Packing Bag (25 kg)', 25, 6],
        '50' => ['Mineral Packing Bag (50 kg)', 50, 9],
        '500' => ['Mineral Packing Bag (500 kg)', 500, 60],
        '1000' => ['Mineral Packing Bag (1000 kg)', 1000, 95],
    ];

    /** @return array<string,array{0:string,1:?int,2:int}> */
    public static function packingBags(): array
    {
        return self::PACKING_BAGS;
    }

    /** Product family key shared by the four pack sizes of a variant and its unpacked kg product, for example "FG-1". */
    public static function family(string $group, int $variant): string
    {
        return $group.'-'.$variant;
    }

    /** Name of the family key above, for example "Mineral Final Finished Goods 1". */
    public static function familyName(string $group, int $variant): string
    {
        return self::LABEL[$group].' '.$variant;
    }

    /** Unpacked (loose, in kg) product of a variant. Only made groups (FG, FFG) have one. */
    public static function unpackedName(string $group, int $variant): string
    {
        return self::LABEL[$group].' '.$variant.' (unpacked)';
    }

    /** @return array{0:float,1:float} cost and selling price of one kg of a variant */
    public static function perKg(string $group, int $variant): array
    {
        return self::RATE[$group][$variant];
    }

    public static function pack(int $n): int
    {
        return self::PACKS[($n - 1) % 4];
    }

    public static function variant(int $n): int
    {
        return intdiv($n - 1, 4) + 1;
    }

    public static function name(string $group, int $n): string
    {
        return self::LABEL[$group].' '.self::variant($n).' ('.self::pack($n).' kg bag)';
    }

    /** @return array{0:float,1:float} cost and selling price of one bag */
    public static function prices(string $group, int $n): array
    {
        [$cost, $sell] = self::RATE[$group][self::variant($n)];

        return [$cost * self::pack($n), $sell * self::pack($n)];
    }

    /**
     * Bags for a quantity written the old way: Kg for raw material and finished goods, pieces for final finished goods
     * (a piece counts as 25 kg). At least one bag.
     */
    public static function bags(string $group, int $n, float $oldQty): float
    {
        $kg = $group === 'FFG' ? $oldQty * 25 : $oldQty;

        return (float) max(1, round($kg / self::pack($n)));
    }
}
