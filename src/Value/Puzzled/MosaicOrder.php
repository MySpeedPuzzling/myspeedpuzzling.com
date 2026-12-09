<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Puzzled;

use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardBackdrop;

/**
 * The order of the colour slide's mosaic (docs/features/puzzled-2026.md "Colours"): a year's covers sorted by their
 * mean colour (mean()) so they read as a rainbow - the colourful ones by hue on the OKLCH circle (reds, oranges, yellows,
 * greens, teals, blues, purples, pinks; a brown is a dull orange and sits with them), then the greys from white to
 * black, then covers whose colour is not known. Pure and deterministic: the same covers give the same order. Applied when the mosaic is drawn, so the
 * order can be tuned without recomputing any recap.
 */
final class MosaicOrder
{
    /** A year with more covers is sampled evenly down to this many (a tile stays big enough to see a picture) */
    public const int MAX_TILES = 600;

    /** Where the rainbow starts on the OKLCH hue circle: true reds sit at ≈ 20-40°, crimson and magenta at the end */
    private const float HUE_START = 10.0;

    /** Below this chroma a mean colour is a grey (a mean is duller than the analyzer's palette colours, its line 0.035) */
    private const float GREY_CHROMA = 0.02;

    private const int GROUP_COLOUR = 0;
    private const int GROUP_GREY = 1;
    private const int GROUP_UNKNOWN = 2;

    /**
     * @template T
     * @param list<T> $items
     * @param callable(T): (null|string) $hexOf the item's main colour `#rrggbb`, null when not known
     * @return list<T>
     */
    public static function sort(array $items, callable $hexOf): array
    {
        $keyed = [];

        foreach ($items as $index => $item) {
            $keyed[] = [self::key($hexOf($item)), $index, $item];
        }

        usort($keyed, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $entry): mixed => $entry[2], $keyed);
    }

    /**
     * At most $max items, taken evenly over the whole list (its order kept) - every part of the rainbow stays
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    public static function sample(array $items, int $max): array
    {
        $count = count($items);

        if ($count <= $max) {
            return $items;
        }

        $sampled = [];

        for ($i = 0; $i < $max; $i++) {
            $sampled[] = $items[intdiv($i * $count, $max)];
        }

        return $sampled;
    }

    /**
     * The sort key of a colour: its group, then the hue (colourful) or the lightness, light first (greys)
     *
     * @return array{int, float}
     */
    public static function key(null|string $hex): array
    {
        if ($hex === null || preg_match('/^#[0-9a-f]{6}$/i', $hex) !== 1) {
            return [self::GROUP_UNKNOWN, 0.0];
        }

        [$lightness, $chroma, $hue] = self::oklch($hex);

        if ($chroma < self::GREY_CHROMA) {
            return [self::GROUP_GREY, -$lightness];
        }

        return [self::GROUP_COLOUR, fmod($hue - self::HUE_START + 360, 360)];
    }

    /**
     * The colour a cover is sorted by: its mean colour - what a small tile looks like from arm's length, so neighbours
     * in the mosaic blend into a gradient (a busy picture's largest colour said little about how its tile looks).
     * From the `colors` analysis' palette (each colour by its share), or from a cover's pixels when not analysed.
     *
     * @param list<array{string, float}> $colours `#rrggbb` and its weight
     */
    public static function mean(array $colours): null|string
    {
        $sum = [0.0, 0.0, 0.0];
        $weight = 0.0;

        foreach ($colours as [$hex, $share]) {
            if ($share <= 0 || preg_match('/^#[0-9a-f]{6}$/i', $hex) !== 1) {
                continue;
            }

            $hex = ltrim($hex, '#');

            foreach ([0, 1, 2] as $channel) {
                $sum[$channel] += $share * self::linear(hexdec(substr($hex, 2 * $channel, 2)) / 255);
            }

            $weight += $share;
        }

        if ($weight <= 0) {
            return null;
        }

        return sprintf('#%02x%02x%02x', ...array_map(static fn (float $linear): int => (int) round(255 * self::encoded($linear / $weight)), $sum));
    }

    /**
     * The lightness (OKLab L, 0..1) of a colour - unknown is a middle grey
     */
    public static function lightness(null|string $hex): float
    {
        if ($hex === null || preg_match('/^#[0-9a-f]{6}$/i', $hex) !== 1) {
            return 0.5;
        }

        return self::oklch($hex)[0];
    }

    /**
     * @return array{float, float, float} lightness, chroma, hue in degrees
     */
    private static function oklch(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return PuzzledCardBackdrop::oklch([
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ]);
    }

    private static function linear(float $channel): float
    {
        return $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }

    private static function encoded(float $linear): float
    {
        $linear = max(0.0, min(1.0, $linear));

        return $linear <= 0.0031308 ? 12.92 * $linear : 1.055 * $linear ** (1 / 2.4) - 0.055;
    }
}
