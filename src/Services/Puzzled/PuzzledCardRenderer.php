<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use Intervention\Image\ImageManager;
use NumberFormatter;
use Psr\Log\LoggerInterface;
use Sentry\Tracing\SpanContext;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardImage;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardText;
use SpeedPuzzling\Web\Services\ImageMetadata;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Sentry\trace;

/**
 * Draws the "Puzzled" share images (docs/features/puzzled-2026.md "Share images", PLAN §6.4) with Imagick, from
 * PuzzledCardFacts only - nothing of who looks. Texts come from the translator in the card's locale ("Puzzled 2026" is
 * the brand, never translated), in Rubik with Noto Sans JP / Droid for what Rubik lacks (PuzzledCardFonts).
 *
 * **Story** (1080×1920, Instagram / WhatsApp status): the story's coral → indigo gradient, eased (storyStops(): a
 * lighter coral at the top, the turn between STORY_EASE_FROM and STORY_EASE_TO, a deeper indigo at the bottom - in the
 * middle of a straight coral → indigo neither white nor navy reaches 4.5:1). One column inside the safe zone - nothing
 * but background in the top SAFE_TOP and the bottom SAFE_BOTTOM px, where Instagram puts its buttons: the name (or
 * `#CODE`) and "Puzzled 2026" from the top on the coral, the identity row, three big numbers and
 * `myspeedpuzzling.com · #CODE` from the bottom on the indigo, the cover mosaic (cut along JigsawGeometry's grid lines)
 * centred in the space between. The ink of every line is white or navy, whichever contrasts more with the gradient
 * behind it (≥ 4.5:1 - white fails on coral, so the title is navy). A PNG; a JPEG as soon as a puzzle
 * picture is drawn (a PNG of photos is several MB, over the 1.5 MB limit).
 *
 * **og** (1200×630 JPEG < OG_MAX_BYTES, a link preview): the covers as a 3×3 puzzle on the left, the emblem (or the
 * piece) and "Puzzled 2026" on the gradient on the right - no other text (iMessage and WhatsApp crop text-heavy cards).
 *
 * **Tiers** (decided here, M3):
 * - full (5+ solves): mosaic 4×2 of the year's covers, the personality emblem with "My puzzle personality" and its
 *   name (a missing emblem file: the white piece), numbers puzzles / pieces / hours;
 * - short (2-4): a 4×1 mosaic, no personality - the white JigsawGeometry piece with a kind line; the same numbers;
 * - single (1): the one cover cut as ONE big jigsaw piece, the piece + "One puzzle, and it counts", the same numbers;
 * - community (0): the community's podium covers 3×1, the piece + "Part of a year of puzzling", the community's
 *   totals (puzzlers / puzzles / pieces) - nothing of the player but the name and code.
 * Hours are "~N" (rounded; known times only); under an hour minutes, none at all: puzzling days instead.
 * A missing cover (none, secret, unreadable) is a tile in the year's colour chips, else the brand palette.
 */
