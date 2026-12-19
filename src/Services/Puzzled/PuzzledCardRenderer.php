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
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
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
 * **Story** (1080×1920 JPEG): only background in Instagram's bars (SAFE_TOP / SAFE_BOTTOM); in the band between,
 * from the top: the name and "Puzzled 2026" (Light: the year in TEXT_CORAL), the covers, the identity row (a white disc with
 * the personality icon - or the site's puzzle icon in coral - next to a kicker and a bold line), the three numbers on a
 * panel with the footer under it. The covers take the height the other blocks leave at STORY_MIN_GAP (the grid that
 * fills that box and spans the column best, storyGrid(), its pieces up to 1.25:1, gridCells()); the gaps are equal,
 * at most STORY_MAX_GAP.
 *
 * **og** (1200×630 JPEG < OG_MAX_BYTES, a link preview): the covers in a box on the left (OG_COVERS_*), the name,
 * title, identity row (a small disc, OG_DISC: kickers and personality names one line) and the site in the wider
 * column on the right (OG_TEXT_LEFT), vertically centred.
 *
 * **The covers are a real jigsaw** (jigsawMosaic()): every piece is cut out of its own picture along its JigsawGeometry
 * outline, tabs included - a tab shows its piece's cover, never the neighbour's - and the cut lines are stroked over the
 * seams last. Every cover is a piece and no place is empty (storyGrid(): 5 covers as 3 + 2, one piece double-wide),
 * the grid spans the column exactly, the Story and the og show the same covers (one cover: one big piece; never scaled
 * up past its source on the og). A card without any cover is a pattern of tints (on Colour white, navy, indigo and
 * pink). The community card shows its puzzles of the year under a "Puzzles of the year" plate: three as a podium (the
 * middle one raised), two side by side. The cut lines follow from the player's id.
 *
 * **Tiers**: full (5+ solves: the personality's icon, "My puzzle personality" and its name, puzzles / pieces /
 * hours), short (2-4: the puzzle icon and a kind line), single (1: the one cover as ONE big piece), community (0:
 * "Our community in 2026" over "Part of a year of puzzling", the community's totals - nothing of the player but the
 * name and code). Hours are rounded (known times only, "≈N", in Japanese "約N"); under an hour minutes, none at all: puzzling days.
 *
 * **Texts** never leave their box: a name takes two lines before it shrinks (→ NAME_MIN_SIZE) and is shortened only
 * then, at a word boundary; the other lines shrink to fit two balanced lines (PuzzledCardFonts::fit(): no short word
 * at a line's end, kinsoku for Japanese). A private player's `#CODE` is the name and is not repeated in the footer.
 * Contrast: every line at 4.5:1 or more (Covers: every mesh colour is dark enough, PuzzledCardBackdrop::palette()); on
 * Colour's light top only large bold text (Bold+, ≥ LARGE_TEXT px) sits, at ≥ 3:1 (COLOUR_CONTRAST).
 */
readonly final class PuzzledCardRenderer
{
    /**
     * Bump when the cards are drawn differently: every card gets a new version (and URL) at once
     */
    public const int VERSION = 16;

    public const int STORY_MAX_BYTES = 1_500_000;
    public const int OG_MAX_BYTES = 300_000;
    // Covers come as 1200 px renditions (PuzzledCards::COVER_PRESET); an original still waiting for its upload is shrunk to this
    public const int COVER_MAX_EDGE = 1400;
    public const float MIN_CONTRAST = 4.5;
    /**
     * White on the Colour style's coral (PuzzledCardBackdrop::COLOUR_STOPS): large text's floor - only for Bold or
     * heavier at LARGE_TEXT px or more (name, title, bold line); every other text there keeps MIN_CONTRAST
     */
    public const float COLOUR_CONTRAST = 3.0;
    public const float LARGE_TEXT = 32.0;

    public const string BRAND = 'Puzzled 2026';
    public const string SITE = 'myspeedpuzzling.com';

    public const string CORAL = '#fe696a';
    // The brand coral as TEXT on Light (the year in the title): #fe696a reaches 2.8:1 on white, this one 4.2:1 and
    // ≥ 3.5:1 on the Story's (softened) lavender glow - the brand coral stays in the accents (the disc's puzzle icon)
    public const string TEXT_CORAL = '#df4049';
    public const string INDIGO = '#4e54c8';
    public const string NAVY = '#1b2033';
    public const string INK = '#2b3445';
    // The board's #6b7488 is 4.3:1 on Light's coral glow: a step darker keeps 4.5
    public const string MUTED = '#5d6679';
    public const string WHITE = '#ffffff';

    /**
     * Instagram's profile bar covers the top 250 px of a Story, its reply bar the bottom 340 px: only background there,
     * everything between (the band, 1330 px); the board's 8 % at the sides
     */
    public const int SAFE_TOP = 250;
    public const int SAFE_BOTTOM = 340;
    public const int STORY_SIDE = 86;
    private const int STORY_COLUMN = 1080 - 2 * self::STORY_SIDE;
    /** The gap between the Story's blocks: never less, and never more (the rest is shared above and below them) */
    private const int STORY_MIN_GAP = 60;
    private const int STORY_MAX_GAP = 90;
    /** The Story's identity texts end this far inside the column; the panel's figures start this far inside it */
    private const int TEXT_INSET = 24;
    private const int PANEL_INSET = 40;
    /** The og's smallest text */
    public const float OG_MIN_TEXT = 30.0;
    // The og: the covers in a box on the left (44 % of the width with its margin), the texts in the rest - wide enough
    // for every kicker and personality name on one line beside a small disc
    private const int OG_COVERS_LEFT = 40;
    private const int OG_COVERS_WIDTH = 470;
    private const int OG_COVERS_HEIGHT = 534;
    private const int OG_TEXT_LEFT = 560;
    private const int OG_DISC = 96;
    private const float OG_NAME_MIN = 34.0;
    // A bold line stays one line down to this size (then two lines)
    private const float OG_ONE_LINE_MIN = 34.0;
    /** Space between a name's last line and "Puzzled 2026" (glyph to glyph ≥ 20 px) */
    private const float NAME_TITLE_GAP = 14.0;
    /** The footer sits under the numbers' panel, as one group */
    private const int FOOTER_GAP = 26;
    private const int DISC = 190;
    /**
     * The Story's why line under the personality's name: [size, smallest size, lines] - one line while it fits at the
     * smallest size, the row then stays as tall as the disc (a taller row shrinks the covers: 7 covers need 434 px for
     * 4 + 3, a one-line-name card has 466 px without a why line)
     */
    private const array STORY_WHY = [36.0, 32.0, 2];
    /** The og's why line: OG_MIN_TEXT at the smallest */
    private const array OG_WHY = [32.0, self::OG_MIN_TEXT, 2];
    /** The space between the personality's name and its why line, and the why line's line height */
    private const float WHY_GAP = 6.0;
    private const float WHY_LINE = 1.15;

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

    /**
     * @var list<array{string, string}> The same pattern on the Colour style, whose coral would swallow coral pieces:
     * white, navy, indigo and a soft pink
     */
    private const array FILLERS_ON_COLOUR = [
        ['#ffffff', '#f1f2f8'],
        ['#2b3445', '#1b2033'],
        ['#6a70dc', '#4e54c8'],
        ['#ffe4ea', '#ffd0db'],
    ];
    /** The share of a cover's width and height left out on each side (a corner sticker, a scanner's edge) */
    private const float COVER_INSET = 0.04;
    // A jigsaw cell may be up to this much taller than wide, and CELL_FLAT wider than tall (gridCells())
    private const float CELL_STRETCH = 1.25;
    private const float CELL_FLAT = 1.5;
    private const int PODIUM_RAISE = 43;
    /** A label's white plate (pill()): its padding */
    private const int PILL_PAD_X = 32;
    private const int PILL_PAD_Y = 13;
    /** The community og's podium tiles (drawOgPodium()): three as a pyramid fill the covers' box's height */
    private const int OG_PODIUM_TILE = 205;
    /** A space-grouped figure's gap on the card (numbers()): two no-break spaces, wide enough to read in a thumbnail */
    private const string GROUP_GAP = "\u{00A0}\u{00A0}";
    /** A double-wide piece (wideCells()) at most this much wider than tall */
    private const float WIDE_PIECE = 2.1;
    /** The identity row's bold line stays on one line when that shrinks it at most to this share of its size */
    private const float ONE_LINE_SHRINK = 0.88;
    /**
     * With a why line under it the name stays one line down to 78 % (fr "Habitué des événements" at 51 px): two lines
     * of name and a why line made the row 50 px taller, and 7 covers fell from 4 + 3 to one strip
     */
    private const float ONE_LINE_SHRINK_WITH_WHY = 0.78;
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
     * The weight of the small texts on the background (kicker, the og's site): SemiBold on Colour, where white
     * reaches 3:1 only - large text's floor
     *
     * @return array{ink: string, muted: string, year: string, panelInk: string, panelMuted: string, small: string}
     */
    public static function palette(PuzzledCardStyle $style): array
    {
        return match ($style) {
            PuzzledCardStyle::Light => ['ink' => self::INK, 'muted' => self::MUTED, 'year' => self::TEXT_CORAL, 'panelInk' => self::INK, 'panelMuted' => self::MUTED, 'small' => PuzzledCardFonts::MEDIUM],
            PuzzledCardStyle::Colour => ['ink' => self::WHITE, 'muted' => self::WHITE, 'year' => self::WHITE, 'panelInk' => self::INK, 'panelMuted' => self::MUTED, 'small' => PuzzledCardFonts::SEMIBOLD],
            default => ['ink' => self::WHITE, 'muted' => self::WHITE, 'year' => self::WHITE, 'panelInk' => self::WHITE, 'panelMuted' => self::WHITE, 'small' => PuzzledCardFonts::MEDIUM],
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

        // Measure every block first, then fill the band: the covers take what the others leave at the smallest gap,
        // the gaps are equal (at most STORY_MAX_GAP, the rest shared above and below)
        // 1. The name (two lines at the full size before it shrinks, shortened only at the smallest) and the title
        $head = $this->headOf($facts, $locale);
        [$nameSize, $nameLines] = PuzzledCardFonts::fit($head, PuzzledCardFonts::BOLD, 54.0, self::NAME_MIN_SIZE, $column, 2);
        $nameCut = str_ends_with((string) end($nameLines), '…') && str_ends_with(PuzzledCardFonts::normalize($head), '…') === false;
        $nameLineHeight = $nameSize * 1.16;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 158.0, $column, -158.0 * 0.035);
        $titleSpacing = -$titleSize * 0.035;
        $headHeight = count($nameLines) * $nameLineHeight + self::NAME_TITLE_GAP + $titleSize * 0.76;

        // 3. The identity row
        $disc = self::DISC;
        $identityWidth = $column - $disc - self::discGap($disc) - self::TEXT_INSET;
        $identity = $this->identityLayout($facts, $locale, $identityWidth, 36.0, 64.0, 44.0, $palette['small'], why: self::STORY_WHY);
        $identityHeight = max($disc, $identity['height']);

        // 4. The numbers' panel with the footer under it
        $numbers = $this->numbersLayout($this->numbers($facts, $locale, drawn: true), $column - 2 * self::PANEL_INSET, 72.0, 33.0);
        $panelPadding = 40;
        $panelHeight = $numbers['numbers'] === [] ? 0.0 : $numbers['height'] + 2 * $panelPadding;
        $footerSize = 34.0;
        // The line's box with its descenders (a few px more than the line height)
        $footerHeight = $footerSize * 1.3;
        $bottomHeight = ($panelHeight > 0 ? $panelHeight + self::FOOTER_GAP : 0.0) + $footerHeight;

        // A few px off the band's edges: antialiasing and the grain stay out of the safe zones too
        $band = (float) ($variant->height() - self::SAFE_TOP - self::SAFE_BOTTOM - 2 * 6);
        $fixed = $headHeight + $identityHeight + $bottomHeight;
        $covers = $this->storyCovers($facts, $style, $locale, $pictures, $column, (int) floor($band - $fixed - 3 * self::STORY_MIN_GAP));
        $gap = min((float) self::STORY_MAX_GAP, ($band - $fixed - $covers['height']) / 3);
        $headTop = self::SAFE_TOP + 6 + ($band - $fixed - $covers['height'] - 3 * $gap) / 2;

        $coversTop = $headTop + $headHeight + $gap;
        $identityTop = $coversTop + $covers['height'] + $gap;
        $panelTop = $identityTop + $identityHeight + $gap;
        $footerTop = $panelTop + ($panelHeight > 0 ? $panelHeight + self::FOOTER_GAP : 0.0);

        // Draw, top to bottom
        $y = $headTop;

        foreach ($nameLines as $index => $nameLine) {
            $texts[] = $this->line($canvas, $nameLine, PuzzledCardFonts::BOLD, $nameSize, $left, $y, $column, 'left', $palette['ink'], cut: $nameCut && $index === count($nameLines) - 1);
            $y += $nameLineHeight;
        }

        $texts[] = $this->title($canvas, $titleSize, $titleSpacing, $left, $y + self::NAME_TITLE_GAP - $titleSize * 0.2, $column, 'left', $palette['ink'], $palette['year']);

        $this->drawStoryCovers($canvas, $texts, $covers, $style, $left, $coversTop, $column);

        $this->drawIdentity($canvas, $texts, $facts, $style, $identity, $disc, $left, $identityTop, $identityHeight, $identityWidth);

        if ($panelHeight > 0) {
            $this->drawPanel($canvas, $style, $left, $panelTop, $column, $panelHeight, 43);
            $this->drawNumbers($canvas, $texts, $numbers, $left + self::PANEL_INSET, $panelTop + $panelPadding, $column - 2 * self::PANEL_INSET, $palette);
        }

        $texts[] = $this->line($canvas, self::siteLine($facts) ?? self::SITE . ' · ' . $facts->code, PuzzledCardFonts::SEMIBOLD, $footerSize, $left, $footerTop, $column, 'center', $palette['muted']);

        return $canvas;
    }

    /**
     * The Story's covers block, measured: the jigsaw (full, short, no covers), one big piece (single) or the
     * community's podium under its plate
     *
     * @param list<Imagick> $pictures
     * @return array{height: float, image: null|Imagick, centred: bool, plate: bool, label: string, podium: list<Imagick>, pod: int}
     */
    private function storyCovers(PuzzledCardFacts $facts, PuzzledCardStyle $style, string $locale, array $pictures, int $width, int $maxHeight): array
    {
        if ($facts->tier === PuzzledTier::Community && $pictures !== []) {
            $pod = (int) floor(($width - 2 * 24) / 3);
            $label = $this->translator->trans('puzzled.story.community.podium', locale: $locale);
            $plateHeight = 37.0 * 1.2 + 2 * 13;
            // Three: the middle one raised; one or two side by side at the same height, centred
            $raise = count($pictures) >= 3 ? self::PODIUM_RAISE : 0;
            $pod = (int) min($pod, $maxHeight - $plateHeight - 32 - $raise);
            $podium = [];

            foreach (array_slice($pictures, 0, 3) as $picture) {
                $square = self::cover($picture, $pod, $pod);
                self::roundCorners($square, 26);
                $podium[] = $square;
            }

            return ['height' => $plateHeight + 32 + $raise + $pod, 'image' => null, 'centred' => true, 'plate' => true, 'label' => $label, 'podium' => $podium, 'pod' => $pod];
        }

        if ($facts->tier === PuzzledTier::Single || count($pictures) === 1) {
            // The piece's box is its side + a tab (26 %) + the outline's margin
            $piece = $this->bigPiece($pictures[0] ?? null, (int) max(200, min(($maxHeight - 24) / 1.26, ($width - 24) / 1.26)));

            return ['height' => (float) $piece->getImageHeight(), 'image' => $piece, 'centred' => true, 'plate' => false, 'label' => '', 'podium' => [], 'pod' => 0];
        }

        [$cols, $rows] = self::storyGrid(count($pictures), $width, $maxHeight);
        [$cellWidth, $cellHeight] = self::gridCells($cols, $rows, $width, $maxHeight);
        // Every cover a piece (5 as 3 + 2: one double-wide piece)
        $mosaic = $this->jigsawMosaic($pictures, $cols, $rows, max(100.0, $cellWidth), self::seedOf($facts->playerId), cellHeight: max(80.0, $cellHeight), wide: self::wideCells(count($pictures), $cols, $rows), fillers: self::fillersFor($style));
        self::roundCorners($mosaic, 32);

        // A grid narrower than the column lines up with the texts on the left
        return ['height' => (float) $mosaic->getImageHeight(), 'image' => $mosaic, 'centred' => false, 'plate' => false, 'label' => '', 'podium' => [], 'pod' => 0];
    }

    /**
     * @param array{height: float, image: null|Imagick, centred: bool, plate: bool, label: string, podium: list<Imagick>, pod: int} $covers
     * @param list<PuzzledCardText> $texts
     */
    private function drawStoryCovers(Imagick $canvas, array &$texts, array $covers, PuzzledCardStyle $style, int $left, float $top, int $width): void
    {
        [$shadowColour, $shadowOpacity] = $style === PuzzledCardStyle::Light ? [self::INK, 0.35] : ['#000000', 0.45];

        if ($covers['image'] !== null) {
            $image = $covers['image'];
            $x = $covers['centred'] ? $left + ($width - $image->getImageWidth()) / 2 : $left;
            self::compositeWithShadow($canvas, $image, (int) round($x), (int) round($top), $shadowColour, $shadowOpacity, 26, 30);
            $image->clear();

            return;
        }

        // The community's puzzles of the year: a white plate, then the three covers, the middle one raised (one or two:
        // centred side by side, the same height)
        $texts[] = $this->pill($canvas, $covers['label'], PuzzledCardFonts::BOLD, 37.0, $left, $top, $width, $style === PuzzledCardStyle::Light);
        $pod = $covers['pod'];
        $count = count($covers['podium']);
        $three = $count >= 3;
        $gap = $three ? ($width - 3 * $pod) / 2 : 48.0;
        $start = $three ? $left : $left + ($width - $count * $pod - ($count - 1) * $gap) / 2;
        $podTop = $top + 37.0 * 1.2 + 2 * 13 + 32 + ($three ? self::PODIUM_RAISE : 0);

        foreach ($covers['podium'] as $index => $square) {
            $x = (int) round($start + $index * ($pod + $gap));
            $y = (int) round($podTop - ($three && $index === 1 ? self::PODIUM_RAISE : 0));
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

        $left = self::OG_TEXT_LEFT;
        $width = 1200 - 60 - $left;
        // Every og text at OG_MIN_TEXT px or more: the name takes the whole column in two lines before it shrinks to
        // OG_NAME_MIN (bold over LARGE_TEXT: large text on every style), and is shortened only then; the kicker and a
        // personality's name one line (the column is wide enough in every locale), a tier's line two
        $head = $this->headOf($facts, $locale);
        [$nameSize, $nameLines] = PuzzledCardFonts::fit($head, PuzzledCardFonts::BOLD, 41.0, self::OG_NAME_MIN, $width, 2);
        $nameCut = str_ends_with((string) end($nameLines), '…') && str_ends_with(PuzzledCardFonts::normalize($head), '…') === false;
        $nameLineHeight = $nameSize * 1.16;
        $titleSpacing = -2.9;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 82.0, $width, $titleSpacing);
        $disc = self::OG_DISC;
        $identityWidth = $width - $disc - self::discGap($disc);
        $identity = $this->identityLayout($facts, $locale, $identityWidth, self::OG_MIN_TEXT, 41.0, self::LARGE_TEXT, $palette['small'], self::OG_MIN_TEXT, 2, 2, self::OG_ONE_LINE_MIN, self::OG_WHY);
        $identityHeight = max($disc, $identity['height']);
        $siteSize = self::OG_MIN_TEXT;
        $gap = 22.0;
        $nameGap = $gap + self::NAME_TITLE_GAP;
        $total = count($nameLines) * $nameLineHeight + $nameGap + $titleSize * 0.76 + $gap + $identityHeight + $gap + $siteSize * 1.2;
        $top = max(24.0, ($height - $total) / 2);

        [$shadowColour, $shadowOpacity] = $style === PuzzledCardStyle::Light ? [self::INK, 0.35] : ['#000000', 0.45];

        if ($facts->tier === PuzzledTier::Community && $pictures !== []) {
            // The community's puzzles of the year: its own plate + tiles, never the players' jigsaw strip
            $this->drawOgPodium($canvas, $texts, $style, $locale, $pictures, (float) $height);
        } else {
            $mosaic = $this->ogMosaic($facts, $style, $pictures);
            self::compositeWithShadow(
                $canvas,
                $mosaic,
                (int) round(self::OG_COVERS_LEFT + (self::OG_COVERS_WIDTH - $mosaic->getImageWidth()) / 2),
                (int) round(($height - $mosaic->getImageHeight()) / 2),
                $shadowColour,
                $shadowOpacity,
                16,
                18,
            );
            $mosaic->clear();
        }

        $y = $top;

        foreach ($nameLines as $index => $nameLine) {
            $texts[] = $this->line($canvas, $nameLine, PuzzledCardFonts::BOLD, $nameSize, $left, $y, $width, 'left', $palette['ink'], cut: $nameCut && $index === count($nameLines) - 1);
            $y += $nameLineHeight;
        }

        $y += $nameGap;
        $texts[] = $this->title($canvas, $titleSize, $titleSpacing, $left, $y - $titleSize * 0.2, $width, 'left', $palette['ink'], $palette['year']);
        $y += $titleSize * 0.76 + $gap;
        $this->drawIdentity($canvas, $texts, $facts, $style, $identity, $disc, $left, $y, $identityHeight, $identityWidth);
        $y += $identityHeight + $gap;
        $texts[] = $this->line($canvas, self::siteLine($facts) ?? self::SITE, $palette['small'], $siteSize, $left, $y, $width, 'left', $palette['muted']);

        return $canvas;
    }

    /**
     * The community og's puzzles of the year (Jan 2026-12-19, the blind review: the jigsaw strip of three wide covers
     * was too thin to read): in the covers' box, the "Puzzles of the year" plate over square tiles with gaps - three
     * as a pyramid (the first on top, the next two under it), one or two side by side - the block centred both ways
     *
     * @param list<Imagick> $pictures
     * @param list<PuzzledCardText> $texts
     */
    private function drawOgPodium(Imagick $canvas, array &$texts, PuzzledCardStyle $style, string $locale, array $pictures, float $height): void
    {
        [$shadowColour, $shadowOpacity] = $style === PuzzledCardStyle::Light ? [self::INK, 0.35] : ['#000000', 0.45];
        $label = $this->translator->trans('puzzled.story.community.podium', locale: $locale);
        $labelSize = self::OG_MIN_TEXT;
        [$fitted, $lines] = PuzzledCardFonts::fit($label, PuzzledCardFonts::BOLD, $labelSize, 24.0, self::OG_COVERS_WIDTH - 2 * self::PILL_PAD_X, 1);
        $plateWidth = PuzzledCardFonts::width($lines[0] ?? $label, PuzzledCardFonts::BOLD, $fitted) + 2 * self::PILL_PAD_X;
        $plateHeight = $fitted * 1.2 + 2 * self::PILL_PAD_Y;

        $tiles = array_slice($pictures, 0, 3);
        $count = count($tiles);
        $gap = 16;
        $plateGap = 22;
        // Three: a pyramid two tiles high; one or two: a row a little larger
        $side = $count === 3 ? self::OG_PODIUM_TILE : self::OG_PODIUM_TILE + 40;
        $rows = $count === 3 ? 2 : 1;
        $blockHeight = $plateHeight + $plateGap + $rows * $side + ($rows - 1) * $gap;
        $top = ($height - $blockHeight) / 2;
        $centre = self::OG_COVERS_LEFT + self::OG_COVERS_WIDTH / 2;

        $texts[] = $this->pill($canvas, $label, PuzzledCardFonts::BOLD, $labelSize, $centre - $plateWidth / 2, $top, $plateWidth + 1, $style === PuzzledCardStyle::Light);

        $tilesTop = $top + $plateHeight + $plateGap;
        $places = match ($count) {
            3 => [[$centre - $side / 2, $tilesTop], [$centre - $side - $gap / 2, $tilesTop + $side + $gap], [$centre + $gap / 2, $tilesTop + $side + $gap]],
            2 => [[$centre - $side - $gap / 2, $tilesTop], [$centre + $gap / 2, $tilesTop]],
            default => [[$centre - $side / 2, $tilesTop]],
        };

        foreach ($tiles as $index => $picture) {
            $square = self::cover($picture, $side, $side);
            self::roundCorners($square, 22);
            [$x, $y] = $places[$index];
            self::compositeWithShadow($canvas, $square, (int) round($x), (int) round($y), $shadowColour, $shadowOpacity, 16, 18);
            $square->clear();
        }
    }

    /**
     * The card's top line: the owner's name, on the community's card (nobody's) "Puzzlers around the world"
     */
    public function headOf(PuzzledCardFacts $facts, string $locale): string
    {
        return $facts->isCommunity() ? $this->translator->trans('puzzled.card.community_head', locale: $locale) : $facts->name;
    }

    /**
     * The player's own address (docs/features/profile-link.md), null for a code the short link does not take. Where the
     * code already stands in place of the name (a private player) it is not repeated: the site alone
     */
    public static function siteLine(PuzzledCardFacts $facts): null|string
    {
        if ($facts->isCommunity()) {
            return self::SITE;
        }

        return $facts->name === $facts->code ? self::SITE : ProfileLinkUrl::drawn(ltrim($facts->code, '#'));
    }

    /**
     * The personality's name as both cards lay it out - the Story's identity row and the og's - and the why line
     * under it on each, without drawing anything: [size, lines] each (for the text checks of every personality in
     * every locale); the why lines are null without a personality
     *
     * @return array{story: array{float, list<string>}, og: array{float, list<string>}, storyWhy: null|array{float, list<string>}, ogWhy: null|array{float, list<string>}}
     */
    public function personalityLayout(PuzzledCardFacts $facts, string $locale): array
    {
        $story = $this->identityLayout($facts, $locale, self::STORY_COLUMN - self::DISC - self::discGap(self::DISC) - self::TEXT_INSET, 36.0, 64.0, 44.0, PuzzledCardFonts::SEMIBOLD, why: self::STORY_WHY);
        $og = $this->identityLayout($facts, $locale, 1200 - 60 - self::OG_TEXT_LEFT - self::OG_DISC - self::discGap(self::OG_DISC), self::OG_MIN_TEXT, 41.0, self::LARGE_TEXT, PuzzledCardFonts::SEMIBOLD, self::OG_MIN_TEXT, 2, 2, self::OG_ONE_LINE_MIN, self::OG_WHY);

        return [
            'story' => [$story['size'], $story['lines']],
            'og' => [$og['size'], $og['lines']],
            'storyWhy' => $story['why'] === null ? null : [$story['why'][0], $story['why'][1]],
            'ogWhy' => $og['why'] === null ? null : [$og['why'][0], $og['why'][1]],
        ];
    }

    /**
     * Why this personality, written for whoever sees the card (never "you"): the owner's own number for the habit that
     * won ("12 of 40 puzzles at events", puzzled.card.reason.*), else - no count above 0 - the personality's line
     * (puzzled.card.line.*). Null without a personality (only the full tier has one).
     */
    public function why(PuzzledCardFacts $facts, string $locale): null|string
    {
        if ($facts->tier !== PuzzledTier::Full || $facts->personality === null) {
            return null;
        }

        $key = $facts->personality->value;
        $reason = $facts->personalityReason;

        if ($reason === null || $reason->count <= 0) {
            return $this->translator->trans('puzzled.card.line.' . $key, locale: $locale);
        }

        $format = new NumberFormatter($locale, NumberFormatter::DECIMAL);

        return $this->translator->trans('puzzled.card.reason.' . $key, [
            // %count% picks the plural form, %number% and %total% are drawn as the panel draws its figures
            '%count%' => $reason->count,
            '%number%' => (string) $format->format($reason->count),
            '%total%' => (string) $format->format($reason->of),
            '%percent%' => $reason->percent(),
        ], locale: $locale);
    }

    /**
     * The space between the identity row's disc and its texts (the board's 5 % against a 22 % disc)
     */
    private static function discGap(int $disc): int
    {
        return (int) round($disc * 0.232);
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
     * The identity row's texts, fitted: a kicker ("My puzzle personality", the community's "Our community in 2026"),
     * the bold line (the personality's name, else the tier's kind line) - shrunk to fit two balanced lines - and, with
     * $why ([size, smallest size, lines]), the personality's why line under the name in the kicker's weight
     *
     * @param null|array{float, float, int} $why
     * @return array{kicker: null|array{float, list<string>, string}, size: float, lines: list<string>, why: null|array{float, list<string>, string}, height: float}
     */
    private function identityLayout(PuzzledCardFacts $facts, string $locale, float $width, float $kickerSize, float $size, float $minSize, string $kickerWeight = PuzzledCardFonts::MEDIUM, null|float $kickerMin = null, int $kickerLines = 1, int $boldLines = 2, null|float $oneLineMin = null, null|array $why = null): array
    {
        $kicker = null;
        $height = 0.0;
        $kickerText = match (true) {
            $facts->tier === PuzzledTier::Full && $facts->personality !== null => $this->translator->trans('puzzled.card.personality', locale: $locale),
            $facts->tier === PuzzledTier::Community => $this->translator->trans('puzzled.card.community_numbers', ['%year%' => $facts->year], locale: $locale),
            default => null,
        };

        if ($kickerText !== null) {
            [$fittedSize, $lines] = PuzzledCardFonts::fit($kickerText, $kickerWeight, $kickerSize, $kickerMin ?? $kickerSize * 0.75, $width, $kickerLines);
            $kicker = [$fittedSize, $lines, $kickerWeight];
            $height += count($lines) * $fittedSize * 1.2 + 4;
        }

        $text = $facts->tier === PuzzledTier::Full && $facts->personality !== null
            ? $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale)
            : $this->translator->trans($this->tierLineKey($facts->tier), locale: $locale);
        // One line when it takes little shrinking (Japanese has no spaces: two lines would split a word), else
        // two balanced lines
        $single = self::fitSize($text, PuzzledCardFonts::EXTRABOLD, $size, $width);
        [$fitted, $lines] = $single >= ($oneLineMin ?? $size * ($why !== null && $facts->tier === PuzzledTier::Full ? self::ONE_LINE_SHRINK_WITH_WHY : self::ONE_LINE_SHRINK))
            ? [$single, [PuzzledCardFonts::normalize($text)]]
            : PuzzledCardFonts::fit($text, PuzzledCardFonts::EXTRABOLD, $size, $minSize, $width, $boldLines);

        $height += count($lines) * $fitted * 1.08 + $fitted * 0.12;
        $whyText = $why === null ? null : $this->why($facts, $locale);
        $whyLayout = null;

        if ($why !== null && $whyText !== null) {
            // One line while it fits at the smallest size: the row stays low, and a text without spaces (Japanese) is
            // never broken between two characters (a number from its counter, a word in half)
            // (measured size by size: widths are not linear in the size, an estimate can land a pixel under the floor)
            $single = 0.0;

            for ($try = $why[0]; $try >= $why[1]; $try--) {
                if (PuzzledCardFonts::width($whyText, $kickerWeight, $try) <= $width) {
                    $single = $try;

                    break;
                }
            }

            [$whySize, $whyLines] = $single >= $why[1]
                ? [$single, [PuzzledCardFonts::normalize($whyText)]]
                : PuzzledCardFonts::fit($whyText, $kickerWeight, $why[0], $why[1], $width, $why[2]);
            $whyLayout = [$whySize, $whyLines, $kickerWeight];
            $height += self::WHY_GAP + count($whyLines) * $whySize * self::WHY_LINE;
        }

        return ['kicker' => $kicker, 'size' => $fitted, 'lines' => $lines, 'why' => $whyLayout, 'height' => $height];
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{kicker: null|array{float, list<string>, string}, size: float, lines: list<string>, why: null|array{float, list<string>, string}, height: float} $identity
     */
    private function drawIdentity(Imagick $canvas, array &$texts, PuzzledCardFacts $facts, PuzzledCardStyle $style, array $identity, int $disc, float $left, float $top, float $rowHeight, float $textWidth): void
    {
        $palette = self::palette($style);
        $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
        $this->drawDisc($canvas, $emblem, $left, $top + ($rowHeight - $disc) / 2, $disc);

        $x = $left + $disc + self::discGap($disc);
        $y = $top + ($rowHeight - $identity['height']) / 2;

        if ($identity['kicker'] !== null) {
            [$kickerSize, $kickerLines, $kickerWeight] = $identity['kicker'];

            foreach ($kickerLines as $kickerLine) {
                $texts[] = $this->line($canvas, $kickerLine, $kickerWeight, $kickerSize, $x, $y, $textWidth, 'left', $palette['muted']);
                $y += $kickerSize * 1.2;
            }

            $y += 4;
        }

        foreach ($identity['lines'] as $line) {
            $texts[] = $this->line($canvas, $line, PuzzledCardFonts::EXTRABOLD, $identity['size'], $x, $y, $textWidth, 'left', $palette['ink']);
            $y += $identity['size'] * 1.08;
        }

        if ($identity['why'] !== null) {
            [$whySize, $whyLines, $whyWeight] = $identity['why'];
            $y += $identity['size'] * 0.12 + self::WHY_GAP;

            foreach ($whyLines as $whyLine) {
                $texts[] = $this->line($canvas, $whyLine, $whyWeight, $whySize, $x, $y, $textWidth, 'left', $palette['ink']);
                $y += $whySize * self::WHY_LINE;
            }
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
            // Over the mesh (PuzzledCardBackdrop::MESH_MAX_LUMINANCE) its white figures keep 4.5:1
            PuzzledCardStyle::Covers => 'rgba(255, 255, 255, 0.1)',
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
     * What the card says, as text - the share step's preview reads it out (its alt): the bold line (the personality's
     * name, else the tier's kind line) and the numbers, a figure and its label each ("120 puzzles, 64,000 pieces, 300
     * hours on the clock" - the card's "≈" left out: the alt reads plainly)
     *
     * @return array{line: string, numbers: string}
     */
    public function describe(PuzzledCardFacts $facts, string $locale): array
    {
        $line = $facts->tier === PuzzledTier::Full && $facts->personality !== null
            ? $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale)
            : $this->translator->trans($this->tierLineKey($facts->tier), locale: $locale);
        $why = $this->why($facts, $locale);

        if ($why !== null) {
            $line .= (str_starts_with($locale, 'ja') ? '。' : '. ') . $why;
        }

        $numbers = array_map(static fn (array $number): string => $number[0] . ' ' . $number[1], $this->numbers($facts, $locale, about: false));

        return ['line' => $line, 'numbers' => implode(str_starts_with($locale, 'ja') ? '、' : ', ', $numbers)];
    }

    /**
     * The three big numbers of the card, each a figure and its label
     *
     * @return list<array{string, string}>
     */
    private function numbers(PuzzledCardFacts $facts, string $locale, bool $about = true, bool $drawn = false): array
    {
        $format = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        // Drawn in a heavy weight a space-grouped figure ("351 708", cs/fr/…) closes up at thumbnail size: there the
        // group gap is two no-break spaces (≈ 0.37 em, about half a digit) - the alt text keeps the locale's own
        $figure = static fn (int $number): string => $drawn
            ? (string) preg_replace('/(?<=\d)[\x{0020}\x{00A0}\x{202F}\x{2009}](?=\d)/u', self::GROUP_GAP, (string) $format->format($number))
            : (string) $format->format($number);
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

        $approximately = fn (int $number): string => $about ? $this->translator->trans('puzzled.card.about', ['%figure%' => $figure($number)], locale: $locale) : $figure($number);

        if ($facts->seconds >= 3600) {
            $hours = (int) round($facts->seconds / 3600);
            $numbers[] = [$approximately($hours), $label('puzzled.card.hours', $hours)];
        } elseif ($facts->seconds > 0) {
            $minutes = max(1, (int) round($facts->seconds / 60));
            $numbers[] = [$approximately($minutes), $label('puzzled.card.minutes', $minutes)];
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

        $columnWidth = $width / count($numbers) - 24;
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
     * @param array{ink: string, muted: string, year: string, panelInk: string, panelMuted: string, small: string} $palette
     */
    private function drawNumbers(Imagick $canvas, array &$texts, array $layout, float $left, float $top, float $width, array $palette): void
    {
        if ($layout['numbers'] === []) {
            return;
        }

        $cell = $width / count($layout['numbers']);
        $columnWidth = $cell - 24;
        $figureSize = $layout['figureSize'];
        [$ascent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $figureSize);

        foreach ($layout['numbers'] as $index => [$figure]) {
            $x = $left + $index * $cell + 12;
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
        $padX = self::PILL_PAD_X;
        $padY = self::PILL_PAD_Y;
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
     * The og's covers in its OG_COVERS_WIDTH × OG_COVERS_HEIGHT box, as many as the Story shows: one cover as one big piece, else the grid that
     * fills the box best (storyGrid()) - never larger than the pictures are (no cover scaled up past its source)
     *
     * @param list<Imagick> $pictures
     */
    private function ogMosaic(PuzzledCardFacts $facts, PuzzledCardStyle $style, array $pictures): Imagick
    {
        [$boxWidth, $boxHeight] = [self::OG_COVERS_WIDTH, self::OG_COVERS_HEIGHT];
        $smallest = PHP_INT_MAX;

        foreach ($pictures as $picture) {
            $smallest = min($smallest, $picture->getImageWidth(), $picture->getImageHeight());
        }

        if (count($pictures) === 1) {
            // The piece with its tab is 1.26 × its side
            $side = (int) floor(min(($boxWidth - 24) / 1.26, ($boxHeight - 24) / 1.26, $smallest / 1.26));

            return $this->bigPiece($pictures[0], $side);
        }

        // Chosen as for a square: two or three covers lie in a row, never a thin column
        [$cols, $rows] = self::storyGrid(count($pictures), $boxWidth, $boxWidth);
        [$cellWidth, $cellHeight] = self::gridCells($cols, $rows, $boxWidth, $boxHeight);

        if ($pictures !== []) {
            // A piece samples its picture 0.2 × the cell around it (jigsawMosaic()): never scaled up past its source
            $limit = floor(($smallest - 4) / 1.4);
            $shrink = min(1.0, $limit / max($cellWidth, $cellHeight));
            [$cellWidth, $cellHeight] = [$cellWidth * $shrink, $cellHeight * $shrink];
        }

        // Every cover the Story shows (the same count: 5 as 3 + 2)
        $mosaic = $this->jigsawMosaic($pictures, $cols, $rows, $cellWidth, self::seedOf($facts->playerId), cellHeight: $cellHeight, wide: self::wideCells(count($pictures), $cols, $rows), fillers: self::fillersFor($style));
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
     * Cols × rows of a mosaic for that many covers in a box - EVERY cover shown (up to MAX_COVERS), never an empty
     * place: as many places as covers, or one more with the bottom row's first piece double-wide (wideCells(), no
     * flatter than WIDE_PIECE: 5 as 3 + 2 on the og, 7 as 4 + 3); at most 6 × 3, or every cover in one row. Of those the grid whose pieces
     * (gridCells(): as wide as the column allows, up to 1.5:1) cover most of the box AND span most of its width
     * (squared - a grid half the column wide loses). No covers: a 3 × 2 pattern of tints
     *
     * @return array{int, int}
     */
    public static function storyGrid(int $pictures, float $width = 908.0, float $height = 480.0): array
    {
        if ($pictures <= 0) {
            return [3, 2];
        }

        $best = [max(1, min(6, $pictures)), 1];
        $bestScore = -1.0;

        for ($rows = 1; $rows <= 3; $rows++) {
            // One row may hold every cover (the fallback when no grid fits), more rows at most 6 columns
            for ($cols = 1; $cols <= ($rows === 1 ? PuzzledCardFacts::MAX_COVERS : 6); $cols++) {
                $places = $cols * $rows;
                $wide = self::wideCells($pictures, $cols, $rows) !== [];

                if ($places - ($wide ? 1 : 0) !== $pictures || ($pictures > 1 && $places < 2)) {
                    continue;
                }

                [$cellWidth, $cellHeight] = self::gridCells($cols, $rows, $width, $height);

                if ($wide && 2 * $cellWidth > self::WIDE_PIECE * $cellHeight) {
                    continue; // a double-wide piece flatter than 2:1 would crop its cover to a strip
                }

                $score = $cellWidth * $cellHeight * $places * min(1.0, $cols * $cellWidth / $width) ** 2;

                if ($score > $bestScore) {
                    $best = [$cols, $rows];
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    /**
     * The double-wide pieces of a grid with one place more than covers: the bottom row's first piece takes two cells
     * ([c, r] of its left cell) - a 3 × 2 holds 5 covers as 3 + 2
     *
     * @return list<array{int, int}>
     */
    public static function wideCells(int $pictures, int $cols, int $rows): array
    {
        return $pictures > 0 && $rows >= 2 && $cols >= 3 && $cols * $rows === $pictures + 1 ? [[0, $rows - 1]] : [];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function fillersFor(PuzzledCardStyle $style): array
    {
        return $style === PuzzledCardStyle::Colour ? self::FILLERS_ON_COLOUR : self::FILLERS;
    }

    /**
     * A grid's cell in that box: the column's width shared out exactly, as tall as the box allows up to 1.25 × the
     * width; a cell flatter than 1.5:1 gets narrower instead (the grid then is narrower than the box) - [width,
     * height] px. JigsawGeometry::cellIn() keeps the tabs' shape whatever the cell's.
     *
     * @return array{float, float}
     */
    public static function gridCells(int $cols, int $rows, float $width, float $height): array
    {
        $cellWidth = $width / $cols;
        $cellHeight = min($height / $rows, $cellWidth * self::CELL_STRETCH);

        return [min($cellWidth, $cellHeight * self::CELL_FLAT), $cellHeight];
    }

    /**
     * A cols × rows jigsaw of real pieces: every piece is cut out of ITS OWN picture along its JigsawGeometry outline
     * (cellIn(): rectangular cells, the tabs keep their shape), tabs included - a tab shows the piece's own cover,
     * never the neighbour's - the pieces put together, then the cut lines stroked over the seams. $wide: double-wide
     * pieces ([c, r] of their left cell, wideCells()). A place without a picture is a tint piece (filler(), from
     * $fillers).
     *
     * @param list<Imagick> $pictures piece by piece, row by row; with $onePicture the first one is cut into all
     * @param list<array{int, int}> $wide
     * @param list<array{string, string}> $fillers
     */
    public function jigsawMosaic(array $pictures, int $cols, int $rows, float $cell, int $seed, bool $onePicture = false, null|float $cellHeight = null, array $wide = [], array $fillers = self::FILLERS): Imagick
    {
        $edges = $this->jigsawGeometry->edges($cols, $rows, $seed);
        $cellWidth = $cell;
        $cellHeight ??= $cell;
        // A tab reaches 0.75 × DEPTH (26 %) of the shorter side out of its cell: the picture is sampled around it
        $margin = (int) ceil(min($cellWidth, $cellHeight) * 0.2) + 2;
        $width = (int) round($cols * $cellWidth);
        $height = (int) round($rows * $cellHeight);

        $mosaic = new Imagick();
        $mosaic->newImage($width, $height, new ImagickPixel(self::WHITE));
        $mosaic->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $mosaic->setImageFormat('png');

        $whole = $onePicture && isset($pictures[0]) ? self::cover($pictures[0], $width + 2 * $margin + 2, $height + 2 * $margin + 2) : null;
        $index = 0;
        $fillersUsed = 0;
        $merged = [];

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                if (in_array([$c - 1, $r], $wide, true)) {
                    continue; // the right half of a double-wide piece
                }

                $span = in_array([$c, $r], $wide, true) ? 2 : 1;

                if ($span === 2) {
                    $merged[] = [$c + 1, $r];
                }

                $x = (int) floor($c * $cellWidth);
                $y = (int) floor($r * $cellHeight);
                $boxWidth = (int) ceil($span * $cellWidth) + 2 * $margin + 2;
                $boxHeight = (int) ceil($cellHeight) + 2 * $margin + 2;

                if ($whole !== null) {
                    $fill = clone $whole;
                    $fill->cropImage($boxWidth, $boxHeight, $x, $y);
                    $fill->setImagePage(0, 0, 0, 0);
                } elseif (isset($pictures[$index])) {
                    $fill = self::cover($pictures[$index], $boxWidth, $boxHeight);
                } else {
                    $fill = self::filler($boxWidth, $boxHeight, $fillers[$fillersUsed++ % count($fillers)]);
                }

                $index++;
                $points = array_map(
                    static fn (array $point): array => ['x' => $point[0] - $x + $margin, 'y' => $point[1] - $y + $margin],
                    $this->jigsawGeometry->polygon($this->jigsawGeometry->cellIn($c, $r, $cols, $rows, $edges, $cellWidth, $cellHeight, $span), 24),
                );

                $fill->setImageFormat('png');
                $fill->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
                $mask = new Imagick();
                $mask->newImage($boxWidth, $boxHeight, new ImagickPixel('transparent'));
                $draw = new ImagickDraw();
                $draw->setFillColor(new ImagickPixel('white'));
                $draw->polygon($points);
                $mask->drawImage($draw);
                $fill->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
                $mask->clear();

                $mosaic->compositeImage($fill, Imagick::COMPOSITE_OVER, $x - $margin, $y - $margin);
                $fill->clear();
            }
        }

        $whole?->clear();

        // White seams between pictures; navy ones (the illustration style) on a puzzle of tints only
        $tintsOnly = $whole === null && $pictures === [];
        $this->drawGridLines(
            $mosaic,
            $this->jigsawGeometry->gridLinesIn($cols, $rows, $edges, $cellWidth, $cellHeight, $merged),
            max(2.0, min($cellWidth, $cellHeight) / 60),
            $tintsOnly ? 'rgba(43, 52, 69, 0.55)' : 'rgba(255, 255, 255, 0.92)',
        );

        return $mosaic;
    }

    /**
     * The card's covers as the renderer reads them (for the checks: the From my puzzles background they make)
     *
     * @param list<null|string> $coverBytes
     * @return list<Imagick>
     */
    public function decodedCovers(PuzzledCardFacts $facts, array $coverBytes): array
    {
        return $this->pictures($facts, $coverBytes, PuzzledCardFacts::MAX_COVERS);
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
     * (FILLERS; on Colour FILLERS_ON_COLOUR) - only ever drawn when there is no cover at all, never as one empty place
     * among covers
     *
     * @param array{string, string} $tint
     */
    private static function filler(int $width, int $height, array $tint): Imagick
    {
        [$from, $to] = $tint;

        $fill = new Imagick();
        $fill->newPseudoImage($width, $height, 'gradient:' . $from . '-' . $to);
        $fill->setImageColorspace(Imagick::COLORSPACE_SRGB);

        return $fill;
    }

    /**
     * The jigsaw cut lines (JigsawGeometry::gridLinesIn(), pixel coordinates - the one source of piece shapes): one
     * continuous path per cut line, round joins
     */
    private function drawGridLines(Imagick $image, string $path, float $strokeWidth, string $colour): void
    {
        if ($path === '') {
            return;
        }

        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('transparent'));
        $draw->setStrokeColor(new ImagickPixel($colour));
        $draw->setStrokeWidth($strokeWidth);
        $draw->setStrokeAntialias(true);
        $draw->setStrokeLineCap(Imagick::LINECAP_BUTT);
        $draw->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        self::tracePath($draw, $path, 1.0, 0.0, 0.0);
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
