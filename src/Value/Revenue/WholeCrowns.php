<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

/**
 * Haléře → whole crowns for the Revenue page. Parts rounded one by one may miss their total by a crown or two; here the
 * largest part takes the difference, so what stands under a total always adds up to it.
 */
final readonly class WholeCrowns
{
    public static function of(int $haler): int
    {
        return (int) round($haler / 100);
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, int> $parts in haléře
     * @return array<TKey, int> in crowns, together exactly $total
     */
    public static function split(int $total, array $parts): array
    {
        $crowns = array_map(self::of(...), $parts);
        $missing = $total - array_sum($crowns);

        if ($missing === 0 || $crowns === []) {
            return $crowns;
        }

        $largest = array_key_first($crowns);

        foreach ($crowns as $key => $value) {
            if (abs($value) > abs($crowns[$largest])) {
                $largest = $key;
            }
        }

        $crowns[$largest] += $missing;

        return $crowns;
    }
}
