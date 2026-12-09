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
    /**
     * Colour's stops (the board's `.F`, deepened so white ink reaches 3:1 everywhere: 3.2, 3.6 and 4.4:1 on them):
     * position 0..1 => colour
     */
    public const array COLOUR_STOPS = [[0.0, '#f45f63'], [0.45, '#e9505f'], [1.0, '#d6406a']];
    public const array COLOUR_OG_STOPS = [[0.0, '#f45f63'], [0.5, '#e9505f'], [1.0, '#d6406a']];

    /** The Covers veil: rgb(20, 24, 40) from this alpha at the top to that at the bottom (og: flat) */
    private const array VEIL = [20, 24, 40];
    private const float VEIL_TOP = 0.10;
    private const float VEIL_BOTTOM = 0.45;
    private const float VEIL_OG = 0.30;
    /** The most colourful covers make the background: at most this many */
    private const int COVERS_SHOWN = 4;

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
     * Covers: deeper colour right under each zone (left, top, right, bottom, the brightest luminance allowed there) -
     * the covers' colours multiplied darker, hue and saturation kept (a grey veil would turn them to mud), point by
     * point only as much as that point needs for white ink, spread a little (dilated) so a letter never sits next to a
     * lighter spot, with soft edges; nothing where the covers are dark enough already
     *
     * @param list<array{float, float, float, float, float}> $zones
     */
    public static function whiteInk(Imagick $canvas, array $zones): void
    {
        $width = $canvas->getImageWidth();
        $height = $canvas->getImageHeight();
        $scale = self::SCALE;
        $smallWidth = intdiv($width, $scale);
        $smallHeight = intdiv($height, $scale);
        $small = clone $canvas;
        $small->resizeImage($smallWidth, $smallHeight, Imagick::FILTER_BOX, 1);
        /** @var list<float> $pixels */
        $pixels = $small->exportImagePixels(0, 0, $smallWidth, $smallHeight, 'RGB', Imagick::PIXEL_FLOAT);
        $small->clear();

        // The zone grows by $spread small pixels, each point's need reaches $reach further, then fades over $soften
        // (the text itself stays > 2.5 σ inside: it keeps > 99 % of the darkening)
        $spread = 10;
        $reach = 16;
        $soften = 10;
        $mask = array_fill(0, $smallWidth * $smallHeight, 0.0);
        $any = false;

        foreach ($zones as [$x0, $y0, $x1, $y1, $maxLuminance]) {
            $left = max(0, (int) floor($x0 / $scale) - $spread);
            $right = min($smallWidth - 1, (int) ceil($x1 / $scale) + $spread);
            $top = max(0, (int) floor($y0 / $scale) - $spread);
            $bottom = min($smallHeight - 1, (int) ceil($y1 / $scale) + $spread);

            for ($row = $top; $row <= $bottom; $row++) {
                for ($column = $left; $column <= $right; $column++) {
                    $at = $row * $smallWidth + $column;
                    $needed = self::deepenFor([$pixels[3 * $at] ?? 0.0, $pixels[3 * $at + 1] ?? 0.0, $pixels[3 * $at + 2] ?? 0.0], $maxLuminance);

                    if ($needed > $mask[$at]) {
                        $mask[$at] = $needed;
                        $any = true;
                    }
                }
            }
        }

        if ($any === false) {
            return;
        }

        // The need as a grey image: dilated (a letter's neighbourhood takes its lightest point's need), then softened
        $need = new Imagick();
        $need->newImage($smallWidth, $smallHeight, new ImagickPixel('black'));
        $need->setImageColorspace(Imagick::COLORSPACE_GRAY);
        $need->importImagePixels(0, 0, $smallWidth, $smallHeight, 'I', Imagick::PIXEL_FLOAT, $mask);
        $need->morphology(Imagick::MORPHOLOGY_DILATE, 1, \ImagickKernel::fromBuiltIn(Imagick::KERNEL_DISK, (string) $reach));
        $need->blurImage(0, $soften);
        $need->resizeImage($width, $height, Imagick::FILTER_TRIANGLE, 1);
        // need → the factor the colours are multiplied by (1 - need)
        $need->negateImage(false);
        $need->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        $canvas->compositeImage($need, Imagick::COMPOSITE_MULTIPLY, 0, 0);
        $need->clear();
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
     * The most colourful covers (chroma, at most COVERS_SHOWN) as big soft colour areas, as on the board: each cover a
     * band of the card from top to bottom, its colours in a few patches (each the chroma-weighted mean of its part of
     * the cover - the colourful pixels count, the grey and white ones hardly do), blurred, then saturation × 1.5,
     * under a light veil
     *
     * @param list<Imagick> $pictures
     */
    private static function covers(PuzzledCardVariant $variant, array $pictures): Imagick
    {
        $width = $variant->width();
        $height = $variant->height();
        $chosen = self::mostColourful($pictures, self::COVERS_SHOWN);
        // Patches per cover: across × down
        [$across, $down] = $variant === PuzzledCardVariant::Story ? [2, 4] : [2, 2];
        $fieldWidth = count($chosen) * $across;
        $pixels = array_fill(0, $fieldWidth * $down * 3, 0.0);

        foreach ($chosen as $index => $picture) {
            foreach (self::patches($picture, $across, $down) as $patch => $rgb) {
                $at = 3 * (intdiv($patch, $across) * $fieldWidth + $index * $across + $patch % $across);
                [$pixels[$at], $pixels[$at + 1], $pixels[$at + 2]] = $rgb;
            }
        }

        $field = new Imagick();
        $field->newImage($fieldWidth, $down, new ImagickPixel(PuzzledCardRenderer::NAVY));
        $field->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $field->importImagePixels(0, 0, $fieldWidth, $down, 'RGB', Imagick::PIXEL_FLOAT, $pixels);
        $smallWidth = intdiv($width, self::SCALE);
        $smallHeight = intdiv($height, self::SCALE);
        $field->resizeImage($smallWidth, $smallHeight, Imagick::FILTER_TRIANGLE, 1);
        $field->blurImage(0, $smallWidth / 2 / $fieldWidth);
        $field->modulateImage(100, 150, 100);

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
     * The cover cut into across × down parts, each part's colour: the mean of its pixels weighted by their chroma (a
     * small epsilon keeps an all-grey part grey) - row by row, sRGB 0..1
     *
     * @return list<array{float, float, float}>
     */
    private static function patches(Imagick $picture, int $across, int $down): array
    {
        $side = 8;
        $thumbnail = clone $picture;
        $thumbnail->setImageBackgroundColor(new ImagickPixel(PuzzledCardRenderer::NAVY));
        $thumbnail = $thumbnail->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $thumbnail->resizeImage($across * $side, $down * $side, Imagick::FILTER_BOX, 1);
        $thumbnail->setImageColorspace(Imagick::COLORSPACE_SRGB);
        /** @var list<float> $pixels */
        $pixels = $thumbnail->exportImagePixels(0, 0, $across * $side, $down * $side, 'RGB', Imagick::PIXEL_FLOAT);
        $thumbnail->clear();
        $patches = [];

        for ($patch = 0; $patch < $across * $down; $patch++) {
            $sum = [0.0, 0.0, 0.0];
            $weights = 0.0;

            for ($y = 0; $y < $side; $y++) {
                for ($x = 0; $x < $side; $x++) {
                    $at = 3 * ((intdiv($patch, $across) * $side + $y) * $across * $side + ($patch % $across) * $side + $x);
                    $rgb = [$pixels[$at] ?? 0.0, $pixels[$at + 1] ?? 0.0, $pixels[$at + 2] ?? 0.0];
                    $weight = (max($rgb) - min($rgb)) ** 2 + 0.002;
                    $sum = [$sum[0] + $rgb[0] * $weight, $sum[1] + $rgb[1] * $weight, $sum[2] + $rgb[2] * $weight];
                    $weights += $weight;
                }
            }

            $patches[] = [$sum[0] / $weights, $sum[1] / $weights, $sum[2] / $weights];
        }

        return $patches;
    }

    /**
     * The pictures with the most colour (mean chroma of a small thumbnail), most colourful first
     *
     * @param list<Imagick> $pictures
     * @return list<Imagick>
     */
    private static function mostColourful(array $pictures, int $count): array
    {
        $scored = [];

        foreach ($pictures as $index => $picture) {
            $thumbnail = clone $picture;
            $thumbnail->resizeImage(12, 12, Imagick::FILTER_BOX, 1);
            $thumbnail->setImageColorspace(Imagick::COLORSPACE_SRGB);
            /** @var list<float> $pixels */
            $pixels = $thumbnail->exportImagePixels(0, 0, 12, 12, 'RGB', Imagick::PIXEL_FLOAT);
            $thumbnail->clear();
            $chroma = 0.0;

            for ($at = 0; $at + 2 < count($pixels); $at += 3) {
                $chroma += max($pixels[$at], $pixels[$at + 1], $pixels[$at + 2]) - min($pixels[$at], $pixels[$at + 1], $pixels[$at + 2]);
            }

            $scored[] = [$chroma, $index, $picture];
        }

        usort($scored, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_map(static fn (array $entry): Imagick => $entry[2], array_slice($scored, 0, $count));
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
     * How much darker (1 - the factor the sRGB channels are multiplied by) brings the colour's luminance under
     * $maxLuminance
     *
     * @param array{float, float, float} $rgb sRGB 0..1
     */
    private static function deepenFor(array $rgb, float $maxLuminance): float
    {
        $luminance = static fn (float $k): float => 0.2126 * self::linearChannel($rgb[0] * $k)
            + 0.7152 * self::linearChannel($rgb[1] * $k)
            + 0.0722 * self::linearChannel($rgb[2] * $k);

        if ($luminance(1.0) <= $maxLuminance) {
            return 0.0;
        }

        $low = 0.0;
        $high = 1.0;

        for ($step = 0; $step < 14; $step++) {
            $middle = ($low + $high) / 2;

            if ($luminance($middle) > $maxLuminance) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        // A margin for the JPEG and the scaling
        return min(1.0, 1 - $low + 0.04);
    }

    private static function linearChannel(float $value): float
    {
        return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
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
