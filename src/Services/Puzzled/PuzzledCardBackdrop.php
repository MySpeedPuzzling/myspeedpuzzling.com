<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Imagick;
use ImagickPixel;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;

/**
 * The backgrounds of the four card styles (PuzzledCardStyle), as the approved board draws them in CSS
 * (`puzzled-lab/redesign/round3.html`: `.H`, `.E`, `.F`, `.K`):
 *
 * - Light "Aurora on white": white, one soft coral and one lavender glow behind the covers;
 * - Dark "Navy glow": navy, a coral glow top right, an indigo glow bottom left - true radial glows (Gaussian), mixed
 *   in linear light so the coral stays coral;
 * - Colour "Coral to rose": a straight coral → rose gradient;
 * - Covers "From my puzzles": a soft mesh gradient of the covers' own vivid colours (palette()), each held dark
 *   enough for white ink at 4.8:1 and as vivid as sRGB holds, as large overlapping glows on a deep ground of the
 *   family's coolest hue.
 *
 * Every background is smooth, so it is computed at a quarter of the card's size - the CSS gradients evaluated pixel
 * by pixel - and scaled up; a touch of noise keeps the JPEG from banding.
 */
final class PuzzledCardBackdrop
{
    /**
     * Colour's stops (the board's `.F`, deepened): position 0..1 => colour. White on them: 3.2, 3.6, 5.0 and 6.2:1 -
     * the light top holds only large bold text (name, title: 3:1); from 40 % down (Story: from y ≈ 750, above every
     * kicker; og: the right half's lower part, its kicker and site) every point is ≥ 4.5:1 for the small texts
     */
    public const array COLOUR_STOPS = [[0.0, '#f45f63'], [0.22, '#e9505f'], [0.4, '#c8385f'], [1.0, '#b02f5c']];
    public const array COLOUR_OG_STOPS = [[0.0, '#f45f63'], [0.3, '#e9505f'], [0.48, '#c8385f'], [1.0, '#b02f5c']];

    /**
     * From my puzzles: the brightest a mesh colour may be (relative luminance) - white reaches 4.8:1 on it (bright,
     * vivid colours, never a dusky band), and the panel's deep veil keeps its figures well above 4.5:1
     */
    public const float MESH_MAX_LUMINANCE = 0.168;
    /** The hue the mesh's ground leans to (OKLCH blue): the family's coolest hue lies nearest to it */
    private const float COOL = 255.0;
    /** The hue histogram's bins (15° each) */
    private const int BINS = 24;
    /** The share of the covers' colour a cool hue needs to become the mesh's ground (coolAccent()) */
    private const float COOL_SHARE = 0.08;
    /** The chroma asked of every mesh colour: more than sRGB holds anywhere, so each gets the most its hue has */
    private const float VIVID = 0.32;
    /** At most this many colours of the covers make the mesh */
    private const int MESH_COLOURS = 6;
    // The mesh's hues stay within this many degrees (OKLCH) of the strongest one
    private const float FAMILY = 60.0;
    // OKLCH hue where yellow ends and yellow-green begins (held dark: olive)
    private const float YELLOW_GREEN = 108.0;

    private const int SCALE = 4;