readonly final class PuzzledCardRenderer
{
    /**
     * Bump when the cards are drawn differently: every card gets a new version (and URL) at once
     */
    public const int VERSION = 2;

    public const int SAFE_TOP = 250;
    public const int SAFE_BOTTOM = 340;
    public const int STORY_MAX_BYTES = 1_500_000;
    public const int OG_MAX_BYTES = 300_000;
    // The largest a cover is ever drawn (the single tier's big piece on the 1080 px Story is well below it)
    public const int COVER_MAX_EDGE = 1400;
    public const float MIN_CONTRAST = 4.5;

    public const string BRAND = 'Puzzled 2026';
    public const string SITE = 'myspeedpuzzling.com';

    public const string CORAL = '#fe696a';
    public const string INDIGO = '#4e54c8';
    public const string NAVY = '#1b2033';
    public const string WHITE = '#ffffff';

    /** The Story's coral → indigo turn (smoothstep, in STORY_EASE_STEPS straight pieces): the name and the brand sit above it, the identity row below */
    private const int STORY_EASE_FROM = 300;
    private const int STORY_EASE_TO = 1150;
    private const int STORY_EASE_STEPS = 10;
    /** @var list<array{int, string}> */
    private const array OG_STOPS = [[0, self::CORAL], [629, self::INDIGO]];

    /** Tiles where a cover is missing and the year has no colour chips */
    private const array PALETTE = ['#ffc857', '#42d697', '#8f6bff', '#ff9f5a', '#2b2f7a', '#5fd3e8', '#f26ca7', '#b7a6ff', '#1f9e6b'];

    private const int STORY_COLUMN = 900;
    private const int OG_MOSAIC = 630;
    private const int JPEG_QUALITY = 88;
    private const int JPEG_MIN_QUALITY = 60;

    public function __construct(
        private ImageManager $imageManager,
        private JigsawGeometry $jigsawGeometry,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private string $puzzledEmblemDirectory,
    ) {
    }

    /**
     * @param list<null|string> $coverBytes the pictures of PuzzledCardFacts::$covers, in its order (null: not read)
     */
    public function draw(PuzzledCardFacts $facts, PuzzledCardVariant $variant, string $locale, array $coverBytes): PuzzledCardImage
    {
        /** @var list<PuzzledCardText> $texts */
        $texts = [];

        $canvas = trace(
            // Not an arrow function: the lines drawn come back through $texts
            function () use ($facts, $variant, $locale, $coverBytes, &$texts): Imagick {
                return $variant === PuzzledCardVariant::Story
                    ? $this->drawStory($facts, $locale, $coverBytes, $texts)
                    : $this->drawOg($facts, $coverBytes, $texts);
            },
            SpanContext::make()->setOp('puzzled_card')->setDescription('draw ' . $variant->value),
        );

        ImageMetadata::strip($canvas);

        try {
            if ($variant === PuzzledCardVariant::Story && $facts->hasCoverPictures() === false) {
                $canvas->setImageFormat('png');
                $canvas->setOption('png:compression-level', '9');

                return new PuzzledCardImage($canvas->getImageBlob(), 'image/png', $texts);
            }

            $maxBytes = $variant === PuzzledCardVariant::Og ? self::OG_MAX_BYTES : self::STORY_MAX_BYTES;

            return new PuzzledCardImage(self::jpeg($canvas, $maxBytes), 'image/jpeg', $texts);
        } finally {
            $canvas->clear();
        }
    }

    /**
     * The emblem file drawn for a personality - null when there is none (the white piece is drawn instead)
     */
    public function emblemFile(null|PuzzledPersonality $personality): null|string
    {
        if ($personality === null) {
            return null;
        }

        $file = rtrim($this->puzzledEmblemDirectory, '/') . '/' . $personality->value . '.png';

        return is_file($file) ? $file : null;
    }

    /**
     * The background colour at a row: the Story's gradient (a light coral under the name and the brand, coral to
     * indigo behind the mosaic, a deepening indigo under the identity, numbers and footer - so navy ink stays readable
     * above and white below, which a straight coral → indigo cannot give: both inks fall under 4.5:1 in its middle),
     * the og's right panel straight coral → indigo
     *
     * @return array{int, int, int}
     */
    public static function gradientAt(PuzzledCardVariant $variant, float $y): array
    {
        $stops = $variant === PuzzledCardVariant::Story ? self::storyStops() : self::OG_STOPS;
        [$fromY, $from] = $stops[0];
        [$toY, $to] = $stops[0];

        foreach ($stops as $index => [$stopY, $colour]) {
            if ($index > 0 && $y <= $stopY) {
                [$fromY, $from] = $stops[$index - 1];
                [$toY, $to] = [$stopY, $colour];

                break;
            }

            [$fromY, $from] = [$stopY, $colour];
            [$toY, $to] = [$stopY, $colour];
        }

        $t = $toY > $fromY ? max(0.0, min(1.0, ($y - $fromY) / ($toY - $fromY))) : 0.0;
        $a = self::rgb($from);
        $b = self::rgb($to);

        return [
            (int) round($a[0] + ($b[0] - $a[0]) * $t),
            (int) round($a[1] + ($b[1] - $a[1]) * $t),
            (int) round($a[2] + ($b[2] - $a[2]) * $t),
        ];
    }

    /**
     * The Story's stops: a light coral at the top, coral → indigo eased between STORY_EASE_FROM and STORY_EASE_TO, then
     * a deepening indigo to the bottom
     *
     * @return list<array{int, string}> row => colour
     */
    private static function storyStops(): array
    {
        $coral = self::rgb(self::CORAL);
        $indigo = self::rgb(self::INDIGO);
        $stops = [[0, '#ff806f']];

        for ($step = 0; $step <= self::STORY_EASE_STEPS; $step++) {
            $t = $step / self::STORY_EASE_STEPS;
            $eased = $t * $t * (3 - 2 * $t);
            $stops[] = [
                (int) round(self::STORY_EASE_FROM + (self::STORY_EASE_TO - self::STORY_EASE_FROM) * $t),
                sprintf(
                    '#%02x%02x%02x',
                    (int) round($coral[0] + ($indigo[0] - $coral[0]) * $eased),
                    (int) round($coral[1] + ($indigo[1] - $coral[1]) * $eased),
                    (int) round($coral[2] + ($indigo[2] - $coral[2]) * $eased),
                ),
            ];
        }

        $stops[] = [1919, '#3f43ad'];

        return $stops;
    }

    /**
     * WCAG contrast ratio of two sRGB colours
     *
     * @param array{int, int, int} $a
     * @param array{int, int, int} $b
     */
    public static function contrast(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * @return array{int, int, int}
     */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /**
     * @param list<null|string> $coverBytes
     * @param list<PuzzledCardText> $texts
     */
    private function drawStory(PuzzledCardFacts $facts, string $locale, array $coverBytes, array &$texts): Imagick
    {
        $variant = PuzzledCardVariant::Story;
        $width = $variant->width();
        $height = $variant->height();
        $canvas = self::gradient($variant);
        $left = ($width - self::STORY_COLUMN) / 2;
        $column = self::STORY_COLUMN;
        $background = static fn (float $y): array => self::gradientAt($variant, $y);

        // Top: the name and the brand, on the light coral
        $nameSize = 54.0;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 150.0, $column, -3.0);
        [$nameAscent, $nameDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $nameSize);
        [$titleAscent, $titleDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $titleSize);

        $y = self::SAFE_TOP + 36;
        $texts[] = $this->line($canvas, $facts->name, PuzzledCardFonts::BOLD, $nameSize, $left, $y, $column, 'center', $background, shortenable: true);
        $y += $nameAscent + $nameDescent;
        // The brand sits tight under the name: its cap height, not the font's full ascent
        $texts[] = $this->line($canvas, self::BRAND, PuzzledCardFonts::BLACK, $titleSize, $left, $y - $titleAscent * 0.14, $column, 'center', $background, letterSpacing: -3.0);
        $topBottom = $y + $titleAscent * 0.86 + $titleDescent * 0.5;

        // Bottom, from the safe zone's edge up: footer, numbers, identity - on the indigo
        $numbers = $this->numbers($facts, $locale);
        $identity = $this->identityTexts($facts, $locale);
        $iconSize = $facts->tier === PuzzledTier::Full && $this->emblemFile($facts->personality) !== null ? 250 : 190;
        $identityTextWidth = $column - $iconSize - 44;
        $identityHeight = max($iconSize, $this->identityHeight($identity, $identityTextWidth));
        $numbersHeight = $this->numbersHeight($numbers);
        $footerSize = 36.0;
        [$footerAscent, $footerDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::MEDIUM, $footerSize);

        $footerTop = $height - self::SAFE_BOTTOM - 16 - ($footerAscent + $footerDescent);
        $numbersTop = $footerTop - 52 - $numbersHeight;
        $identityTop = $numbersTop - ($numbersHeight > 0 ? 48 : 0) - $identityHeight;

        // The middle: the mosaic, as large as the space between allows
        $space = $identityTop - 48 - ($topBottom + 40);
        $mosaic = $this->storyMosaic($facts, $coverBytes, (int) floor($space));
        $mosaicTop = $topBottom + 40 + max(0, ($space - $mosaic->getImageHeight()) / 2);
        self::compositeWithShadow($canvas, $mosaic, (int) round(($width - $mosaic->getImageWidth()) / 2), (int) round($mosaicTop));
        $mosaic->clear();

        $this->drawIdentity($canvas, $texts, $facts, $identity, $iconSize, $left, $identityTop, $identityHeight, $identityTextWidth, $background);
        $this->drawNumbers($canvas, $texts, $numbers, $left, $numbersTop, $column, $background);
        $texts[] = $this->line($canvas, self::SITE . ' · ' . $facts->code, PuzzledCardFonts::MEDIUM, $footerSize, $left, $footerTop, $column, 'center', $background);

        return $canvas;
    }

    /**
     * @param list<null|string> $coverBytes
     * @param list<PuzzledCardText> $texts
     */
    private function drawOg(PuzzledCardFacts $facts, array $coverBytes, array &$texts): Imagick
    {
        $variant = PuzzledCardVariant::Og;
        $width = $variant->width();
        $height = $variant->height();
        $panelWidth = $width - self::OG_MOSAIC;

        $canvas = new Imagick();
        $canvas->newImage($width, $height, new ImagickPixel(self::NAVY));
        $canvas->setImageColorspace(Imagick::COLORSPACE_SRGB);

        $panel = self::gradient($variant, $panelWidth);
        $canvas->compositeImage($panel, Imagick::COMPOSITE_OVER, self::OG_MOSAIC, 0);
        $panel->clear();

        $tiles = $this->tiles($facts, $coverBytes, 9);

        if ($facts->tier === PuzzledTier::Single && $tiles[0] instanceof Imagick) {
            // One picture cut into nine pieces
            $mosaic = self::cover($tiles[0], self::OG_MOSAIC, self::OG_MOSAIC);
        } else {
            $mosaic = $this->grid($tiles, 3, 3, intdiv(self::OG_MOSAIC, 3));
        }

        $this->drawGridLines($mosaic, 3, 3, self::OG_MOSAIC / 3, 3.0, 0.9);
        $canvas->compositeImage($mosaic, Imagick::COMPOSITE_OVER, 0, 0);
        $mosaic->clear();
        self::clearTiles($tiles);

        $background = static fn (float $y): array => self::gradientAt($variant, $y);
        $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
        $iconSize = $emblem !== null ? 330 : 230;
        $iconTop = $emblem !== null ? 52 : 92;
        $this->drawIcon($canvas, $emblem, self::OG_MOSAIC + ($panelWidth - $iconSize) / 2, $iconTop, $iconSize);

        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 76.0, $panelWidth - 80, -2.0);
        $texts[] = $this->line($canvas, self::BRAND, PuzzledCardFonts::BLACK, $titleSize, self::OG_MOSAIC + 40, 448, $panelWidth - 80, 'center', $background, letterSpacing: -2.0);

        return $canvas;
    }

    /**
     * @return array{label: null|string, line: string}
     */
    private function identityTexts(PuzzledCardFacts $facts, string $locale): array
    {
        if ($facts->tier === PuzzledTier::Full && $facts->personality !== null) {
            return [
                'label' => $this->translator->trans('puzzled.card.personality', locale: $locale),
                'line' => $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale),
            ];
        }

        $key = match ($facts->tier) {
            PuzzledTier::Single => 'puzzled.card.single',
            PuzzledTier::Community => 'puzzled.card.community',
            default => 'puzzled.card.short',
        };

        return ['label' => null, 'line' => $this->translator->trans($key, locale: $locale)];
    }

    /**
     * @param array{label: null|string, line: string} $identity
     */
    private function identityHeight(array $identity, float $width): float
    {
        $height = 0.0;

        if ($identity['label'] !== null) {
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, 34);
            $height += $ascent + $descent + 4;
        }

        $lineSize = $identity['label'] !== null ? 60.0 : 52.0;
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $lineSize);
        $lines = PuzzledCardFonts::wrap($identity['line'], PuzzledCardFonts::BOLD, $lineSize, $width, 2);

        return $height + count($lines) * ($ascent + $descent) * 0.92;
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{label: null|string, line: string} $identity
     * @param callable(float): array{int, int, int} $background
     */
    private function drawIdentity(Imagick $canvas, array &$texts, PuzzledCardFacts $facts, array $identity, int $iconSize, float $left, float $top, float $rowHeight, float $textWidth, callable $background): void
    {
        $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
        $this->drawIcon($canvas, $emblem, $left, $top + ($rowHeight - $iconSize) / 2, $iconSize);

        $x = $left + $iconSize + 44;
        $y = $top + ($rowHeight - $this->identityHeight($identity, $textWidth)) / 2;

        if ($identity['label'] !== null) {
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, 34);
            $texts[] = $this->line($canvas, $identity['label'], PuzzledCardFonts::REGULAR, 34, $x, $y, $textWidth, 'left', $background);
            $y += $ascent + $descent + 4;
        }

        $lineSize = $identity['label'] !== null ? 60.0 : 52.0;
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $lineSize);

        foreach (PuzzledCardFonts::wrap($identity['line'], PuzzledCardFonts::BOLD, $lineSize, $textWidth, 2) as $line) {
            $texts[] = $this->line($canvas, $line, PuzzledCardFonts::BOLD, $lineSize, $x, $y, $textWidth, 'left', $background);
            $y += ($ascent + $descent) * 0.92;
        }
    }

    /**
     * The three big numbers of the card, each a figure and its label
     *
     * @return list<array{string, string}>
     */
    private function numbers(PuzzledCardFacts $facts, string $locale): array
    {
        $format = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $figure = static fn (int $number): string => (string) $format->format($number);
        $label = fn (string $key, int $count): string => $this->translator->trans($key, ['%count%' => $count], locale: $locale);

        if ($facts->tier === PuzzledTier::Community) {
            if ($facts->communityPuzzlers === null || $facts->communitySolves === null || $facts->communityPieces === null) {
                return [];
            }

            return [
                [$figure($facts->communityPuzzlers), $label('puzzled.card.puzzlers', $facts->communityPuzzlers)],
                [$figure($facts->communitySolves), $label('puzzled.card.puzzles', $facts->communitySolves)],
                [$figure($facts->communityPieces), $label('puzzled.card.pieces', $facts->communityPieces)],
            ];
        }

        $numbers = [
            [$figure($facts->solves), $label('puzzled.card.puzzles', $facts->solves)],
            [$figure($facts->pieces), $label('puzzled.card.pieces', $facts->pieces)],
        ];

        $about = fn (int $number): string => $this->translator->trans('puzzled.card.about', ['%figure%' => $figure($number)], locale: $locale);

        if ($facts->seconds >= 3600) {
            $hours = (int) round($facts->seconds / 3600);
            $numbers[] = [$about($hours), $label('puzzled.card.hours', $hours)];
        } elseif ($facts->seconds > 0) {
            $minutes = max(1, (int) round($facts->seconds / 60));
            $numbers[] = [$about($minutes), $label('puzzled.card.minutes', $minutes)];
        } elseif ($facts->activeDays > 0) {
            $numbers[] = [$figure($facts->activeDays), $label('puzzled.card.days', $facts->activeDays)];
        }

        return $numbers;
    }

    /**
     * @param list<array{string, string}> $numbers
     */
    private function numbersHeight(array $numbers): float
    {
        if ($numbers === []) {
            return 0.0;
        }

        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, 92);
        [$labelAscent, $labelDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, 32);
        $columnWidth = self::STORY_COLUMN / count($numbers) - 24;
        $lines = 1;

        foreach ($numbers as [, $label]) {
            $lines = max($lines, count(PuzzledCardFonts::wrap($label, PuzzledCardFonts::REGULAR, 32, $columnWidth, 2)));
        }

        return ($ascent + $descent) * 0.9 + $lines * ($labelAscent + $labelDescent) * 0.95;
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param list<array{string, string}> $numbers
     * @param callable(float): array{int, int, int} $background
     */
    private function drawNumbers(Imagick $canvas, array &$texts, array $numbers, float $left, float $top, float $width, callable $background): void
    {
        if ($numbers === []) {
            return;
        }

        $cell = $width / count($numbers);
        $columnWidth = $cell - 24;
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, 92);
        [$labelAscent, $labelDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, 32);

        // One size for all figures - the widest decides, so they read as one row
        $figureSize = 92.0;

        foreach ($numbers as [$figure]) {
            $figureSize = min($figureSize, self::fitSize($figure, PuzzledCardFonts::BLACK, 92.0, $columnWidth, -1.0));
        }

        foreach ($numbers as $index => [$figure, $label]) {
            $x = $left + $index * $cell + 12;
            // Smaller figures keep their baseline on the row's
            $texts[] = $this->line($canvas, $figure, PuzzledCardFonts::BLACK, $figureSize, $x, $top + ($ascent - $ascent * $figureSize / 92), $columnWidth, 'center', $background, letterSpacing: -1.0);
            $y = $top + ($ascent + $descent) * 0.9;

            foreach (PuzzledCardFonts::wrap($label, PuzzledCardFonts::REGULAR, 32, $columnWidth, 2) as $labelLine) {
                $texts[] = $this->line($canvas, $labelLine, PuzzledCardFonts::REGULAR, 32, $x, $y, $columnWidth, 'center', $background);
                $y += ($labelAscent + $labelDescent) * 0.95;
            }
        }
    }

    /**
     * Draws one line of text and says what was drawn. Too wide: a name is shortened with an ellipsis, any other text
     * is drawn smaller (the checks fail on a label that does not fit - a translation to shorten).
     *
     * @param callable(float): array{int, int, int} $background the gradient behind a row
     */
    private function line(
        Imagick $canvas,
        string $text,
        string $weight,
        float $size,
        float $left,
        float $top,
        float $maxWidth,
        string $align,
        callable $background,
        float $letterSpacing = 0.0,
        bool $shortenable = false,
    ): PuzzledCardText {
        $drawn = PuzzledCardFonts::normalize($text);
        $shortened = false;

        if ($shortenable) {
            $drawn = PuzzledCardFonts::ellipsize($drawn, $weight, $size, $maxWidth, $letterSpacing);
            $shortened = $drawn !== PuzzledCardFonts::normalize($text);
        }

        $width = PuzzledCardFonts::width($drawn, $weight, $size, $letterSpacing);
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics($weight, $size);
        $x = $align === 'center' ? $left + ($maxWidth - $width) / 2 : $left;
        $ink = self::inkFor($background, $top, $top + $ascent + $descent);

        PuzzledCardFonts::annotate($canvas, $drawn, $weight, $size, $ink, $x, $top + $ascent, $letterSpacing);

        return new PuzzledCardText($drawn, $weight, $size, $x, $top, $width, $ascent + $descent, $maxWidth, $ink, $shortened);
    }

    /**
     * White or navy - whichever keeps the higher contrast over the whole height of the line
     *
     * @param callable(float): array{int, int, int} $background
     */
    private static function inkFor(callable $background, float $top, float $bottom): string
    {
        $best = self::WHITE;
        $bestContrast = 0.0;

        foreach ([self::WHITE, self::NAVY] as $ink) {
            $worst = INF;

            for ($y = $top; $y <= $bottom; $y += max(1.0, ($bottom - $top) / 8)) {
                $worst = min($worst, self::contrast(self::rgb($ink), $background($y)));
            }

            if ($worst > $bestContrast) {
                $best = $ink;
                $bestContrast = $worst;
            }
        }

        return $best;
    }

    /**
     * The largest size up to $size at which the text fits $maxWidth
     */
    private static function fitSize(string $text, string $weight, float $size, float $maxWidth, float $letterSpacing = 0.0): float
    {
        $width = PuzzledCardFonts::width($text, $weight, $size, $letterSpacing);

        if ($width <= $maxWidth) {
            return $size;
        }

        $fitted = floor($size * $maxWidth / $width);

        while ($fitted > 8 && PuzzledCardFonts::width($text, $weight, $fitted, $letterSpacing) > $maxWidth) {
            $fitted--;
        }

        return $fitted;
    }

    /**
     * The Story's mosaic, cut along the jigsaw grid, with rounded corners - or for a single puzzle its picture as one
     * big piece
     *
     * @param list<null|string> $coverBytes
     */
    private function storyMosaic(PuzzledCardFacts $facts, array $coverBytes, int $maxHeight): Imagick
    {
        [$cols, $rows, $cell] = match ($facts->tier) {
            PuzzledTier::Full => [4, 2, 225],
            PuzzledTier::Community => [3, 1, 300],
            PuzzledTier::Single => [1, 1, 0],
            PuzzledTier::Short => [4, 1, 225],
        };
        $cell = max(100, min($cell, intdiv($maxHeight, $rows)));

        if ($facts->tier === PuzzledTier::Single) {
            $tiles = $this->tiles($facts, $coverBytes, 1);
            // The piece's box is its side + a tab (26 %) + the outline's margin
            $piece = $this->bigPiece($tiles[0], (int) max(200, min(420, ($maxHeight - 24) / 1.26)));
            self::clearTiles($tiles);

            return $piece;
        }

        $tiles = $this->tiles($facts, $coverBytes, $cols * $rows);
        $mosaic = $this->grid($tiles, $cols, $rows, $cell);
        self::clearTiles($tiles);
        $this->drawGridLines($mosaic, $cols, $rows, $cell, 4.0, 0.92);
        self::roundCorners($mosaic, 28);

        return $mosaic;
    }

    /**
     * $count tiles: the covers that decode (cropped later), a colour for every other place
     *
     * @param list<null|string> $coverBytes
     * @return list<Imagick|string> a picture, or a `#rrggbb` tile
     */
    private function tiles(PuzzledCardFacts $facts, array $coverBytes, int $count): array
    {
        $colours = $facts->colours !== [] ? $facts->colours : self::PALETTE;
        $tiles = [];

        foreach (array_slice($facts->covers, 0, $count) as $index => $path) {
            $bytes = $coverBytes[$index] ?? null;

            if ($path !== null && $bytes !== null) {
                try {
                    $native = $this->imageManager->decodeBinary($bytes)->core()->native();
                    assert($native instanceof Imagick);
                    $tile = clone $native;
                    $native->clear();
                    // Up to nine covers are held at once: each shrinks right away to the largest size a card draws it
                    // at, so a huge original never costs its full decoded size per tile
                    if ($tile->getImageWidth() > self::COVER_MAX_EDGE || $tile->getImageHeight() > self::COVER_MAX_EDGE) {
                        $tile->thumbnailImage(self::COVER_MAX_EDGE, self::COVER_MAX_EDGE, true);
                    }
                    $tiles[] = $tile;

                    continue;
                } catch (\Throwable $exception) {
                    $this->logger->warning('A cover of a Puzzled card could not be decoded', [
                        'playerId' => $facts->playerId,
                        'path' => $path,
                        'exception' => $exception,
                    ]);
                }
            }

            $tiles[] = $colours[$index % count($colours)];
        }

        for ($index = count($tiles); $index < $count; $index++) {
            $tiles[] = $colours[$index % count($colours)];
        }

        return $tiles;
    }

    /**
     * @param list<Imagick|string> $tiles
     */
    private function grid(array $tiles, int $cols, int $rows, int $cell): Imagick
    {
        $grid = new Imagick();
        $grid->newImage($cols * $cell, $rows * $cell, new ImagickPixel(self::NAVY));
        $grid->setImageColorspace(Imagick::COLORSPACE_SRGB);

        foreach ($tiles as $index => $tile) {
            $x = ($index % $cols) * $cell;
            $y = intdiv($index, $cols) * $cell;

            if ($tile instanceof Imagick) {
                $picture = self::cover($tile, $cell, $cell);
                $grid->compositeImage($picture, Imagick::COMPOSITE_OVER, $x, $y);
                $picture->clear();

                continue;
            }

            $draw = new ImagickDraw();
            $draw->setFillColor(new ImagickPixel($tile));
            $draw->rectangle($x, $y, $x + $cell - 1, $y + $cell - 1);
            $grid->drawImage($draw);
        }

        return $grid;
    }

    /**
     * The jigsaw cut lines of a cols × rows grid (JigsawGeometry - the one source of piece shapes), in white
     */
    private function drawGridLines(Imagick $image, int $cols, int $rows, float $cell, float $strokeWidth, float $opacity): void
    {
        $path = $this->jigsawGeometry->gridLines($cols, $rows, $this->jigsawGeometry->edges($cols, $rows, 11));

        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('transparent'));
        $draw->setStrokeColor(new ImagickPixel(sprintf('rgba(255, 255, 255, %.2f)', $opacity)));
        $draw->setStrokeWidth($strokeWidth);
        $draw->setStrokeAntialias(true);
        $draw->setStrokeLineCap(Imagick::LINECAP_ROUND);
        $draw->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        self::tracePath($draw, $path, $cell / 100, 0.0, 0.0);
        $image->drawImage($draw);
    }

    /**
     * The single puzzle as one big piece (prototype `#pc`: tab top and right, blank bottom and left), picture or colour
     */
    private function bigPiece(Imagick|string $tile, int $side): Imagick
    {
        $depth = (int) ceil($side * 0.26);
        $margin = 12;
        $box = $side + $depth + 2 * $margin;
        $offsetX = $margin;
        $offsetY = $margin + $depth;
        $path = $this->jigsawGeometry->piece([1, 1, -1, -1], $side, $offsetX, $offsetY);
        $points = array_map(
            static fn (array $point): array => ['x' => $point[0], 'y' => $point[1]],
            $this->jigsawGeometry->polygon($path, 24),
        );

        $fill = new Imagick();

        if ($tile instanceof Imagick) {
            $picture = self::cover($tile, $side + $depth, $side + $depth);
            $fill->newImage($box, $box, new ImagickPixel('transparent'));
            $fill->compositeImage($picture, Imagick::COMPOSITE_OVER, $margin, $margin);
            $picture->clear();
        } else {
            $fill->newImage($box, $box, new ImagickPixel($tile));
        }

        $fill->setImageFormat('png');

        $mask = new Imagick();
        $mask->newImage($box, $box, new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->polygon($points);
        $mask->drawImage($draw);
        $fill->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
        $mask->clear();

        $outline = new ImagickDraw();
        $outline->setFillColor(new ImagickPixel('transparent'));
        $outline->setStrokeColor(new ImagickPixel('rgba(255, 255, 255, 0.95)'));
        $outline->setStrokeWidth(7);
        $outline->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        $outline->polygon($points);
        $fill->drawImage($outline);

        return $fill;
    }

    /**
     * The personality emblem (its pastel disc carries it on any background), else the white JigsawGeometry piece
     */
    private function drawIcon(Imagick $canvas, null|string $emblemFile, float $left, float $top, int $size): void
    {
        if ($emblemFile !== null) {
            try {
                $emblem = new Imagick($emblemFile);
                $emblem->resizeImage($size, $size, Imagick::FILTER_LANCZOS, 1);
                self::compositeWithShadow($canvas, $emblem, (int) round($left), (int) round($top), 0.22);
                $emblem->clear();

                return;
            } catch (\ImagickException $exception) {
                $this->logger->warning('A Puzzled emblem could not be read', [
                    'file' => $emblemFile,
                    'exception' => $exception,
                ]);
            }
        }

        // The single-piece icon fills 60 of its 100 units (+ its tabs): scaled so the piece itself is the size asked
        $scale = $size / 86;
        $points = array_map(
            static fn (array $point): array => ['x' => $left + ($point[0] - 14) * $scale, 'y' => $top + ($point[1] - 14) * $scale],
            $this->jigsawGeometry->polygon($this->jigsawGeometry->singlePiece(), 24),
        );

        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel(self::WHITE));
        $draw->polygon($points);
        $canvas->drawImage($draw);
    }

    /**
     * Absolute M / L / C commands of a JigsawGeometry path into ImagickDraw path commands
     */
    private static function tracePath(ImagickDraw $draw, string $path, float $scale, float $offsetX, float $offsetY): void
    {
        preg_match_all('/([MLCZ])([^MLCZ]*)/', $path, $commands, PREG_SET_ORDER);
        $draw->pathStart();

        foreach ($commands as [, $command, $arguments]) {
            $numbers = array_map(
                floatval(...),
                preg_split('/[\s,]+/', trim($arguments), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            );
            $at = static fn (int $index, bool $isX): float => ($numbers[$index] ?? 0.0) * $scale + ($isX ? $offsetX : $offsetY);

            // One path of several subpaths: each M starts a new one
            match ($command) {
                'M' => $draw->pathMoveToAbsolute($at(0, true), $at(1, false)),
                'L' =>$draw->pathLineToAbsolute($at(0, true), $at(1, false)),
                'C' => $draw->pathCurveToAbsolute($at(0, true), $at(1, false), $at(2, true), $at(3, false), $at(4, true), $at(5, false)),
                default => $draw->pathClose(),
            };
        }

        $draw->pathFinish();
    }

    /**
     * The variant's background, segment by segment between its stops (gradientAt() says the colour of every row)
     */
    private static function gradient(PuzzledCardVariant $variant, null|int $width = null): Imagick
    {
        $width ??= $variant->width();
        $stops = $variant === PuzzledCardVariant::Story ? self::storyStops() : self::OG_STOPS;

        $canvas = new Imagick();
        $canvas->newImage($width, $variant->height(), new ImagickPixel($stops[0][1]));
        $canvas->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $canvas->setImageFormat('png');

        for ($index = 1, $count = count($stops); $index < $count; $index++) {
            [$fromY, $from] = $stops[$index - 1];
            [$toY, $to] = $stops[$index];
            $segment = new Imagick();
            $segment->newPseudoImage($width, $toY - $fromY + 1, 'gradient:' . $from . '-' . $to);
            $canvas->compositeImage($segment, Imagick::COMPOSITE_COPY, 0, $fromY);
            $segment->clear();
        }

        return $canvas;
    }

    /**
     * The picture cropped to fill the box, centred
     */
    private static function cover(Imagick $picture, int $width, int $height): Imagick
    {
        $copy = clone $picture;
        $copy->setImageBackgroundColor(new ImagickPixel(self::NAVY));
        $copy = $copy->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $copy->cropThumbnailImage($width, $height);
        $copy->setImagePage(0, 0, 0, 0);

        return $copy;
    }

    private static function roundCorners(Imagick $image, int $radius): void
    {
        $mask = new Imagick();
        $mask->newImage($image->getImageWidth(), $image->getImageHeight(), new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->roundRectangle(0, 0, $image->getImageWidth() - 1, $image->getImageHeight() - 1, $radius, $radius);
        $mask->drawImage($draw);

        $image->setImageFormat('png');
        $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
        $image->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
        $mask->clear();
    }

    /**
     * A soft navy shadow under a picture - depth on the flat gradient
     */
    private static function compositeWithShadow(Imagick $canvas, Imagick $image, int $x, int $y, float $strength = 0.3): void
    {
        $shadow = clone $image;
        $shadow->setImageBackgroundColor(new ImagickPixel(self::NAVY));
        $shadow->shadowImage((int) round($strength * 100), 14, 0, 0);
        $canvas->compositeImage($shadow, Imagick::COMPOSITE_OVER, $x - 28, $y - 28 + 14);
        $shadow->clear();

        $canvas->compositeImage($image, Imagick::COMPOSITE_OVER, $x, $y);
    }

    /**
     * @param list<Imagick|string> $tiles
     */
    private static function clearTiles(array $tiles): void
    {
        foreach ($tiles as $tile) {
            if ($tile instanceof Imagick) {
                $tile->clear();
            }
        }
    }

    /**
     * A progressive JPEG, its quality stepped down until it is under $maxBytes
     */
    private static function jpeg(Imagick $canvas, int $maxBytes): string
    {
        $quality = self::JPEG_QUALITY;

        while (true) {
            $jpeg = clone $canvas;
            $jpeg->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            $jpeg->setImageFormat('pjpeg');
            $jpeg->setImageCompression(Imagick::COMPRESSION_JPEG);
            $jpeg->setImageCompressionQuality($quality);
            $jpeg->setSamplingFactors(['2x2', '1x1', '1x1']);
            $blob = $jpeg->getImageBlob();
            $jpeg->clear();

            if (strlen($blob) <= $maxBytes || $quality <= self::JPEG_MIN_QUALITY) {
                return $blob;
            }

            $quality -= 7;
        }
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private static function luminance(array $rgb): float
    {
        $channel = static function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }
}
