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
 * - Dark "Navy glow": navy, a coral glow top right, an indigo glow bottom left;
 * - Colour "Coral to rose": a straight coral → rose gradient;
 * - Covers "From my puzzles": the card's own covers shrunk hard, blurred, a little more saturated and stretched over
 *   the card, under a navy veil that darkens downwards (whiteInk() then darkens what is still too light for white).
 *
 * Every background is smooth, so it is computed at a quarter of the card's size - the CSS gradients evaluated pixel
 * by pixel - and scaled up; a touch of noise keeps the JPEG from banding.
 */
final class PuzzledCardBackdrop
{
    /** Colour's stops (the board's `.F` / `.og.F`): position 0..1 => colour - white ink reaches 2.3-3.2:1 on them */
    public const array COLOUR_STOPS = [[0.0, '#ff8a7a'], [0.45, '#fe696a'], [1.0, '#f65a78']];
    public const array COLOUR_OG_STOPS = [[0.0, '#ff8a7a'], [0.5, '#fe696a'], [1.0, '#f65a78']];

    /** The Covers veil: rgb(20, 24, 40) from this alpha at the top to that at the bottom (og: flat) */
    private const array VEIL = [20, 24, 40];
    private const float VEIL_TOP = 0.12;
    private const float VEIL_BOTTOM = 0.55;
    private const float VEIL_OG = 0.35;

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
            return self::covers($variant, $pictures);
        }

        $field = match ($style) {
            PuzzledCardStyle::Dark => self::glows($variant, [0x23, 0x2a, 0x3b], $story
                ? [[1.0, 0.0, 0.9, 0.55, [254, 105, 106], 0.55], [0.0, 1.0, 0.9, 0.6, [78, 84, 200], 0.6]]
                : [[1.0, 0.0, 0.6, 1.0, [254, 105, 106], 0.5], [0.0, 1.0, 0.6, 1.0, [78, 84, 200], 0.55]]),
            PuzzledCardStyle::Colour => self::linear($variant, $story ? 170.0 : 160.0, $story ? self::COLOUR_STOPS : self::COLOUR_OG_STOPS),
            default => self::glows($variant, [255, 255, 255], $story
                ? [[0.5, 0.42, 0.7, 0.38, [254, 105, 106], 0.28], [0.7, 0.32, 0.6, 0.3, [143, 107, 255], 0.25]]
                : [[0.25, 0.5, 0.5, 0.9, [254, 105, 106], 0.25]]),
        };

        return self::upscale($field, $width, $height);
    }

    /**
     * The colour of the Light, Dark or Colour background at a point, as draw() computes it (for the image checks)
     *
     * @return array{int, int, int}
     */
    public static function colourAt(PuzzledCardStyle $style, PuzzledCardVariant $variant, float $x, float $y): array
    {
        $image = self::draw($style === PuzzledCardStyle::Covers ? PuzzledCardStyle::Light : $style, $variant);
        $pixel = $image->getImagePixelColor((int) $x, (int) $y)->getColor();
        $image->clear();

        return [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']];
    }

    /**
     * Covers: darkens the rows of each zone (top, bottom, the brightest luminance allowed there) just enough that
     * the zone's lightest point stays under it - white ink then keeps its contrast whatever the covers are. A soft
     * ramp above and below each zone, no edge.
     *
     * @param list<array{float, float, float}> $zones
     */
    public static function whiteInk(Imagick $canvas, array $zones): void
    {
        $width = $canvas->getImageWidth();
        $height = $canvas->getImageHeight();
        $small = clone $canvas;
        $small->resizeImage(max(1, intdiv($width, 8)), max(1, intdiv($height, 8)), Imagick::FILTER_BOX, 1);
        $smallWidth = $small->getImageWidth();
        $smallHeight = $small->getImageHeight();
        /** @var list<float> $pixels */
        $pixels = $small->exportImagePixels(0, 0, $smallWidth, $smallHeight, 'RGB', Imagick::PIXEL_FLOAT);
        $small->clear();

        $alpha = array_fill(0, $height, 0.0);
        $veil = array_map(static fn (int $channel): float => self::linearChannel($channel / 255), self::VEIL);

        foreach ($zones as [$top, $bottom, $maxLuminance]) {
            // A line's box reaches a little past the zone measured for it (descenders, the title's tall caps)
            $top -= 40;
            $bottom += 40;
            $from = max(0, (int) floor($top / 8) - 1);
            $to = min($smallHeight - 1, (int) ceil($bottom / 8) + 1);
            $needed = 0.0;

            for ($row = $from; $row <= $to; $row++) {
                for ($column = 0; $column < $smallWidth; $column++) {
                    $at = 3 * ($row * $smallWidth + $column);
                    $rgb = [$pixels[$at] ?? 0.0, $pixels[$at + 1] ?? 0.0, $pixels[$at + 2] ?? 0.0];
                    $needed = max($needed, self::veilFor($rgb, $veil, $maxLuminance));
                }
            }

            if ($needed <= 0.0) {
                continue;
            }

            $ramp = 90;

            for ($y = max(0, (int) $top - $ramp); $y < min($height, (int) $bottom + $ramp); $y++) {
                $distance = $y < $top ? $top - $y : ($y > $bottom ? $y - $bottom : 0.0);
                $alpha[$y] = max($alpha[$y], $needed * (1 - $distance / $ramp));
            }
        }

        if (array_filter($alpha, static fn (float $a): bool => $a > 0.0) === []) {
            return;
        }

        self::veil($canvas, $alpha);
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
     * The covers side by side, shrunk to a few pixels each, blurred, saturation × 1.35, stretched over the card, the
     * veil over them
     *
     * @param list<Imagick> $pictures
     */
    private static function covers(PuzzledCardVariant $variant, array $pictures): Imagick
    {
        $width = $variant->width();
        $height = $variant->height();
        $strip = new Imagick();

        foreach (array_slice($pictures, 0, 4) as $picture) {
            $tile = clone $picture;
            $tile->setImageBackgroundColor(new ImagickPixel(PuzzledCardRenderer::NAVY));
            $tile = $tile->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $tile->setImageColorspace(Imagick::COLORSPACE_SRGB);
            // A few colours per cover: stretched over the card they run as soft vertical streaks
            $tile->resizeImage(3, 4, Imagick::FILTER_BOX, 1);
            $strip->addImage($tile);
            $tile->clear();
        }

        $strip->resetIterator();
        $field = $strip->appendImages(false);
        $strip->clear();
        $field->setImagePage(0, 0, 0, 0);
        $field->modulateImage(100, 135, 100);
        $field->resizeImage(intdiv($width, self::SCALE), intdiv($height, self::SCALE), Imagick::FILTER_GAUSSIAN, 1);
        $field->gaussianBlurImage(0, intdiv($width, self::SCALE) / 18);

        $canvas = self::upscale($field, $width, $height);

        $alpha = [];

        for ($y = 0; $y < $height; $y++) {
            $alpha[] = $variant === PuzzledCardVariant::Story
                ? self::VEIL_TOP + (self::VEIL_BOTTOM - self::VEIL_TOP) * $y / ($height - 1)
                : self::VEIL_OG;
        }

        self::veil($canvas, $alpha);

        return $canvas;
    }

    /**
     * The navy veil over the canvas, its alpha per row
     *
     * @param array<int, float> $alpha
     */
    private static function veil(Imagick $canvas, array $alpha): void
    {
        $height = count($alpha);
        $pixels = [];

        foreach ($alpha as $a) {
            array_push($pixels, self::VEIL[0] / 255, self::VEIL[1] / 255, self::VEIL[2] / 255, max(0.0, min(1.0, $a)));
        }

        $veil = new Imagick();
        $veil->newImage(1, $height, new ImagickPixel('transparent'));
        $veil->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $veil->setImageFormat('png');
        $veil->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
        $veil->importImagePixels(0, 0, 1, $height, 'RGBA', Imagick::PIXEL_FLOAT, $pixels);
        $veil->scaleImage($canvas->getImageWidth(), $height);
        $canvas->compositeImage($veil, Imagick::COMPOSITE_OVER, 0, 0);
        $veil->clear();
    }

    /**
     * The smallest veil alpha that brings the colour's luminance under $maxLuminance
     *
     * @param array{float, float, float} $rgb sRGB 0..1
     * @param array<int, float> $veil linear
     */
    private static function veilFor(array $rgb, array $veil, float $maxLuminance): float
    {
        $luminance = static function (float $a) use ($rgb, $veil): float {
            $mixed = [];

            for ($channel = 0; $channel < 3; $channel++) {
                // The veil is composited in sRGB: mix there, then measure
                $srgb = $rgb[$channel] * (1 - $a) + self::srgbChannel($veil[$channel] ?? 0.0) * $a;
                $mixed[] = self::linearChannel($srgb);
            }

            return 0.2126 * $mixed[0] + 0.7152 * $mixed[1] + 0.0722 * $mixed[2];
        };

        if ($luminance(0.0) <= $maxLuminance) {
            return 0.0;
        }

        $low = 0.0;
        $high = 1.0;

        for ($step = 0; $step < 14; $step++) {
            $middle = ($low + $high) / 2;

            if ($luminance($middle) > $maxLuminance) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        // A margin for the JPEG and the scaling
        return min(1.0, $high + 0.04);
    }

    private static function linearChannel(float $value): float
    {
        return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    private static function srgbChannel(float $linear): float
    {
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