    /**
     * @param list<Imagick> $pictures the card's decoded covers (Covers style); the caller draws Light without any
     */
    public static function draw(PuzzledCardStyle $style, PuzzledCardVariant $variant, array $pictures = []): Imagick
    {
        $width = $variant->width();
        $height = $variant->height();
        $story = $variant === PuzzledCardVariant::Story;

        if ($style === PuzzledCardStyle::Covers && $pictures !== []) {
            return self::upscale(self::mesh($variant, $pictures), $width, $height);
        }

        $field = match ($style) {
            // Centre x, y (0..1 of the card), σ (0..1 of the card's width), colour, alpha at the centre: the coral's
            // bright core sits in the Story's top safe zone, behind no text
            PuzzledCardStyle::Dark => self::radial($variant, [0x23, 0x2a, 0x3b], $story
                ? [[1.05, -0.04, 0.3, [254, 105, 106], 0.92], [-0.05, 1.02, 0.5, [78, 84, 200], 0.7]]
                : [[1.03, -0.1, 0.18, [254, 105, 106], 0.9], [0.0, 1.05, 0.3, [78, 84, 200], 0.7]]),
            PuzzledCardStyle::Colour => self::linear($variant, $story ? 170.0 : 160.0, $story ? self::COLOUR_STOPS : self::COLOUR_OG_STOPS),
            default => self::glows($variant, [255, 255, 255], $story
                ? [[0.5, 0.42, 0.7, 0.38, [254, 105, 106], 0.28], [0.7, 0.32, 0.6, 0.3, [143, 107, 255], 0.17]]
                : [[0.25, 0.5, 0.5, 0.9, [254, 105, 106], 0.25]]),
        };

        return self::upscale($field, $width, $height);
    }

