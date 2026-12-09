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
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Sentry\trace;

/**
 * Draws the "Puzzled" share images (docs/features/puzzled-2026.md "Share images") with Imagick, from PuzzledCardFacts
 * only - nothing of who looks - in one of four styles the player picks (PuzzledCardStyle; backgrounds:
 * PuzzledCardBackdrop). Texts come from the translator in the card's locale ("Puzzled 2026" is the brand, never
 * translated), in Rubik with Noto Sans JP / Droid for what Rubik lacks (PuzzledCardFonts). The layout is the approved
 * board's (`puzzled-lab/redesign/round3.html`), the same for every style:
 *
 * **Story** (1080×1920 JPEG): inside the board's padding (9 / 8 / 7 % of the width), from the top: the name and
 * "Puzzled 2026" (Light: the year in coral), the covers, the identity row (a white disc with the personality icon - or
 * the site's puzzle icon in coral - next to a kicker and a bold line), the three numbers on a panel, the footer. The
 * free height is shared evenly between them (CSS `space-between`): no empty third.
 *
 * **og** (1200×630 JPEG < OG_MAX_BYTES, a link preview): the covers on the left half, the name, title, identity row and
 * the site on the right half, vertically centred.
 *
 * **The covers are a real jigsaw** (jigsawMosaic()): every piece is cut out of its own picture along its JigsawGeometry
 * outline, tabs included - a tab shows its piece's cover, never the neighbour's - and the cut lines are stroked over the
 * seams last. Never an empty place: as many places as covers shown (storyGrid(), ogGrid(): 2 → 2×1, 4 → 4×1 / 2×2,
 * 5 → 4×1, 7 → 3×2 …; one cover: one big piece on the Story; one to three covers: the first cut 3×3 on the og's square).
 * A card without any cover is a pattern of brand tints. The community card shows its three puzzles of the year as a
 * podium under a "Puzzles of the year" plate. The cut lines follow from the player's id.
 *
 * **Tiers**: full (5+ solves: the personality's icon, "My puzzle personality" and its name, puzzles / pieces /
 * hours), short (2-4: the puzzle icon and a kind line), single (1: the one cover as ONE big piece), community (0:
 * "Our community in 2026" over "Part of a year of puzzling", the community's totals - nothing of the player but the
 * name and code). Hours are rounded (known times only); under an hour minutes, none at all: puzzling days.
 *
 * **Texts** never leave their box: a name takes two lines before it shrinks (→ NAME_MIN_SIZE) and is shortened only
 * then, at a word boundary; the other lines shrink to fit two balanced lines (PuzzledCardFonts::fit(): no short word
 * at a line's end, kinsoku for Japanese). A private player's `#CODE` is the name and is not repeated in the footer.
 * Contrast: Light, Dark and Covers keep every line at 4.5:1 or more (Covers darkens its veil where a cover is too light:
 * PuzzledCardBackdrop::whiteInk()); Colour is white on coral as decided (2.3-3.2:1, COLOUR_CONTRAST).
 */
