<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Imagick;
use ImagickPixel;
use Intervention\Image\Drivers\Imagick\FontProcessor;
use Intervention\Image\Geometry\Point;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Typography\FontFactory;
use Intervention\Image\Typography\Line;

/**
 * White text with a black outline on the result share card. The lines, their breaks and their places come from
 * Intervention's own layout; only the outline is drawn differently. Intervention plots nine shifted copies of every
 * line under the text, a third of the time of drawing a card - here it is one native stroke, which looks the same.
 */
final class ResultImageText
{
    private const string TEXT_COLOR = '#ffffff';
    private const string OUTLINE_COLOR = '#000000';

    /**
     * ImageMagick centres a stroke on the edge of the letter: 2 px wide = 1 px outside of it
     */
    private const float OUTLINE_WIDTH = 2.0;

    /**
     * @param callable(FontFactory): mixed $font
     */
    public static function draw(ImageInterface $image, string $text, int $x, int $y, callable $font): void
    {
        if ($text === '') {
            return;
        }

        $processor = $image->driver()->fontProcessor();
        assert($processor instanceof FontProcessor);
        $native = $image->core()->native();
        assert($native instanceof Imagick);

        $typeface = FontFactory::build($font);
        $textColor = new ImagickPixel(self::TEXT_COLOR);

        $outline = $processor->toImagickDraw($typeface, $textColor);
        $outline->setStrokeColor(new ImagickPixel(self::OUTLINE_COLOR));
        $outline->setStrokeWidth(self::OUTLINE_WIDTH);
        $letters = $processor->toImagickDraw($typeface, $textColor);

        /** @var Line $line */
        foreach ($processor->textBlock($text, $typeface, new Point($x, $y)) as $line) {
            $position = $line->position();
            $native->annotateImage($outline, $position->x(), $position->y(), 0, (string) $line);
            $native->annotateImage($letters, $position->x(), $position->y(), 0, (string) $line);
        }
    }

    /**
     * One run of a line written in more than one font (PhotoCollageCard: Rubik + a CJK fallback): drawn in `$font` at
     * $x, on the baseline `$lineFont`'s layout gives a line whose top is $y - so every run of the line sits on one line
     *
     * @param callable(FontFactory): mixed $font
     * @param callable(FontFactory): mixed $lineFont
     */
    public static function drawRun(ImageInterface $image, string $text, float $x, int $y, callable $font, callable $lineFont): void
    {
        if ($text === '') {
            return;
        }

        $processor = $image->driver()->fontProcessor();
        assert($processor instanceof FontProcessor);
        $native = $image->core()->native();
        assert($native instanceof Imagick);

        $baseline = $y;

        /** @var Line $line */
        foreach ($processor->textBlock('X', FontFactory::build($lineFont), new Point(0, $y)) as $line) {
            $baseline = $line->position()->y();
        }

        $typeface = FontFactory::build($font);
        $textColor = new ImagickPixel(self::TEXT_COLOR);
        $outline = $processor->toImagickDraw($typeface, $textColor);
        $outline->setStrokeColor(new ImagickPixel(self::OUTLINE_COLOR));
        $outline->setStrokeWidth(self::OUTLINE_WIDTH);

        $native->annotateImage($outline, $x, $baseline, 0, $text);
        $native->annotateImage($processor->toImagickDraw($typeface, $textColor), $x, $baseline, 0, $text);
    }
}