    /**
     * @param list<array{float, float, float, float, array{int, int, int}, float}> $glows centre x, y, radius x, y (0..1
     *        of the card), colour, alpha - CSS `radial-gradient(rx ry at cx cy, colour, transparent 70%)`, the first on top
     * @param array{int, int, int} $base
     */
    private static function glows(PuzzledCardVariant $variant, array $base, array $glows): Imagick
    {
        $width = intdiv($variant->width(), self::SCALE);
        $height = intdiv($variant->height(), self::SCALE);
        $pixels = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colour = [$base[0] / 255, $base[1] / 255, $base[2] / 255];

                foreach (array_reverse($glows) as [$cx, $cy, $rx, $ry, $glow, $alpha]) {
                    $dx = (($x + 0.5) / $width - $cx) / $rx;
                    $dy = (($y + 0.5) / $height - $cy) / $ry;
                    $t = sqrt($dx * $dx + $dy * $dy) / 0.7;

                    if ($t >= 1.0) {
                        continue;
                    }

                    $a = $alpha * (1 - $t);

                    for ($channel = 0; $channel < 3; $channel++) {
                        $colour[$channel] = $colour[$channel] * (1 - $a) + $glow[$channel] / 255 * $a;
                    }
                }

                array_push($pixels, ...$colour);
            }
        }

        return self::field($width, $height, $pixels);
    }

    /**
     * CSS `linear-gradient(<angle>deg, stops…)`
     *
     * @param list<array{float, string}> $stops
     */
    private static function linear(PuzzledCardVariant $variant, float $angle, array $stops): Imagick
    {
        $width = intdiv($variant->width(), self::SCALE);
        $height = intdiv($variant->height(), self::SCALE);
        $radians = deg2rad($angle);
        $sin = sin($radians);
        $cos = cos($radians);
        $length = abs($width * $sin) + abs($height * $cos);
        $colours = array_map(static fn (array $stop): array => [$stop[0], PuzzledCardRenderer::rgb($stop[1])], $stops);
        $pixels = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $p = max(0.0, min(1.0, (($x + 0.5 - $width / 2) * $sin - ($y + 0.5 - $height / 2) * $cos) / $length + 0.5));
                [$fromAt, $from] = $colours[0];
                [$toAt, $to] = $colours[count($colours) - 1];

                for ($i = 1; $i < count($colours); $i++) {
                    if ($p <= $colours[$i][0]) {
                        [$fromAt, $from] = $colours[$i - 1];
                        [$toAt, $to] = $colours[$i];

                        break;
                    }
                }

                $t = $toAt > $fromAt ? ($p - $fromAt) / ($toAt - $fromAt) : 0.0;

                for ($channel = 0; $channel < 3; $channel++) {
                    $pixels[] = ($from[$channel] + ($to[$channel] - $from[$channel]) * $t) / 255;
                }
            }
        }

        return self::field($width, $height, $pixels);
    }

    /**
     * Glows on a base, each a true radial falloff (Gaussian: no edge, no ramp), mixed in linear light
     *
     * @param array{int, int, int} $base
     * @param list<array{float, float, float, array{int, int, int}, float}> $glows centre x, y (0..1 of the card), σ (0..1
     *        of the card's width), colour, alpha at the centre - the first on top
     */
    private static function radial(PuzzledCardVariant $variant, array $base, array $glows): Imagick
    {
        $width = intdiv($variant->width(), self::SCALE);
        $height = intdiv($variant->height(), self::SCALE);
        $linear = static fn (array $rgb): array => array_map(static fn (int $channel): float => self::linearChannel($channel / 255), $rgb);
        $ground = $linear($base);
        $layers = array_map(static fn (array $glow): array => [$glow[0] * $width, $glow[1] * $height, $glow[2] * $width, $linear($glow[3]), $glow[4]], array_reverse($glows));
        $pixels = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colour = $ground;

                foreach ($layers as [$cx, $cy, $sigma, $glow, $alpha]) {
                    $a = $alpha * exp(-(($x + 0.5 - $cx) ** 2 + ($y + 0.5 - $cy) ** 2) / (2 * $sigma * $sigma));

                    for ($channel = 0; $channel < 3; $channel++) {
                        $colour[$channel] = $colour[$channel] * (1 - $a) + $glow[$channel] * $a;
                    }
                }

                array_push($pixels, self::srgbChannel($colour[0]), self::srgbChannel($colour[1]), self::srgbChannel($colour[2]));
            }
        }

        return self::field($width, $height, $pixels);
    }

    /**
     * From my puzzles: the palette's colours as large overlapping glows (Gaussian) on a deep ground of the family's
     * coolest hue (a red family's turned towards violet: never a brick or wine corner),
     * mixed in OKLCH - lightness and chroma averaged, the hue the glows' weighted circular mean - so where two glows
     * meet the colour turns from one hue to the other at full chroma, never through grey or brown (an sRGB or OKLab mix
     * of two hues dulls in between); no point lighter than white ink allows (MESH_MAX_LUMINANCE)
     *
     * @param list<Imagick> $pictures
     */
    private static function mesh(PuzzledCardVariant $variant, array $pictures): Imagick
    {
        // Half the other fields' resolution: the glows are wide, and each pixel's OKLCH fit is costly
        $width = intdiv($variant->width(), self::SCALE * 2);
        $height = intdiv($variant->height(), self::SCALE * 2);
        $story = $variant === PuzzledCardVariant::Story;
        $palette = array_map(static function (array $srgb): array {
            [$l, $a, $b] = self::oklab($srgb);

            return [$l, sqrt($a * $a + $b * $b), atan2($b, $a)];
        }, self::palette($pictures));
        $darkest = $palette[0];
        $coolest = $palette[0];

        foreach ($palette as $colour) {
            if ($colour[0] < $darkest[0]) {
                $darkest = $colour;
            }

            if (self::apart(rad2deg($colour[2]), self::COOL) < self::apart(rad2deg($coolest[2]), self::COOL)) {
                $coolest = $colour;
            }
        }

        // The ground, counting a little everywhere so the far corners settle into it: deep, never a red (held that
        // dark, a red is brick or wine) - the covers' own cool accent when they have one (a sky, a sea), else the
        // family's coolest hue, a red family's turned towards violet
        $hue = fmod(rad2deg($coolest[2]) + 360, 360);
        $accent = self::coolAccent($pictures);
        // A cool accent is held deeper and calmer (a blue at the family's lightness and chroma is neon)
        $ground = $accent !== null
            ? [$darkest[0] * 0.68, 0.13, deg2rad($accent)]
            : [$darkest[0] * 0.82, max($coolest[1], 0.12), deg2rad($hue >= 345 || $hue < 50 ? fmod($hue + 360 - self::apart($hue, 300) * 0.6, 360) : $hue)];
        // Where each colour glows (0..1 of the card), the most frequent first and largest
        $places = $story
            ? [[0.12, 0.1], [0.92, 0.42], [0.1, 0.72], [0.85, 0.98], [0.75, 0.08], [0.3, 0.4]]
            : [[0.08, 0.15], [0.95, 0.3], [0.45, 0.95], [0.6, 0.05], [0.85, 0.95], [0.25, 0.6]];
        $sigma = ($story ? 0.34 : 0.24) * $width;
        $blobs = [];

        foreach ($palette as $index => $colour) {
            [$px, $py] = $places[$index % count($places)];
            $blobs[] = [$px * $width, $py * $height, $sigma * ($index === 0 ? 1.15 : 1.0), $colour];
        }

        $pixels = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $weights = 0.18;
                $lightness = $ground[0] * 0.18;
                $chroma = $ground[1] * 0.18;
                $hueA = cos($ground[2]) * $ground[1] * 0.18;
                $hueB = sin($ground[2]) * $ground[1] * 0.18;

                foreach ($blobs as [$cx, $cy, $s, $glow]) {
                    $w = exp(-(($x + 0.5 - $cx) ** 2 + ($y + 0.5 - $cy) ** 2) / (2 * $s * $s));
                    $weights += $w;
                    $lightness += $glow[0] * $w;
                    $chroma += $glow[1] * $w;
                    $hueA += cos($glow[2]) * $glow[1] * $w;
                    $hueB += sin($glow[2]) * $glow[1] * $w;
                }

                array_push($pixels, ...self::fromOklch($lightness / $weights, $chroma / $weights, atan2($hueB, $hueA)));
            }
        }

        return self::field($width, $height, $pixels);
    }

    /**
     * An OKLCH colour as sRGB 0..1: the chroma scaled down as far as sRGB needs, the lightness lowered as far as white
     * ink needs (MESH_MAX_LUMINANCE) - both found by bisection, so neighbouring pixels get neighbouring answers (a
     * stepwise search draws contour lines)
     *
     * @return array{float, float, float}
     */
    private static function fromOklch(float $lightness, float $chroma, float $hue): array
    {
        [$cos, $sin] = [cos($hue), sin($hue)];
        $inGamut = static function (float $l, float $c) use ($cos, $sin): bool {
            $linear = self::linearFromOklab([$l, $c * $cos, $c * $sin]);

            return min($linear) >= -0.0005 && max($linear) <= 1.0005;
        };
        $fitChroma = static function (float $l) use ($chroma, $inGamut): float {
            if ($inGamut($l, $chroma)) {
                return $chroma;
            }

            [$low, $high] = [0.0, $chroma];

            for ($step = 0; $step < 14; $step++) {
                $mid = ($low + $high) / 2;
                [$low, $high] = $inGamut($l, $mid) ? [$mid, $high] : [$low, $mid];
            }

            return $low;
        };
        $luminance = static function (float $l) use ($fitChroma, $cos, $sin): float {
            $c = $fitChroma($l);

            return self::relativeLuminance(self::linearFromOklab([$l, $c * $cos, $c * $sin]));
        };

        if ($luminance($lightness) > self::MESH_MAX_LUMINANCE) {
            [$low, $high] = [0.2, $lightness];

            for ($step = 0; $step < 14; $step++) {
                $mid = ($low + $high) / 2;
                [$low, $high] = $luminance($mid) > self::MESH_MAX_LUMINANCE ? [$low, $mid] : [$mid, $high];
            }

            $lightness = $low;
        }

        $c = $fitChroma($lightness);
        $linear = self::linearFromOklab([$lightness, $c * $cos, $c * $sin]);

        return [self::srgbChannel($linear[0]), self::srgbChannel($linear[1]), self::srgbChannel($linear[2])];
    }

    /**
     * The covers' hues: per 15° bin the chroma² weight and its weighted lightness, a and b sums; and the faint cast of
     * the greys (a, b, count). Near-whites and near-blacks left out.
     *
     * @param list<Imagick> $pictures
     * @return array{list<array{float, float, float, float}>, array{float, float, float}}
     */
    private static function histogram(array $pictures): array
    {
        $bins = self::BINS;
        $sums = array_fill(0, $bins, [0.0, 0.0, 0.0, 0.0]);
        $faint = [0.0, 0.0, 0.0];

        foreach ($pictures as $picture) {
            $thumbnail = clone $picture;
            $thumbnail->setImageBackgroundColor(new ImagickPixel(PuzzledCardRenderer::NAVY));
            $thumbnail = $thumbnail->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $thumbnail->resizeImage(32, 32, Imagick::FILTER_BOX, 1);
            $thumbnail->setImageColorspace(Imagick::COLORSPACE_SRGB);
            /** @var list<float> $pixels */
            $pixels = $thumbnail->exportImagePixels(0, 0, 32, 32, 'RGB', Imagick::PIXEL_FLOAT);
            $thumbnail->clear();

            for ($at = 0; $at + 2 < count($pixels); $at += 3) {
                [$l, $a, $b] = self::oklab([$pixels[$at], $pixels[$at + 1], $pixels[$at + 2]]);
                $chroma = sqrt($a * $a + $b * $b);

                if ($l > 0.93 || $l < 0.18) {
                    continue;
                }

                if ($chroma < 0.04) {
                    $faint = [$faint[0] + $a, $faint[1] + $b, $faint[2] + 1];

                    continue;
                }

                $hue = fmod(rad2deg(atan2($b, $a)) + 360, 360);
                $bin = ((int) floor($hue / (360 / $bins))) % $bins;
                $weight = $chroma * $chroma;
                $sums[$bin] = [$sums[$bin][0] + $weight, $sums[$bin][1] + $l * $weight, $sums[$bin][2] + $a * $weight, $sums[$bin][3] + $b * $weight];
            }
        }

        return [$sums, $faint];
    }

    /**
     * A cool hue the covers really have (blue-green to violet, 170-300°), when it is at least COOL_SHARE of their
     * colour - the mesh's ground takes it (a warm family over a deep blue: sets with a sky or a sea differ from those
     * without); null when there is none
     *
     * @param list<Imagick> $pictures
     */
    public static function coolAccent(array $pictures): null|float
    {
        [$sums] = self::histogram($pictures);
        $total = array_sum(array_column($sums, 0));
        [$weight, $a, $b] = [0.0, 0.0, 0.0];

        foreach ($sums as $bin => $sum) {
            $hue = ($bin + 0.5) * 360 / self::BINS;

            if ($hue >= 170 && $hue < 300) {
                [$weight, $a, $b] = [$weight + $sum[0], $a + $sum[2], $b + $sum[3]];
            }
        }

        return $total > 0.0 && $weight >= self::COOL_SHARE * $total ? fmod(rad2deg(atan2($b, $a)) + 360, 360) : null;
    }

    /**
     * The covers' vivid colours, 2 to MESH_COLOURS, the most present first - sRGB 0..1, each as dark as white ink needs
     * (MESH_MAX_LUMINANCE) at the most chroma sRGB holds there (VIVID). From a hue histogram in OKLab over all the covers, weighted by chroma
     * (greys, near-whites and near-blacks left out). ONE hue family: the strongest hue and the others within FAMILY° of
     * it - complementary hues mixed make mud. Never the olive / khaki / brown band: yellows and oranges count less and
     * turn orange, yellow-greens turn green. A single hue gets an analogous neighbour (away from that band); dull
     * covers still give colours: the faint cast of their greys, or the brand's indigo when there is no hue at all.
     *
     * @param list<Imagick> $pictures
     * @return list<array{float, float, float}>
     */
    public static function palette(array $pictures): array
    {
        $bins = self::BINS;
        [$sums, $faint] = self::histogram($pictures);

        // The weight of a hue: its bin and both neighbours; yellows and oranges (OKLCH ~50-115°) count less
        $total = array_sum(array_column($sums, 0));
        $candidates = [];

        for ($bin = 0; $bin < $bins; $bin++) {
            $group = [$sums[($bin + $bins - 1) % $bins], $sums[$bin], $sums[($bin + 1) % $bins]];
            $weight = array_sum(array_column($group, 0));

            if ($weight <= 0.0 || $sums[$bin][0] <= 0.0) {
                continue;
            }

            $a = array_sum(array_column($group, 2)) / $weight;
            $b = array_sum(array_column($group, 3)) / $weight;
            $hue = fmod(rad2deg(atan2($b, $a)) + 360, 360);
            // Never a hue of the olive / khaki / brown band (held dark, 50-135° is mud): yellows and ambers turn
            // orange, yellow-greens green
            $earthy = $hue >= 50 && $hue < self::YELLOW_GREEN;
            $hue = $hue >= self::YELLOW_GREEN && $hue < 150 ? 140 + ($hue - self::YELLOW_GREEN) * 0.4 : $hue;
            $candidates[] = [$weight * ($earthy ? 0.6 : 1.0), $earthy ? self::warmer($hue) : $hue, sqrt($a * $a + $b * $b), $earthy];
        }

        usort($candidates, static fn (array $x, array $y): int => [$y[0], $x[1]] <=> [$x[0], $y[1]]);
        $chosen = [];

        // ONE hue family: the strongest hue and those within FAMILY° of it (red with green, orange with blue mix to
        // mud wherever they meet)
        $family = null;

        foreach ($candidates as [$weight, $hue, $chroma]) {
            if (count($chosen) >= self::MESH_COLOURS || ($weight < 0.04 * $total && $chosen !== [])) {
                break;
            }

            $family ??= $hue;

            if (self::apart($hue, $family) > self::FAMILY) {
                continue;
            }

            foreach ($chosen as [$taken]) {
                if (self::apart($hue, $taken) < 20) {
                    continue 2;
                }
            }

            $chosen[] = [$hue, $chroma];
        }

        if ($chosen === []) {
            // No hue at all: the faint cast of the greys, else the brand's indigo
            $hue = $faint[2] > 0 && sqrt(($faint[0] / $faint[2]) ** 2 + ($faint[1] / $faint[2]) ** 2) > 0.008
                ? fmod(rad2deg(atan2($faint[1], $faint[0])) + 360, 360)
                : 275.0;
            $chosen[] = [$hue, 0.09];
        }

        // A single hue: an analogous neighbour too, on the side away from the mud band (a coral leans towards crimson,
        // an emerald towards teal)
        if (count($chosen) === 1) {
            [$hue, $chroma] = $chosen[0];
            $up = fmod($hue + 35, 360);
            $down = fmod($hue + 325, 360);
            $chosen[] = [self::muddy($up) ? $down : $up, $chroma * 0.85];
        }

        // Chroma as high as sRGB holds at that lightness (darkEnough()): the covers' hues, vivid - a grey-brown or a
        // dusky band never
        return array_map(static fn (array $colour): array => self::darkEnough($colour[0], self::VIVID), $chosen);
    }

    /**
     * OKLCH of an sRGB colour: lightness, chroma, hue in degrees (0..360)
     *
     * @param array{float, float, float} $srgb 0..1
     * @return array{float, float, float}
     */
    public static function oklch(array $srgb): array
    {
        [$l, $a, $b] = self::oklab($srgb);

        return [$l, sqrt($a * $a + $b * $b), fmod(rad2deg(atan2($b, $a)) + 360, 360)];
    }

    /**
     * Degrees between two hues (0..180)
     */
    public static function apart(float $hue, float $other): float
    {
        return abs(fmod($hue - $other + 540, 360) - 180);
    }

    /**
     * A hue that held dark is olive, khaki or brown
     */
    private static function muddy(float $hue): bool
    {
        return $hue >= 50 && $hue < 135;
    }

    /**
     * A yellow or orange hue (50-108°) turned into the vivid oranges and orange-reds (32-46°), which stay bright held
     * at that lightness (a dark yellow is olive, a dark amber brown)
     */
    private static function warmer(float $hue): float
    {
        return 46 - ($hue - 50) * 0.24;
    }

    /**
     * The OKLCH colour of that hue, as light as it can be with white ink at MESH_MAX_LUMINANCE (but no lighter than
     * L 0.6), chroma as asked or as much as sRGB holds there - sRGB 0..1
     *
     * @return array{float, float, float}
     */
    private static function darkEnough(float $hue, float $chroma): array
    {
        $radians = deg2rad($hue);

        for ($l = 0.6; $l > 0.2; $l -= 0.005) {
            for ($c = $chroma; $c >= 0.02; $c -= 0.005) {
                $linear = self::linearFromOklab([$l, $c * cos($radians), $c * sin($radians)]);

                if (min($linear) < 0.0 || max($linear) > 1.0) {
                    continue;
                }

                if (self::relativeLuminance($linear) <= self::MESH_MAX_LUMINANCE) {
                    return [self::srgbChannel($linear[0]), self::srgbChannel($linear[1]), self::srgbChannel($linear[2])];
                }

                break;
            }
        }

        return [0.2, 0.2, 0.3];
    }

    /**
     * @param array{float, float, float} $srgb 0..1
     * @return array{float, float, float} OKLab L, a, b
     */
    private static function oklab(array $srgb): array
    {
        [$r, $g, $b] = array_map(self::linearChannel(...), $srgb);
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    /**
     * @param array{float, float, float} $lab OKLab
     * @return array{float, float, float} linear sRGB (may be out of 0..1)
     */
    private static function linearFromOklab(array $lab): array
    {
        [$l, $a, $b] = $lab;
        $lms = [
            ($l + 0.3963377774 * $a + 0.2158037573 * $b) ** 3,
            ($l - 0.1055613458 * $a - 0.0638541728 * $b) ** 3,
            ($l - 0.0894841775 * $a - 1.2914855480 * $b) ** 3,
        ];

        return [
            4.0767416621 * $lms[0] - 3.3077115913 * $lms[1] + 0.2309699292 * $lms[2],
            -1.2684380046 * $lms[0] + 2.6097574011 * $lms[1] - 0.3413193965 * $lms[2],
            -0.0041960863 * $lms[0] - 0.7034186147 * $lms[1] + 1.7076147010 * $lms[2],
        ];
    }

    /**
     * @param array{float, float, float}|list<float> $linear
     */
    private static function relativeLuminance(array $linear): float
    {
        return 0.2126 * ($linear[0] ?? 0.0) + 0.7152 * ($linear[1] ?? 0.0) + 0.0722 * ($linear[2] ?? 0.0);
    }

    private static function linearChannel(float $value): float
    {
        return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    private static function srgbChannel(float $linear): float
    {
        $linear = max(0.0, min(1.0, $linear));

        return $linear <= 0.0031308 ? $linear * 12.92 : 1.055 * $linear ** (1 / 2.4) - 0.055;
    }

    /**
     * @param list<float> $pixels RGB 0..1, row by row
     */
    private static function field(int $width, int $height, array $pixels): Imagick
    {
        $field = new Imagick();
        $field->newImage($width, $height, new ImagickPixel('black'));
        $field->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $field->importImagePixels(0, 0, $width, $height, 'RGB', Imagick::PIXEL_FLOAT, $pixels);

        return $field;
    }

    private static function upscale(Imagick $field, int $width, int $height): Imagick
    {
        $field->resizeImage($width, $height, Imagick::FILTER_CATROM, 1);
        $field->setImageFormat('png');
        $field->setImagePage(0, 0, 0, 0);
        // Breaks the 8-bit steps of a wide soft gradient
        $field->addNoiseImage(Imagick::NOISE_UNIFORM, Imagick::CHANNEL_DEFAULT);

        return $field;
    }
}
