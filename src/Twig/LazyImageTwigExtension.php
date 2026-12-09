<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class LazyImageTwigExtension extends AbstractExtension
{
    private const string PLACEHOLDER_IMAGE = '/img/placeholder-puzzle.jpg';

    public function __construct(
        readonly private ImageThumbnailTwigExtension $imageThumbnail,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('lazy_puzzle_image', $this->lazyPuzzleImage(...), ['is_safe' => ['html']]),
            new TwigFunction('puzzle_image_dimensions', $this->puzzleImageDimensions(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * Renders width/height attributes for an <img> so the browser can reserve
     * space with the correct aspect ratio before the image loads (CLS).
     * Display size is still controlled by CSS - only the attribute ratio matters.
     */
    public function puzzleImageDimensions(null|float $imageRatio, int $size, null|int $maxHeight = null): string
    {
        $maxHeight ??= $size;
        [$width, $height] = $this->calculateDimensions($size, $maxHeight, $imageRatio);

        return sprintf('width="%d" height="%d"', $width, $height);
    }

    /**
     * Generates a lazy-loaded puzzle image with wrapper and proper attributes.
     *
     * @param string|null $path Image path in S3
     * @param string $filter Imgproxy preset (puzzle_small, puzzle_medium)
     * @param string $alt Alt text for the image
     * @param int $position Position in list (1-based). First 4 positions are eager-loaded.
     * @param int $size Display size in pixels (60, 80, or 90)
     * @param string $class Additional CSS classes for the wrapper
     * @param bool $fetchpriorityHigh Marks the image as the likely LCP element (only applied to eager images)
     * @param bool $shaped The wrapper (and its grey placeholder) takes the picture's own box from $imageRatio instead of
     *                     the square $size x $maxHeight - no grey bands around a landscape or portrait picture
     *                     (`lazy-img-shaped`); without a ratio it stays the square
     * @param null|string $hiDpiFilter A sharper preset for 2x/3x screens (`srcset` "… 1x, … 2x") - a 64 px thumbnail is 192
     *                                 device pixels on an iPhone, more than `puzzle_small`'s 200 px box gives a
     *                                 landscape box in its height
     */
    public function lazyPuzzleImage(
        null|string $path,
        string $filter,
        null|string $alt,
        int $position = 999,
        int $size = 80,
        string $class = '',
        null|int $maxHeight = null,
        null|float $imageRatio = null,
        bool $fetchpriorityHigh = false,
        bool $shaped = false,
        null|string $hiDpiFilter = null,
    ): string {
        $src = $this->getImageSrc($path, $filter);
        $srcset = $path !== null && $hiDpiFilter !== null
            ? sprintf(' srcset="%s 1x, %s 2x"', htmlspecialchars($src, ENT_QUOTES, 'UTF-8'), htmlspecialchars($this->getImageSrc($path, $hiDpiFilter), ENT_QUOTES, 'UTF-8'))
            : '';
        $sizeClass = $this->getSizeClass($size);
        $maxHeight ??= $size;

        // Calculate accurate width/height from aspect ratio
        [$imgWidth, $imgHeight] = $this->calculateDimensions($size, $maxHeight, $imageRatio);

        // First 4 images are above-the-fold (eager loading)
        $isEager = $position <= 4;
        $loading = $isEager ? 'eager' : 'lazy';

        // Build wrapper classes
        $wrapperClasses = trim(sprintf('lazy-img-wrapper %s%s %s', $sizeClass, $shaped ? ' lazy-img-shaped' : '', $class));
        [$boxWidth, $boxHeight] = $shaped ? [$imgWidth, $imgHeight] : [$size, $maxHeight];

        // Build img classes and onload handler
        // Use both onload (for fresh loads) and inline complete check (for cached images after Turbo morph)
        if ($isEager) {
            $imgClasses = 'lazy-img loaded';
            $extraAttrs = $fetchpriorityHigh ? ' fetchpriority="high"' : '';
        } else {
            $imgClasses = 'lazy-img';
            $extraAttrs = ' onload="this.classList.add(\'loaded\')"';
        }

        return sprintf(
            '<span class="%s" style="width:%dpx;height:%dpx"><picture><img src="%s"%s alt="%s" loading="%s" class="%s" width="%d" height="%d" style="max-height:%dpx"%s></picture></span>',
            htmlspecialchars($wrapperClasses, ENT_QUOTES, 'UTF-8'),
            $boxWidth,
            $boxHeight,
            htmlspecialchars($src, ENT_QUOTES, 'UTF-8'),
            $srcset,
            htmlspecialchars($alt ?? '', ENT_QUOTES, 'UTF-8'),
            $loading,
            $imgClasses,
            $imgWidth,
            $imgHeight,
            $maxHeight,
            $extraAttrs,
        );
    }

    /**
     * Calculate accurate width and height from aspect ratio.
     *
     * @return array{int, int} [width, height]
     */
    private function calculateDimensions(int $size, int $maxHeight, null|float $ratio): array
    {
        // No ratio available - fall back to container dimensions (square assumption)
        if ($ratio === null || $ratio <= 0) {
            return [$size, $maxHeight];
        }

        if ($ratio >= 1) {
            // Landscape or square: width is constrained by $size
            $width = $size;
            $height = (int) round($size / $ratio);

            if ($height > $maxHeight) {
                $height = $maxHeight;
                $width = (int) round($maxHeight * $ratio);
            }
        } else {
            // Portrait: height is constrained by $maxHeight
            $height = $maxHeight;
            $width = (int) round($maxHeight * $ratio);

            if ($width > $size) {
                $width = $size;
                $height = (int) round($size / $ratio);
            }
        }

        return [$width, $height];
    }

    private function getImageSrc(null|string $path, string $filter): string
    {
        if ($path === null) {
            return self::PLACEHOLDER_IMAGE;
        }

        return $this->imageThumbnail->thumbnailUrl($path, $filter);
    }

    private function getSizeClass(int $size): string
    {
        return match (true) {
            $size <= 40 => 'lazy-img-40',
            $size <= 50 => 'lazy-img-50',
            $size <= 60 => 'lazy-img-60',
            $size <= 80 => 'lazy-img-80',
            $size <= 90 => 'lazy-img-90',
            default => 'lazy-img-100',
        };
    }
}