readonly final class PuzzledCardRenderer
{
    /**
     * Bump when the cards are drawn differently: every card gets a new version (and URL) at once
     */
    public const int VERSION = 6;

    public const int STORY_MAX_BYTES = 1_500_000;
    public const int OG_MAX_BYTES = 300_000;
    // The largest a cover is ever drawn (the single tier's big piece on the 1080 px Story is well below it)
    public const int COVER_MAX_EDGE = 1400;
    public const float MIN_CONTRAST = 4.5;
    /** White on the Colour style's coral, as decided on the board: 2.29:1 on the lightest stop (#ff8a7a), less the grain */
    public const float COLOUR_CONTRAST = 2.2;

    public const string BRAND = 'Puzzled 2026';
    public const string SITE = 'myspeedpuzzling.com';

    public const string CORAL = '#fe696a';
    public const string INDIGO = '#4e54c8';
    public const string NAVY = '#1b2033';
    public const string INK = '#2b3445';
    // The board's #6b7488 is 4.3:1 on Light's coral glow: a step darker keeps 4.5
    public const string MUTED = '#5d6679';
    public const string WHITE = '#ffffff';

    /** The board's Story padding: 9 % of the width at the top, 8 % at the sides, 7 % at the bottom */
    public const int STORY_TOP = 97;
    public const int STORY_SIDE = 86;
    public const int STORY_BOTTOM = 76;
    private const int STORY_COLUMN = 1080 - 2 * self::STORY_SIDE;
    private const int STORY_MIN_GAP = 48;

    /**
     * @var list<array{string, string}> A card without any cover: two-stop tints of the brand, bold coral and indigo
     * between pale ones (in a 3-wide grid they run as diagonals) - a pattern on purpose, never one pale gap
     */
    private const array FILLERS = [
        ['#ff8a80', '#fe5f62'],
        ['#e4e5f9', '#c6c8f1'],
        ['#7176da', '#4e54c8'],
        ['#ffe1da', '#ffbdb2'],
    ];
    /** The share of a cover's width and height left out on each side (a corner sticker, a scanner's edge) */
    private const float COVER_INSET = 0.04;
    /** The identity row's bold line stays on one line when that shrinks it at most to this share of its size */
    private const float ONE_LINE_SHRINK = 0.88;
    /** The smallest a name is drawn before it is shortened (at a word boundary) */
    private const float NAME_MIN_SIZE = 40.0;

    /** The site's puzzle icon (templates/_puzzle_icon.html.twig: Lucide `puzzle`, ISC), on a 24 × 24 grid */
    public const string PUZZLE_ICON = 'M15.39 4.39a1 1 0 0 0 1.68-.474 2.5 2.5 0 1 1 3.014 3.015 1 1 0 0 0-.474 1.68l1.683 1.682a2.414 2.414 0 0 1 0 3.414L19.61 15.39a1 1 0 0 1-1.68-.474 2.5 2.5 0 1 0-3.014 3.015 1 1 0 0 1 .474 1.68l-1.683 1.682a2.414 2.414 0 0 1-3.414 0L8.61 19.61a1 1 0 0 0-1.68.474 2.5 2.5 0 1 1-3.014-3.015 1 1 0 0 0 .474-1.68l-1.683-1.682a2.414 2.414 0 0 1 0-3.414L4.39 8.61a1 1 0 0 1 1.68.474 2.5 2.5 0 1 0 3.014-3.015 1 1 0 0 1-.474-1.68l1.683-1.682a2.414 2.414 0 0 1 3.414 0z';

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
    public function draw(PuzzledCardFacts $facts, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale, array $coverBytes): PuzzledCardImage
    {
        /** @var list<PuzzledCardText> $texts */
        $texts = [];
        $pictures = $this->pictures($facts, $coverBytes, PuzzledCardFacts::MAX_COVERS);
        // From my puzzles without a single picture that decodes: Light
        $style = self::drawnStyle($style, $pictures !== []);

        try {
            $canvas = trace(
                // Not an arrow function: the lines drawn come back through $texts
                function () use ($facts, $variant, $style, $locale, $pictures, &$texts): Imagick {
                    return $variant === PuzzledCardVariant::Story
                        ? $this->drawStory($facts, $style, $locale, $pictures, $texts)
                        : $this->drawOg($facts, $style, $locale, $pictures, $texts);
                },
                SpanContext::make()->setOp('puzzled_card')->setDescription('draw ' . $variant->value . ' ' . $style->value),
            );
        } finally {
            self::clearPictures($pictures);
        }

        ImageMetadata::strip($canvas);

        try {
            $maxBytes = $variant === PuzzledCardVariant::Og ? self::OG_MAX_BYTES : self::STORY_MAX_BYTES;

            return new PuzzledCardImage(self::jpeg($canvas, $maxBytes), 'image/jpeg', $texts, $style);
        } finally {
            $canvas->clear();
        }
    }

    /**
     * The style a card is drawn in: From my puzzles needs a cover picture, else it is Light
     */
    public static function drawnStyle(PuzzledCardStyle $style, bool $hasPictures): PuzzledCardStyle
    {
        return $style === PuzzledCardStyle::Covers && $hasPictures === false ? PuzzledCardStyle::Light : $style;
    }

    /**
     * The personality icon drawn for a personality - null when there is none (the puzzle icon is drawn instead)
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
     * The inks of a style: text, quieter text (kicker, footer), the year in the title, and the numbers' panel's two
     *
     * @return array{ink: string, muted: string, year: string, panelInk: string, panelMuted: string}
     */
    public static function palette(PuzzledCardStyle $style): array
    {
        return match ($style) {
            PuzzledCardStyle::Light => ['ink' => self::INK, 'muted' => self::MUTED, 'year' => self::CORAL, 'panelInk' => self::INK, 'panelMuted' => self::MUTED],
            PuzzledCardStyle::Colour => ['ink' => self::WHITE, 'muted' => self::WHITE, 'year' => self::WHITE, 'panelInk' => self::INK, 'panelMuted' => self::MUTED],
            default => ['ink' => self::WHITE, 'muted' => self::WHITE, 'year' => self::WHITE, 'panelInk' => self::WHITE, 'panelMuted' => self::WHITE],
        };
    }

    /**
     * @param list<Imagick> $pictures
     * @param list<PuzzledCardText> $texts
     */
    private function drawStory(PuzzledCardFacts $facts, PuzzledCardStyle $style, string $locale, array $pictures, array &$texts): Imagick
    {
        $variant = PuzzledCardVariant::Story;
        $left = self::STORY_SIDE;
        $column = self::STORY_COLUMN;
        $palette = self::palette($style);
        $canvas = PuzzledCardBackdrop::draw($style, $variant, $pictures);

        // Measure every block first, then share the free height between them (the board's `space-between`)
        // 1. The name (two lines at the full size before it shrinks, shortened only at the smallest) and the title
        [$nameSize, $nameLines] = PuzzledCardFonts::fit($facts->name, PuzzledCardFonts::BOLD, 54.0, self::NAME_MIN_SIZE, $column, 2);
        $nameCut = str_ends_with((string) end($nameLines), '…') && str_ends_with(PuzzledCardFonts::normalize($facts->name), '…') === false;
        $nameLineHeight = $nameSize * 1.16;
        $titleSpacing = -4.9;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 140.0, $column, $titleSpacing);
        $headHeight = count($nameLines) * $nameLineHeight + 4 + $titleSize * 0.76;

        // 3. The identity row
        $disc = 238;
        $identityWidth = $column - $disc - 54;
        $identity = $this->identityLayout($facts, $locale, $identityWidth, 39.0, 69.0, 46.0);
        $identityHeight = max($disc, $identity['height']);

        // 4. The numbers' panel, 5. the footer
        $numbers = $this->numbersLayout($this->numbers($facts, $locale), $column - 44, 73.0, 35.0);
        $panelHeight = $numbers['numbers'] === [] ? 0.0 : $numbers['height'] + 2 * 54;
        $footerSize = 37.0;
        $footerHeight = $footerSize * 1.2;

        $available = PuzzledCardVariant::Story->height() - self::STORY_TOP - self::STORY_BOTTOM;
        $fixed = $headHeight + $identityHeight + $panelHeight + $footerHeight;
        $blocks = $panelHeight > 0 ? 4 : 3;
        $coversSpace = (int) floor($available - $fixed - $blocks * self::STORY_MIN_GAP);
        $covers = $this->storyCovers($facts, $locale, $pictures, $column, $coversSpace);
        $gap = ($available - $fixed - $covers['height']) / $blocks;

        $headTop = (float) self::STORY_TOP;
        $coversTop = $headTop + $headHeight + $gap;
        $identityTop = $coversTop + $covers['height'] + $gap;
        $panelTop = $identityTop + $identityHeight + $gap;
        $footerTop = PuzzledCardVariant::Story->height() - self::STORY_BOTTOM - $footerHeight;

        // From my puzzles: the veil darkens what is still too light for white ink - texts 4.5:1, the panel's more
        if ($style === PuzzledCardStyle::Covers) {
            $zones = [
                [$headTop, $headTop + $headHeight, 0.16],
                [$identityTop, $identityTop + $identityHeight, 0.16],
                [$footerTop, $footerTop + $footerHeight, 0.16],
            ];

            if ($panelHeight > 0) {
                $zones[] = [$panelTop, $panelTop + $panelHeight, 0.085];
            }

            if ($covers['plate']) {
                $zones[] = [$coversTop, $coversTop + $covers['height'], 0.16];
            }

            PuzzledCardBackdrop::whiteInk($canvas, $zones);
        }

        // Draw, top to bottom
        $y = $headTop;

        foreach ($nameLines as $index => $nameLine) {
            $texts[] = $this->line($canvas, $nameLine, PuzzledCardFonts::BOLD, $nameSize, $left, $y + ($nameLineHeight - $nameSize * 1.16) / 2, $column, 'left', $palette['ink'], cut: $nameCut && $index === count($nameLines) - 1);
            $y += $nameLineHeight;
        }

        $texts[] = $this->title($canvas, $titleSize, $titleSpacing, $left, $y + 4 - $titleSize * 0.2, $column, 'left', $palette['ink'], $palette['year']);

        $this->drawStoryCovers($canvas, $texts, $covers, $style, $left, $coversTop, $column);

        $this->drawIdentity($canvas, $texts, $facts, $style, $identity, $disc, $left, $identityTop, $identityHeight, $identityWidth);

        if ($panelHeight > 0) {
            $this->drawPanel($canvas, $style, $left, $panelTop, $column, $panelHeight, 43);
            $this->drawNumbers($canvas, $texts, $numbers, $left + 22, $panelTop + 54, $column - 44, $palette);
        }

        // A private player's code is already the name: it is not repeated
        $footer = $facts->name === $facts->code ? self::SITE : self::SITE . ' · ' . $facts->code;
        $texts[] = $this->line($canvas, $footer, PuzzledCardFonts::SEMIBOLD, $footerSize, $left, $footerTop, $column, 'center', $palette['muted']);

        return $canvas;
    }

    /**
     * The Story's covers block, measured: the jigsaw (full, short, no covers), one big piece (single) or the
     * community's podium under its plate
     *
     * @param list<Imagick> $pictures
     * @return array{height: float, image: null|Imagick, plate: bool, label: string, podium: list<Imagick>, pod: int}
     */
    private function storyCovers(PuzzledCardFacts $facts, string $locale, array $pictures, int $width, int $maxHeight): array
    {
        if ($facts->tier === PuzzledTier::Community && $pictures !== []) {
            $pod = (int) floor(($width - 2 * 32) / 3);
            $label = $this->translator->trans('puzzled.story.community.podium', locale: $locale);
            $plateHeight = 37.0 * 1.2 + 2 * 13;
            $raise = 43;
            $pod = (int) min($pod, $maxHeight - $plateHeight - 32 - $raise);
            $podium = [];

            foreach (array_slice($pictures, 0, 3) as $picture) {
                $square = self::cover($picture, $pod, $pod);
                self::roundCorners($square, 26);
                $podium[] = $square;
            }

            return ['height' => $plateHeight + 32 + $raise + $pod, 'image' => null, 'plate' => true, 'label' => $label, 'podium' => $podium, 'pod' => $pod];
        }

        if ($facts->tier === PuzzledTier::Single || count($pictures) === 1) {
            // The piece's box is its side + a tab (26 %) + the outline's margin
            $piece = $this->bigPiece($pictures[0] ?? null, (int) max(200, min(520, ($maxHeight - 24) / 1.26, ($width - 24) / 1.26)));

            return ['height' => (float) $piece->getImageHeight(), 'image' => $piece, 'plate' => false, 'label' => '', 'podium' => [], 'pod' => 0];
        }

        [$cols, $rows] = self::storyGrid(count($pictures));
        $cell = (int) max(100, min(floor($width / $cols), floor($maxHeight / $rows)));
        // As many covers as places: a 7th cover is left out rather than an empty 8th place drawn
        $mosaic = $this->jigsawMosaic(array_slice($pictures, 0, $cols * $rows), $cols, $rows, $cell, self::seedOf($facts->playerId));
        self::roundCorners($mosaic, 32);

        return ['height' => (float) $mosaic->getImageHeight(), 'image' => $mosaic, 'plate' => false, 'label' => '', 'podium' => [], 'pod' => 0];
    }

    /**
     * @param array{height: float, image: null|Imagick, plate: bool, label: string, podium: list<Imagick>, pod: int} $covers
     * @param list<PuzzledCardText> $texts
     */
    private function drawStoryCovers(Imagick $canvas, array &$texts, array $covers, PuzzledCardStyle $style, int $left, float $top, int $width): void
    {
        [$shadowColour, $shadowOpacity] = $style === PuzzledCardStyle::Light ? [self::INK, 0.35] : ['#000000', 0.45];

        if ($covers['image'] !== null) {
            $image = $covers['image'];
            self::compositeWithShadow($canvas, $image, (int) round($left + ($width - $image->getImageWidth()) / 2), (int) round($top), $shadowColour, $shadowOpacity, 26, 30);
            $image->clear();

            return;
        }

        // The community's puzzles of the year: a white plate, then the three covers, the middle one raised
        $texts[] = $this->pill($canvas, $covers['label'], PuzzledCardFonts::BOLD, 37.0, $left, $top, $width, $style === PuzzledCardStyle::Light);
        $pod = $covers['pod'];
        $gap = ($width - 3 * $pod) / 2;
        $podTop = $top + 37.0 * 1.2 + 2 * 13 + 32 + 43;

        foreach ($covers['podium'] as $index => $square) {
            $x = (int) round($left + $index * ($pod + $gap));
            $y = (int) round($podTop - ($index === 1 ? 43 : 0));
            self::compositeWithShadow($canvas, $square, $x, $y, $shadowColour, $shadowOpacity, 22, 26);
            $square->clear();
        }
    }

    /**
     * The og image: the covers on the left half; on the right the name, "Puzzled 2026", the identity row and the site,
     * vertically centred
     *
     * @param list<Imagick> $pictures
     * @param list<PuzzledCardText> $texts
     */
    private function drawOg(PuzzledCardFacts $facts, PuzzledCardStyle $style, string $locale, array $pictures, array &$texts): Imagick
    {
        $variant = PuzzledCardVariant::Og;
        $height = $variant->height();
        $palette = self::palette($style);
        $canvas = PuzzledCardBackdrop::draw($style, $variant, $pictures);

        $left = 624;
        $width = 1200 - 60 - $left;
        $nameSize = max(28.0, self::fitSize($facts->name, PuzzledCardFonts::BOLD, 41.0, $width));
        $titleSpacing = -2.9;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 82.0, $width, $titleSpacing);
        $disc = 132;
        $identityWidth = $width - $disc - 29;
        $identity = $this->identityLayout($facts, $locale, $identityWidth, 26.0, 41.0, 28.0);
        $identityHeight = max($disc, $identity['height']);
        $siteSize = 26.0;
        $gap = 24.0;
        $total = $nameSize * 1.16 + $gap + $titleSize * 0.76 + $gap + $identityHeight + $gap + $siteSize * 1.2;
        $top = max(40.0, ($height - $total) / 2);

        if ($style === PuzzledCardStyle::Covers) {
            PuzzledCardBackdrop::whiteInk($canvas, [[$top, $top + $total, 0.16]]);
        }

        $mosaic = $this->ogMosaic($facts, $pictures);
        [$shadowColour, $shadowOpacity] = $style === PuzzledCardStyle::Light ? [self::INK, 0.35] : ['#000000', 0.45];
        self::compositeWithShadow(
            $canvas,
            $mosaic,
            (int) round(48 + (504 - $mosaic->getImageWidth()) / 2),
            (int) round(($height - $mosaic->getImageHeight()) / 2),
            $shadowColour,
            $shadowOpacity,
            16,
            18,
        );
        $mosaic->clear();

        $y = $top;
        $texts[] = $this->line($canvas, $facts->name, PuzzledCardFonts::BOLD, $nameSize, $left, $y, $width, 'left', $palette['ink'], shortenable: true);
        $y += $nameSize * 1.16 + $gap;
        $texts[] = $this->title($canvas, $titleSize, $titleSpacing, $left, $y - $titleSize * 0.2, $width, 'left', $palette['ink'], $palette['year']);
        $y += $titleSize * 0.76 + $gap;
        $this->drawIdentity($canvas, $texts, $facts, $style, $identity, $disc, $left, $y, $identityHeight, $identityWidth);
        $y += $identityHeight + $gap;
        $texts[] = $this->line($canvas, self::SITE, PuzzledCardFonts::MEDIUM, $siteSize, $left, $y, $width, 'left', $palette['muted']);

        return $canvas;
    }

    /**
     * The personality's name as both cards lay it out - the Story's identity row and the og's - without drawing
     * anything: [size, lines] each (for the text checks of every personality in every locale)
     *
     * @return array{story: array{float, list<string>}, og: array{float, list<string>}}
     */
    public function personalityLayout(PuzzledCardFacts $facts, string $locale): array
    {
        $story = $this->identityLayout($facts, $locale, self::STORY_COLUMN - 238 - 54, 39.0, 69.0, 46.0);
        $og = $this->identityLayout($facts, $locale, 1200 - 60 - 624 - 132 - 29, 26.0, 41.0, 28.0);

        return [
            'story' => [$story['size'], $story['lines']],
            'og' => [$og['size'], $og['lines']],
        ];
    }

    private function tierLineKey(PuzzledTier $tier): string
    {
        return match ($tier) {
            PuzzledTier::Single => 'puzzled.card.single',
            PuzzledTier::Community => 'puzzled.card.community',
            default => 'puzzled.card.short',
        };
    }

    /**
     * The identity row's texts, fitted: a kicker ("My puzzle personality", the community's "Our community in 2026")
     * and the bold line (the personality's name, else the tier's kind line) - shrunk to fit two balanced lines
     *
     * @return array{kicker: null|array{float, string}, size: float, lines: list<string>, height: float}
     */
    private function identityLayout(PuzzledCardFacts $facts, string $locale, float $width, float $kickerSize, float $size, float $minSize): array
    {
        $kicker = null;
        $height = 0.0;
        $kickerText = match (true) {
            $facts->tier === PuzzledTier::Full && $facts->personality !== null => $this->translator->trans('puzzled.card.personality', locale: $locale),
            $facts->tier === PuzzledTier::Community => $this->translator->trans('puzzled.card.community_numbers', ['%year%' => $facts->year], locale: $locale),
            default => null,
        };

        if ($kickerText !== null) {
            [$fittedSize, $kickerLines] = PuzzledCardFonts::fit($kickerText, PuzzledCardFonts::MEDIUM, $kickerSize, $kickerSize * 0.75, $width, 1);
            $kicker = [$fittedSize, $kickerLines[0] ?? $kickerText];
            $height += $fittedSize * 1.2 + 4;
        }

        $text = $facts->tier === PuzzledTier::Full && $facts->personality !== null
            ? $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale)
            : $this->translator->trans($this->tierLineKey($facts->tier), locale: $locale);
        // One line when it takes little shrinking (Japanese has no spaces: two lines would split a word), else two
        // balanced lines
        $single = self::fitSize($text, PuzzledCardFonts::EXTRABOLD, $size, $width);
        [$fitted, $lines] = $single >= $size * self::ONE_LINE_SHRINK
            ? [$single, [PuzzledCardFonts::normalize($text)]]
            : PuzzledCardFonts::fit($text, PuzzledCardFonts::EXTRABOLD, $size, $minSize, $width, 2);

        return ['kicker' => $kicker, 'size' => $fitted, 'lines' => $lines, 'height' => $height + count($lines) * $fitted * 1.08 + $fitted * 0.12];
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{kicker: null|array{float, string}, size: float, lines: list<string>, height: float} $identity
     */
    private function drawIdentity(Imagick $canvas, array &$texts, PuzzledCardFacts $facts, PuzzledCardStyle $style, array $identity, int $disc, float $left, float $top, float $rowHeight, float $textWidth): void
    {
        $palette = self::palette($style);
        $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
        $this->drawDisc($canvas, $emblem, $left, $top + ($rowHeight - $disc) / 2, $disc);

        $x = $left + $disc + $disc * 0.227;
        $y = $top + ($rowHeight - $identity['height']) / 2;

        if ($identity['kicker'] !== null) {
            [$kickerSize, $kickerText] = $identity['kicker'];
            $texts[] = $this->line($canvas, $kickerText, PuzzledCardFonts::MEDIUM, $kickerSize, $x, $y, $textWidth, 'left', $palette['muted']);
            $y += $kickerSize * 1.2 + 4;
        }

        foreach ($identity['lines'] as $line) {
            $texts[] = $this->line($canvas, $line, PuzzledCardFonts::EXTRABOLD, $identity['size'], $x, $y, $textWidth, 'left', $palette['ink']);
            $y += $identity['size'] * 1.08;
        }
    }

    /**
     * The white disc of the identity row with a soft shadow: the personality icon (68 %), else the site's puzzle icon
     * in coral (56 %)
     */
    private function drawDisc(Imagick $canvas, null|string $iconFile, float $left, float $top, int $size): void
    {
        $disc = new Imagick();
        $disc->newImage($size, $size, new ImagickPixel('transparent'));
        $disc->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $disc->setImageFormat('png');
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel(self::WHITE));
        $draw->circle(($size - 1) / 2, ($size - 1) / 2, ($size - 1) / 2, 0.5);
        $disc->drawImage($draw);

        $icon = null;

        if ($iconFile !== null) {
            try {
                $icon = new Imagick($iconFile);
                $side = (int) round($size * 0.68);
                $icon->resizeImage($side, $side, Imagick::FILTER_LANCZOS, 1, true);
            } catch (\ImagickException $exception) {
                $this->logger->warning('A Puzzled personality icon could not be read', [
                    'file' => $iconFile,
                    'exception' => $exception,
                ]);
                $icon = null;
            }
        }

        $icon ??= self::puzzleIcon((int) round($size * 0.56), self::CORAL);
        $disc->compositeImage($icon, Imagick::COMPOSITE_OVER, (int) round(($size - $icon->getImageWidth()) / 2), (int) round(($size - $icon->getImageHeight()) / 2));
        $icon->clear();

        self::compositeWithShadow($canvas, $disc, (int) round($left), (int) round($top), self::INK, 0.28, $size * 0.07, $size * 0.07);
        $disc->clear();
    }

    /**
     * The site's puzzle icon (PUZZLE_ICON) stroked at $side px, its line 1.8 of 24 like the board's
     */
    public static function puzzleIcon(int $side, string $colour): Imagick
    {
        $icon = new Imagick();
        $icon->newImage($side, $side, new ImagickPixel('transparent'));
        $icon->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $icon->setImageFormat('png');

        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('transparent'));
        $draw->setFillOpacity(0);
        $draw->setStrokeColor(new ImagickPixel($colour));
        // In the icon's own units: scale() below scales the line too
        $draw->setStrokeWidth(1.8);
        $draw->setStrokeAntialias(true);
        $draw->setStrokeLineCap(Imagick::LINECAP_ROUND);
        $draw->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        $draw->scale($side / 24, $side / 24);
        self::traceSvgPath($draw, self::PUZZLE_ICON);
        $icon->drawImage($draw);

        return $icon;
    }

    /**
     * An SVG path of M, L, l, a and z commands (the Lucide icon's) into ImagickDraw path commands
     */
    private static function traceSvgPath(ImagickDraw $draw, string $path): void
    {
        preg_match_all('/([MLlaz])([^MLlaz]*)/', $path, $commands, PREG_SET_ORDER);
        $draw->pathStart();

        foreach ($commands as [, $command, $arguments]) {
            preg_match_all('/-?(?:\d+\.?\d*|\.\d+)/', $arguments, $found);
            $numbers = array_map(floatval(...), $found[0]);

            match ($command) {
                'M' => $draw->pathMoveToAbsolute($numbers[0] ?? 0.0, $numbers[1] ?? 0.0),
                'L' => $draw->pathLineToAbsolute($numbers[0] ?? 0.0, $numbers[1] ?? 0.0),
                'l' => $draw->pathLineToRelative($numbers[0] ?? 0.0, $numbers[1] ?? 0.0),
                'a' => self::arcs($draw, $numbers),
                default => $draw->pathClose(),
            };
        }

        $draw->pathFinish();
    }

    /**
     * Relative elliptic arcs, seven numbers each (the flags are single digits, so "0 1 1" may come as "011")
     *
     * @param list<float> $numbers
     */
    private static function arcs(ImagickDraw $draw, array $numbers): void
    {
        for ($at = 0; $at + 6 < count($numbers); $at += 7) {
            $draw->pathEllipticArcRelative($numbers[$at], $numbers[$at + 1], $numbers[$at + 2], $numbers[$at + 3] > 0, $numbers[$at + 4] > 0, $numbers[$at + 5], $numbers[$at + 6]);
        }
    }

    /**
     * The numbers' panel: Light a white card with a soft shadow, Colour plain white, Dark and Covers frosted glass
     * with a faint rim
     */
    private function drawPanel(Imagick $canvas, PuzzledCardStyle $style, float $left, float $top, float $width, float $height, int $radius): void
    {
        $panel = new Imagick();
        $panel->newImage((int) round($width), (int) round($height), new ImagickPixel('transparent'));
        $panel->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $panel->setImageFormat('png');
        $draw = new ImagickDraw();
        $fill = match ($style) {
            PuzzledCardStyle::Light, PuzzledCardStyle::Colour => 'rgba(255, 255, 255, 1)',
            PuzzledCardStyle::Dark => 'rgba(255, 255, 255, 0.07)',
            PuzzledCardStyle::Covers => 'rgba(255, 255, 255, 0.16)',
        };
        $draw->setFillColor(new ImagickPixel($fill));

        if ($style === PuzzledCardStyle::Dark || $style === PuzzledCardStyle::Covers) {
            $draw->setStrokeColor(new ImagickPixel('rgba(255, 255, 255, 0.2)'));
            $draw->setStrokeWidth(3);
        }

        $draw->roundRectangle(1.5, 1.5, $width - 2.5, $height - 2.5, $radius, $radius);
        $panel->drawImage($draw);

        if ($style === PuzzledCardStyle::Light) {
            self::compositeWithShadow($canvas, $panel, (int) round($left), (int) round($top), self::INK, 0.16, 22, 22);
        } else {
            $canvas->compositeImage($panel, Imagick::COMPOSITE_OVER, (int) round($left), (int) round($top));
        }

        $panel->clear();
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
     * The number row fitted: one figure size for the row (the widest decides), one label size for the row, each label
     * in up to two balanced lines (German and French labels are long)
     *
     * @param list<array{string, string}> $numbers
     * @return array{numbers: list<array{string, string}>, figureSize: float, labelSize: float, labels: list<list<string>>, height: float}
     */
    private function numbersLayout(array $numbers, float $width, float $figureMax, float $labelMax): array
    {
        if ($numbers === []) {
            return ['numbers' => [], 'figureSize' => $figureMax, 'labelSize' => $labelMax, 'labels' => [], 'height' => 0.0];
        }

        $columnWidth = $width / count($numbers) - 16;
        $figureSize = $figureMax;
        $labelSize = $labelMax;

        foreach ($numbers as [$figure, $label]) {
            $figureSize = min($figureSize, self::fitSize($figure, PuzzledCardFonts::BLACK, $figureMax, $columnWidth, -$figureMax * 0.03));
            $labelSize = min($labelSize, PuzzledCardFonts::fit($label, PuzzledCardFonts::REGULAR, $labelMax, $labelMax * 0.75, $columnWidth, 2)[0]);
        }

        $labels = array_map(
            static fn (array $number): array => PuzzledCardFonts::wrap($number[1], PuzzledCardFonts::REGULAR, $labelSize, $columnWidth, 2),
            $numbers,
        );
        $lines = max(array_map(count(...), $labels));

        return [
            'numbers' => $numbers,
            'figureSize' => $figureSize,
            'labelSize' => $labelSize,
            'labels' => $labels,
            'height' => $figureMax * 0.86 + 12 + $lines * $labelSize * 1.2,
        ];
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{numbers: list<array{string, string}>, figureSize: float, labelSize: float, labels: list<list<string>>, height: float} $layout
     * @param array{ink: string, muted: string, year: string, panelInk: string, panelMuted: string} $palette
     */
    private function drawNumbers(Imagick $canvas, array &$texts, array $layout, float $left, float $top, float $width, array $palette): void
    {
        if ($layout['numbers'] === []) {
            return;
        }

        $cell = $width / count($layout['numbers']);
        $columnWidth = $cell - 16;
        $figureSize = $layout['figureSize'];
        [$ascent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $figureSize);

        foreach ($layout['numbers'] as $index => [$figure]) {
            $x = $left + $index * $cell + 8;
            $texts[] = $this->line($canvas, $figure, PuzzledCardFonts::BLACK, $figureSize, $x, $top - ($ascent - $figureSize * 0.72), $columnWidth, 'center', $palette['panelInk'], letterSpacing: -$figureSize * 0.03);
            $y = $top + $figureSize * 0.86 + 12;

            foreach ($layout['labels'][$index] ?? [] as $labelLine) {
                $texts[] = $this->line($canvas, $labelLine, PuzzledCardFonts::REGULAR, $layout['labelSize'], $x, $y, $columnWidth, 'center', $palette['panelMuted']);
                $y += $layout['labelSize'] * 1.2;
            }
        }
    }

    /**
     * Draws one line of text in its ink and says what was drawn. Too wide: a name is shortened with an ellipsis (or
     * comes in already cut: $cut), any other text is drawn as it is (the checks fail on one that does not fit).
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
        string $ink,
        float $letterSpacing = 0.0,
        bool $shortenable = false,
        bool $cut = false,
    ): PuzzledCardText {
        $drawn = PuzzledCardFonts::normalize($text);
        $shortened = $cut;

        if ($shortenable) {
            $drawn = PuzzledCardFonts::ellipsize($drawn, $weight, $size, $maxWidth, $letterSpacing);
            $shortened = $shortened || $drawn !== PuzzledCardFonts::normalize($text);
        }

        $width = PuzzledCardFonts::width($drawn, $weight, $size, $letterSpacing);
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics($weight, $size);
        $x = match ($align) {
            'center' => $left + ($maxWidth - $width) / 2,
            default => $left,
        };

        PuzzledCardFonts::annotate($canvas, $drawn, $weight, $size, $ink, $x, $top + $ascent, $letterSpacing);

        return new PuzzledCardText($drawn, $weight, $size, $x, $top, $width, $ascent + $descent, $maxWidth, $ink, $shortened);
    }

    /**
     * "Puzzled 2026" in Rubik Black - the year in its own ink (Light: coral; the brand, a logotype)
     */
    private function title(Imagick $canvas, float $size, float $letterSpacing, float $left, float $top, float $maxWidth, string $align, string $ink, string $yearInk): PuzzledCardText
    {
        $width = PuzzledCardFonts::width(self::BRAND, PuzzledCardFonts::BLACK, $size, $letterSpacing);
        $year = (string) substr(self::BRAND, (int) strrpos(self::BRAND, ' ') + 1);
        $yearWidth = PuzzledCardFonts::width($year, PuzzledCardFonts::BLACK, $size, $letterSpacing);
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $size);
        $x = $align === 'center' ? $left + ($maxWidth - $width) / 2 : $left;

        PuzzledCardFonts::annotate($canvas, (string) substr(self::BRAND, 0, (int) strrpos(self::BRAND, ' ')), PuzzledCardFonts::BLACK, $size, $ink, $x, $top + $ascent, $letterSpacing);
        PuzzledCardFonts::annotate($canvas, $year, PuzzledCardFonts::BLACK, $size, $yearInk, $x + $width - $yearWidth, $top + $ascent, $letterSpacing);

        return new PuzzledCardText(self::BRAND, PuzzledCardFonts::BLACK, $size, $x, $top, $width, $ascent + $descent, $maxWidth, $ink, false);
    }

    /**
     * A label on its own white plate (navy ink, a soft shadow on Light), at the left of its column
     */
    private function pill(Imagick $canvas, string $text, string $weight, float $size, float $left, float $top, float $maxWidth, bool $shadow): PuzzledCardText
    {
        $padX = 32;
        $padY = 13;
        [$size, $lines] = PuzzledCardFonts::fit($text, $weight, $size, 24.0, $maxWidth - 2 * $padX, 1);
        $text = $lines[0] ?? $text;
        $width = PuzzledCardFonts::width($text, $weight, $size);
        $height = $size * 1.2 + 2 * $padY;

        $plate = new Imagick();
        $plate->newImage((int) ceil($width + 2 * $padX), (int) ceil($height), new ImagickPixel('transparent'));
        $plate->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $plate->setImageFormat('png');
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel(self::WHITE));
        $draw->roundRectangle(0, 0, $width + 2 * $padX - 1, $height - 1, $height / 2, $height / 2);
        $plate->drawImage($draw);

        if ($shadow) {
            self::compositeWithShadow($canvas, $plate, (int) round($left), (int) round($top), self::INK, 0.25, 10, 10);
        } else {
            $canvas->compositeImage($plate, Imagick::COMPOSITE_OVER, (int) round($left), (int) round($top));
        }

        $plate->clear();
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics($weight, $size);

        return $this->line($canvas, $text, $weight, $size, $left + $padX, $top + ($height - ($ascent + $descent)) / 2, $maxWidth - 2 * $padX, 'left', self::INK);
    }

    /**
     * The og's covers in a 504 px square: one to three pictures as the first one cut into 3 × 3 pieces, else a grid of
     * as many pieces as covers (ogGrid())
     *
     * @param list<Imagick> $pictures
     */
    private function ogMosaic(PuzzledCardFacts $facts, array $pictures): Imagick
    {
        $inner = 504;

        if (self::ogCutsOnePicture(count($pictures))) {
            $mosaic = $this->jigsawMosaic($pictures, 3, 3, intdiv($inner, 3), self::seedOf($facts->playerId), onePicture: true);
        } else {
            [$cols, $rows] = self::ogGrid(count($pictures));
            $cell = (int) floor(min($inner / $cols, 534 / $rows));
            $mosaic = $this->jigsawMosaic(array_slice($pictures, 0, $cols * $rows), $cols, $rows, $cell, self::seedOf($facts->playerId));
        }

        self::roundCorners($mosaic, 24);

        return $mosaic;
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
     * Cols × rows of the Story's mosaic for that many covers: never more places than covers - 5 covers show 4 (4 × 1),
     * 7 show 6 (3 × 2), 9 show 8; no covers: a 3 × 2 pattern of brand tints
     *
     * @return array{int, int}
     */
    public static function storyGrid(int $pictures): array
    {
        return match (true) {
            $pictures <= 0 => [3, 2],
            $pictures <= 4 => [$pictures, 1],
            $pictures === 5 => [4, 1],
            $pictures <= 7 => [3, 2],
            default => [4, 2],
        };
    }

    /**
     * The og's left half is a square: one to three covers would be a thin strip in it, so the first cover is cut
     * into 3 × 3 pieces instead
     */
    public static function ogCutsOnePicture(int $pictures): bool
    {
        return $pictures >= 1 && $pictures <= 3;
    }

    /**
     * Cols × rows of the og's mosaic for that many covers, never more places than covers (5 show 4, 7 and 8 show 6);
     * 1-3 covers: ogCutsOnePicture()
     *
     * @return array{int, int}
     */
    public static function ogGrid(int $pictures): array
    {
        return match (true) {
            $pictures <= 0 => [3, 3],
            $pictures <= 3 => [3, 3],
            $pictures <= 5 => [2, 2],
            $pictures <= 8 => [3, 2],
            default => [3, 3],
        };
    }

    /**
     * A cols × rows jigsaw of real pieces: every piece is cut out of ITS OWN picture along its JigsawGeometry outline,
     * tabs included - a tab shows the piece's own cover, never the neighbour's - the pieces put together, then the cut
     * lines stroked over the seams. A place without a picture is a brand-tint piece (filler()).
     *
     * @param list<Imagick> $pictures row by row; with $onePicture the first one is cut into all the pieces
     */
    public function jigsawMosaic(array $pictures, int $cols, int $rows, int $cell, int $seed, bool $onePicture = false): Imagick
    {
        $edges = $this->jigsawGeometry->edges($cols, $rows, $seed);
        // A tab reaches 0.75 × DEPTH (26 %) of the side out of its cell: the picture is sampled that far around it
        $margin = (int) ceil($cell * 0.2) + 2;
        $box = $cell + 2 * $margin;
        $scale = $cell / 100;

        $mosaic = new Imagick();
        $mosaic->newImage($cols * $cell, $rows * $cell, new ImagickPixel(self::WHITE));
        $mosaic->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $mosaic->setImageFormat('png');

        $whole = $onePicture && isset($pictures[0]) ? self::cover($pictures[0], $cols * $cell + 2 * $margin, $rows * $cell + 2 * $margin) : null;
        $fillers = 0;

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $index = $r * $cols + $c;

                if ($whole !== null) {
                    $fill = clone $whole;
                    $fill->cropImage($box, $box, $c * $cell, $r * $cell);
                    $fill->setImagePage(0, 0, 0, 0);
                } elseif (isset($pictures[$index])) {
                    $fill = self::cover($pictures[$index], $box, $box);
                } else {
                    $fill = self::filler($box, $fillers++);
                }

                $points = array_map(
                    static fn (array $point): array => [
                        'x' => ($point[0] - $c * 100) * $scale + $margin,
                        'y' => ($point[1] - $r * 100) * $scale + $margin,
                    ],
                    $this->jigsawGeometry->polygon($this->jigsawGeometry->cell($c, $r, $cols, $rows, $edges), 24),
                );

                $fill->setImageFormat('png');
                $fill->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
                $mask = new Imagick();
                $mask->newImage($box, $box, new ImagickPixel('transparent'));
                $draw = new ImagickDraw();
                $draw->setFillColor(new ImagickPixel('white'));
                $draw->polygon($points);
                $mask->drawImage($draw);
                $fill->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
                $mask->clear();

                $mosaic->compositeImage($fill, Imagick::COMPOSITE_OVER, $c * $cell - $margin, $r * $cell - $margin);
                $fill->clear();
            }
        }

        $whole?->clear();

        // White seams between pictures; navy ones (the illustration style) on a puzzle of tints only
        $tintsOnly = $whole === null && $pictures === [];
        $this->drawGridLines(
            $mosaic,
            $cols,
            $rows,
            $cell,
            $edges,
            max(2.0, $cell / 60),
            $tintsOnly ? 'rgba(43, 52, 69, 0.55)' : 'rgba(255, 255, 255, 0.92)',
        );

        return $mosaic;
    }

    /**
     * The covers that decode, at most $count, each shrunk right away to COVER_MAX_EDGE
     *
     * @param list<null|string> $coverBytes
     * @return list<Imagick>
     */
    private function pictures(PuzzledCardFacts $facts, array $coverBytes, int $count): array
    {
        $pictures = [];

        foreach ($facts->covers as $index => $path) {
            if (count($pictures) >= $count) {
                break;
            }

            $bytes = $coverBytes[$index] ?? null;

            if ($path === null || $bytes === null) {
                continue;
            }

            try {
                $native = $this->imageManager->decodeBinary($bytes)->core()->native();
                assert($native instanceof Imagick);
                $picture = clone $native;
                $native->clear();
                // Up to nine covers are held at once: each shrinks right away to the largest size a card draws it
                // at, so a huge original never costs its full decoded size per picture
                if ($picture->getImageWidth() > self::COVER_MAX_EDGE || $picture->getImageHeight() > self::COVER_MAX_EDGE) {
                    $picture->thumbnailImage(self::COVER_MAX_EDGE, self::COVER_MAX_EDGE, true);
                }

                // A few per cent off every edge: no clipped corner sticker or scanner's border in a piece's corner
                $insetX = (int) round($picture->getImageWidth() * self::COVER_INSET);
                $insetY = (int) round($picture->getImageHeight() * self::COVER_INSET);
                $picture->cropImage($picture->getImageWidth() - 2 * $insetX, $picture->getImageHeight() - 2 * $insetY, $insetX, $insetY);
                $picture->setImagePage(0, 0, 0, 0);
                $pictures[] = $picture;
            } catch (\Throwable $exception) {
                $this->logger->warning('A cover of a Puzzled card could not be decoded', [
                    'playerId' => $facts->playerId,
                    'path' => $path,
                    'exception' => $exception,
                ]);
            }
        }

        return $pictures;
    }

    /**
     * A piece of a card without covers: a two-stop tint of the brand, bold coral and indigo between pale ones
     * (FILLERS) - only ever drawn when there is no cover at all, never as one empty place among covers
     */
    private static function filler(int $box, int $index): Imagick
    {
        [$from, $to] = self::FILLERS[$index % count(self::FILLERS)];

        $fill = new Imagick();
        $fill->newPseudoImage($box, $box, 'gradient:' . $from . '-' . $to);
        $fill->setImageColorspace(Imagick::COLORSPACE_SRGB);

        return $fill;
    }

    /**
     * The jigsaw cut lines of a cols × rows grid (JigsawGeometry - the one source of piece shapes): one continuous
     * path per cut line, round joins
     *
     * @param array{h: array<int, array<int, int>>, v: array<int, array<int, int>>} $edges
     */
    private function drawGridLines(Imagick $image, int $cols, int $rows, float $cell, array $edges, float $strokeWidth, string $colour): void
    {
        if ($cols * $rows < 2) {
            return;
        }

        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('transparent'));
        $draw->setStrokeColor(new ImagickPixel($colour));
        $draw->setStrokeWidth($strokeWidth);
        $draw->setStrokeAntialias(true);
        $draw->setStrokeLineCap(Imagick::LINECAP_BUTT);
        $draw->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        self::tracePath($draw, $this->jigsawGeometry->gridLines($cols, $rows, $edges), $cell / 100, 0.0, 0.0);
        $image->drawImage($draw);
    }

    /**
     * One picture as one big piece (prototype `#pc`: tab top and right, blank bottom and left) - without a picture a
     * brand-tint piece
     */
    private function bigPiece(null|Imagick $picture, int $side): Imagick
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
        $fill->newImage($box, $box, new ImagickPixel('transparent'));

        if ($picture !== null) {
            $cover = self::cover($picture, $side + $depth, $side + $depth);
        } else {
            [$from, $to] = self::FILLERS[0];
            $cover = new Imagick();
            $cover->newPseudoImage($side + $depth, $side + $depth, 'gradient:' . $from . '-' . $to);
        }

        $fill->compositeImage($cover, Imagick::COMPOSITE_OVER, $margin, $margin);
        $cover->clear();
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
     * A soft shadow under a picture (CSS `box-shadow: 0 <dy> <blur> <colour>`)
     */
    private static function compositeWithShadow(Imagick $canvas, Imagick $image, int $x, int $y, string $colour, float $opacity, float $sigma, float $offsetY): void
    {
        $shadow = clone $image;
        $shadow->setImageBackgroundColor(new ImagickPixel($colour));
        $shadow->shadowImage((int) round($opacity * 100), $sigma, 0, 0);
        $page = $shadow->getImagePage();
        $canvas->compositeImage($shadow, Imagick::COMPOSITE_OVER, $x + (int) $page['x'], $y + (int) $page['y'] + (int) round($offsetY));
        $shadow->clear();

        $canvas->compositeImage($image, Imagick::COMPOSITE_OVER, $x, $y);
    }

    /**
     * @param list<Imagick> $pictures
     */
    private static function clearPictures(array $pictures): void
    {
        foreach ($pictures as $picture) {
            $picture->clear();
        }
    }

    /**
     * The jigsaw of a player's cards is their own: the cut lines follow from their id
     */
    private static function seedOf(string $playerId): int
    {
        return crc32($playerId) % 2147483646 + 1;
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
