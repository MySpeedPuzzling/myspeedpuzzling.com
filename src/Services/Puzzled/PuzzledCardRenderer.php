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
 * **Story** (1080×1920, Instagram / WhatsApp status): the story's coral → indigo gradient, eased (stops(): a
 * lighter coral at the top, the turn between STORY_EASE_FROM and STORY_EASE_TO, a deeper indigo at the bottom - in the
 * middle of a straight coral → indigo neither white nor navy reaches 4.5:1). One column inside the safe zone - nothing
 * but background in the top SAFE_TOP and the bottom SAFE_BOTTOM px, where Instagram puts its buttons: the name and
 * "Puzzled 2026" from the top on the coral, the identity row, three big numbers and the footer from the bottom on the
 * indigo, the covers centred in the space between. The ink of every line is white or navy, whichever contrasts more
 * with the gradient behind it (≥ 4.5:1 - white fails on coral, so the title is navy). A JPEG (a PNG of photos is
 * several MB, over the 1.5 MB limit; a card without pictures is a JPEG too).
 *
 * **og** (1200×630 JPEG < OG_MAX_BYTES, a link preview): the covers as a jigsaw on the left; on the right whose year it
 * is (the name), the emblem with the tier's line under it (the personality's name, else the kind line; the community
 * card adds "Our community in 2026"), "Puzzled 2026" and the site.
 *
 * **The covers are a real jigsaw** (jigsawMosaic()): every piece is cut out of its own picture along its JigsawGeometry
 * outline, tabs included - a tab shows its piece's cover, never the neighbour's - and the cut lines are stroked over the
 * seams last. Never an empty place: as many places as covers shown (storyGrid(), ogGrid(): 2 → 2×1, 4 → 4×1 / 2×2,
 * 5 → 4×1, 7 → 3×2 …; one cover: one big piece on the Story; one to three covers: the first cut 3×3 on the og's square). A card
 * without any cover is a pattern of brand tints, bold coral and indigo between pale ones, with navy cut lines. The cut
 * lines follow from the player's id, so two players' cards side by side are cut differently.
 *
 * **Tiers** (decided here, M3):
 * - full (5+ solves): the year's covers, the personality emblem with "My puzzle personality" and its name (a
 *   personality without emblem art: the piece emblem), numbers puzzles / pieces / hours;
 * - short (2-4): the covers, the piece emblem with a kind line; the same numbers;
 * - single (1): the one cover as ONE big jigsaw piece and "One puzzle, and it counts" - no icon (it would repeat the
 *   big piece); the same numbers;
 * - community (0): the community's podium covers under a "Puzzles of the year" plate, the piece emblem + "Part of a
 *   year of puzzling", the community's totals (puzzlers / puzzles / pieces) under "Our community in 2026" - nothing of
 *   the player but the name and code.
 * Hours are "~N" (rounded; known times only); under an hour minutes, none at all: puzzling days instead.
 *
 * **Texts** never leave their box: a name takes two lines at 54 px, then shrinks (→ NAME_MIN_SIZE), and only then is
 * shortened, at a word boundary (never after a hyphen or a short word); the personality name, the kind line and the
 * number labels shrink to fit two balanced lines (PuzzledCardFonts::fit(): no short word left at a line's end, kinsoku
 * for Japanese). A private player's `#CODE` is the name and is not repeated in the footer.
 */
readonly final class PuzzledCardRenderer
{
    /**
     * Bump when the cards are drawn differently: every card gets a new version (and URL) at once
     */
    public const int VERSION = 5;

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

    /** The coral → indigo turn of the gradients (smoothstep, in EASE_STEPS straight pieces) - stops() */
    private const int STORY_EASE_FROM = 300;
    private const int STORY_EASE_TO = 1150;
    private const int OG_EASE_FROM = 104;
    private const int OG_EASE_TO = 300;
    private const int EASE_STEPS = 10;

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
    /** The emblem art's disc: 984 of its 1024 px, centred - the piece emblem draws its disc the same */
    private const float EMBLEM_DISC = 984 / 1024;
    /** The emblems' outline navy */
    private const string OUTLINE = '#2b3445';
    /** The smallest a name is drawn before it is shortened (at a word boundary) */
    private const float NAME_MIN_SIZE = 40.0;
    private const int OG_INSET = 40;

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
                    : $this->drawOg($facts, $locale, $coverBytes, $texts);
            },
            SpanContext::make()->setOp('puzzled_card')->setDescription('draw ' . $variant->value),
        );

        ImageMetadata::strip($canvas);

        try {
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
        $stops = self::stops($variant);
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
     * A variant's stops: a light coral at the top, coral → indigo eased (smoothstep) across the variant's turn, then a
     * deepening indigo to the bottom. The Story turns between STORY_EASE_FROM and STORY_EASE_TO (name and brand above,
     * the identity row below), the og's right panel between OG_EASE_FROM and OG_EASE_TO (the name above, the emblem
     * across it, the white texts below)
     *
     * @return list<array{int, string}> row => colour
     */
    private static function stops(PuzzledCardVariant $variant): array
    {
        [$from, $to] = $variant === PuzzledCardVariant::Story
            ? [self::STORY_EASE_FROM, self::STORY_EASE_TO]
            : [self::OG_EASE_FROM, self::OG_EASE_TO];
        $coral = self::rgb(self::CORAL);
        $indigo = self::rgb(self::INDIGO);
        $stops = [[0, '#ff806f']];

        for ($step = 0; $step <= self::EASE_STEPS; $step++) {
            $t = $step / self::EASE_STEPS;
            $eased = $t * $t * (3 - 2 * $t);
            $stops[] = [
                (int) round($from + ($to - $from) * $t),
                sprintf(
                    '#%02x%02x%02x',
                    (int) round($coral[0] + ($indigo[0] - $coral[0]) * $eased),
                    (int) round($coral[1] + ($indigo[1] - $coral[1]) * $eased),
                    (int) round($coral[2] + ($indigo[2] - $coral[2]) * $eased),
                ),
            ];
        }

        $stops[] = [$variant->height() - 1, '#3f43ad'];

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

        // Top: the name and the brand, on the light coral. The name takes two lines at the full size before it shrinks,
        // and is shortened (at a word boundary) only at the smallest size
        [$nameSize, $nameLines] = PuzzledCardFonts::fit($facts->name, PuzzledCardFonts::BOLD, 54.0, self::NAME_MIN_SIZE, $column, 2);
        $nameCut = str_ends_with((string) end($nameLines), '…') && str_ends_with(PuzzledCardFonts::normalize($facts->name), '…') === false;
        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 150.0, $column, -3.0);
        [$nameAscent, $nameDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, 54.0);
        [$titleAscent, $titleDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $titleSize);

        $y = self::SAFE_TOP + 36;
        [$sizedAscent, $sizedDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $nameSize);
        $nameLineHeight = ($sizedAscent + $sizedDescent) * 0.92;
        $nameHeight = $sizedAscent + $sizedDescent + (count($nameLines) - 1) * $nameLineHeight;
        // A smaller one-line name keeps the line's bottom where a full-size one has it
        $nameTop = $y + max(0.0, $nameAscent + $nameDescent - $nameHeight);

        foreach ($nameLines as $index => $nameLine) {
            $texts[] = $this->line($canvas, $nameLine, PuzzledCardFonts::BOLD, $nameSize, $left, $nameTop + $index * $nameLineHeight, $column, 'center', $background, cut: $nameCut && $index === count($nameLines) - 1);
        }

        $y = max($y + $nameAscent + $nameDescent, $nameTop + $nameHeight);
        // The brand sits tight under the name: its cap height, not the font's full ascent
        $texts[] = $this->line($canvas, self::BRAND, PuzzledCardFonts::BLACK, $titleSize, $left, $y - $titleAscent * 0.14, $column, 'center', $background, letterSpacing: -3.0);
        $topBottom = $y + $titleAscent * 0.86 + $titleDescent * 0.5;

        // Bottom, from the safe zone's edge up: footer, numbers (the community's under a caption that says so),
        // identity - on the indigo
        $iconSize = $this->storyIconSize($facts);
        $identityTextWidth = $iconSize > 0 ? $column - $iconSize - 44 : $column;
        $identity = $this->identityLayout($facts, $locale, $identityTextWidth);
        $identityHeight = max($iconSize, $identity['height']);
        $numbers = $this->numbersLayout($this->numbers($facts, $locale), $column);
        $footerSize = 36.0;
        [$footerAscent, $footerDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::MEDIUM, $footerSize);
        $caption = $facts->tier === PuzzledTier::Community && $numbers['height'] > 0 ? $this->communityCaption($facts, $locale, $column) : null;
        $captionHeight = 0.0;

        if ($caption !== null) {
            [$captionAscent, $captionDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $caption[0]);
            $captionHeight = $captionAscent + $captionDescent + 14;
        }

        $footerTop = $height - self::SAFE_BOTTOM - 16 - ($footerAscent + $footerDescent);
        $numbersTop = $footerTop - 52 - $numbers['height'];
        $captionTop = $numbersTop - $captionHeight;
        $identityTop = $captionTop - ($numbers['height'] > 0 ? 48 : 0) - $identityHeight;

        // The middle: the mosaic, as large as the space between allows - the community's covers under a label that
        // says whose they are
        $coversLabel = $facts->tier === PuzzledTier::Community && $facts->hasCoverPictures()
            ? $this->translator->trans('puzzled.story.community.podium', locale: $locale)
            : null;
        $labelSize = 32.0;
        [$labelAscent, $labelDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $labelSize);
        $labelBlock = $coversLabel === null ? 0.0 : $labelAscent + $labelDescent + 2 * 14 + 22;
        $space = $identityTop - 48 - ($topBottom + 40);
        $mosaic = $this->storyMosaic($facts, $coverBytes, (int) floor($space - $labelBlock));
        $blockTop = $topBottom + 40 + max(0, ($space - $labelBlock - $mosaic->getImageHeight()) / 2);
        $mosaicTop = $blockTop + $labelBlock;
        self::compositeWithShadow($canvas, $mosaic, (int) round(($width - $mosaic->getImageWidth()) / 2), (int) round($mosaicTop));
        $mosaic->clear();

        if ($coversLabel !== null) {
            $texts[] = $this->pill($canvas, $coversLabel, PuzzledCardFonts::BOLD, $labelSize, $left, $blockTop, $column);
        }

        $this->drawIdentity($canvas, $texts, $facts, $identity, $iconSize, $left, $identityTop, $identityHeight, $identityTextWidth, $background);

        if ($caption !== null) {
            $texts[] = $this->line($canvas, $caption[1], PuzzledCardFonts::BOLD, $caption[0], $left, $captionTop, $column, 'center', $background);
        }

        $this->drawNumbers($canvas, $texts, $numbers, $left, $numbersTop, $column, $background);

        // A private player's code is already the name: it is not repeated
        $footer = $facts->name === $facts->code ? self::SITE : self::SITE . ' · ' . $facts->code;
        $texts[] = $this->line($canvas, $footer, PuzzledCardFonts::MEDIUM, $footerSize, $left, $footerTop, $column, 'center', $background);

        return $canvas;
    }

    /**
     * The og image: the covers as a jigsaw on the left; on the right whose year it is (the name), the emblem and its
     * personality, "Puzzled 2026" and the site
     *
     * @param list<null|string> $coverBytes
     * @param list<PuzzledCardText> $texts
     */
    private function drawOg(PuzzledCardFacts $facts, string $locale, array $coverBytes, array &$texts): Imagick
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

        $mosaic = $this->ogMosaic($facts, $coverBytes);
        self::compositeWithShadow(
            $canvas,
            $mosaic,
            (int) round((self::OG_MOSAIC - $mosaic->getImageWidth()) / 2),
            (int) round(($height - $mosaic->getImageHeight()) / 2),
        );
        $mosaic->clear();

        $background = static fn (float $y): array => self::gradientAt($variant, $y);
        $left = self::OG_MOSAIC + 40;
        $textWidth = $panelWidth - 80;

        // Whose year: on the light coral at the top
        $nameSize = max(28.0, self::fitSize($facts->name, PuzzledCardFonts::BOLD, 42.0, $textWidth));
        $texts[] = $this->line($canvas, $facts->name, PuzzledCardFonts::BOLD, $nameSize, $left, 54, $textWidth, 'center', $background, shortenable: true);

        // The emblem across the turn of the gradient, the rest on the indigo below it (white ink)
        $iconSize = 186;
        $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
        $this->drawIcon($canvas, $emblem, $left + ($textWidth - $iconSize) / 2, 124, $iconSize);
        $y = 124 + $iconSize + 18.0;

        // Under the emblem the tier's line: the personality's name, else the kind line - on the community card the
        // caption that says the covers and the year are the community's ("Our community in 2026"), the kind line under it
        $tierLine = match (true) {
            $facts->tier === PuzzledTier::Full && $facts->personality !== null => $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale),
            $facts->tier === PuzzledTier::Full => null,
            $facts->tier === PuzzledTier::Community => $this->translator->trans('puzzled.card.community_numbers', ['%year%' => $facts->year], locale: $locale),
            default => $this->translator->trans($this->tierLineKey($facts->tier), locale: $locale),
        };

        if ($tierLine !== null) {
            [$size, $lines] = PuzzledCardFonts::fit($tierLine, PuzzledCardFonts::BOLD, 36.0, 26.0, $textWidth, 2);
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $size);

            foreach ($lines as $line) {
                $texts[] = $this->line($canvas, $line, PuzzledCardFonts::BOLD, $size, $left, $y, $textWidth, 'center', $background);
                $y += ($ascent + $descent) * 0.92;
            }

            $y += 6;
        }

        if ($facts->tier === PuzzledTier::Community) {
            $kindLine = $this->translator->trans('puzzled.card.community', locale: $locale);
            [$size, $lines] = PuzzledCardFonts::fit($kindLine, PuzzledCardFonts::REGULAR, 28.0, 22.0, $textWidth, 2);
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, $size);

            foreach ($lines as $line) {
                $texts[] = $this->line($canvas, $line, PuzzledCardFonts::REGULAR, $size, $left, $y, $textWidth, 'center', $background);
                $y += $ascent + $descent;
            }

            $y += 4;
        }

        $y += 14;

        $titleSize = self::fitSize(self::BRAND, PuzzledCardFonts::BLACK, 60.0, $textWidth, -2.0);
        [$titleAscent, $titleDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, $titleSize);
        $texts[] = $this->line($canvas, self::BRAND, PuzzledCardFonts::BLACK, $titleSize, $left, $y, $textWidth, 'center', $background, letterSpacing: -2.0);
        $y += ($titleAscent + $titleDescent) * 0.95;

        $texts[] = $this->line($canvas, self::SITE, PuzzledCardFonts::MEDIUM, 26.0, $left, $y, $textWidth, 'center', $background);

        return $canvas;
    }

    /**
     * The personality's name as both cards lay it out - the Story's identity row and the og under the emblem - without
     * drawing anything: [size, lines] each (for the text checks of every personality in every locale)
     *
     * @return array{story: array{float, list<string>}, og: array{float, list<string>}}
     */
    public function personalityLayout(PuzzledCardFacts $facts, string $locale): array
    {
        $iconSize = $this->storyIconSize($facts);
        $story = $this->identityLayout($facts, $locale, $iconSize > 0 ? self::STORY_COLUMN - $iconSize - 44 : self::STORY_COLUMN);
        $name = $facts->personality === null ? '' : $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale);

        return [
            'story' => [$story['size'], $story['lines']],
            'og' => PuzzledCardFonts::fit($name, PuzzledCardFonts::BOLD, 36.0, 26.0, PuzzledCardVariant::Og->width() - self::OG_MOSAIC - 80, 2),
        ];
    }

    /**
     * The identity row's icon on the Story: the emblem, else the piece emblem - none on the single tier, whose big
     * piece is right above it
     */
    private function storyIconSize(PuzzledCardFacts $facts): int
    {
        // The piece emblem is drawn at the emblems' size: cards with and without emblem art share one grid
        return $facts->tier === PuzzledTier::Single ? 0 : 250;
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
     * The caption over the community's numbers ("Our community in 2026"): [size, text], one line
     *
     * @return array{float, string}
     */
    private function communityCaption(PuzzledCardFacts $facts, string $locale, float $width): array
    {
        $text = $this->translator->trans('puzzled.card.community_numbers', ['%year%' => $facts->year], locale: $locale);
        [$size, $lines] = PuzzledCardFonts::fit($text, PuzzledCardFonts::BOLD, 44.0, 32.0, $width, 1);

        return [$size, $lines[0] ?? $text];
    }

    /**
     * The identity row's texts, fitted: "My puzzle personality" + the personality's name (full tier), else the tier's
     * kind line - shrunk to fit two balanced lines before anything is shortened
     *
     * @return array{label: null|array{float, string}, size: float, lines: list<string>, height: float}
     */
    private function identityLayout(PuzzledCardFacts $facts, string $locale, float $width): array
    {
        $label = null;
        $height = 0.0;

        if ($facts->tier === PuzzledTier::Full && $facts->personality !== null) {
            $labelText = $this->translator->trans('puzzled.card.personality', locale: $locale);
            [$labelSize, $labelLines] = PuzzledCardFonts::fit($labelText, PuzzledCardFonts::REGULAR, 34.0, 26.0, $width, 1);
            $label = [$labelSize, $labelLines[0] ?? $labelText];
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, $labelSize);
            $height += $ascent + $descent + 4;

            $text = $this->translator->trans('puzzled.personality.' . $facts->personality->value . '.name', locale: $locale);
            [$size, $lines] = PuzzledCardFonts::fit($text, PuzzledCardFonts::BOLD, 60.0, 44.0, $width, 2);
        } else {
            [$size, $lines] = PuzzledCardFonts::fit($this->translator->trans($this->tierLineKey($facts->tier), locale: $locale), PuzzledCardFonts::BOLD, 52.0, 40.0, $width, 2);
        }

        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $size);

        return ['label' => $label, 'size' => $size, 'lines' => $lines, 'height' => $height + count($lines) * ($ascent + $descent) * 0.92];
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{label: null|array{float, string}, size: float, lines: list<string>, height: float} $identity
     * @param callable(float): array{int, int, int} $background
     */
    private function drawIdentity(Imagick $canvas, array &$texts, PuzzledCardFacts $facts, array $identity, int $iconSize, float $left, float $top, float $rowHeight, float $textWidth, callable $background): void
    {
        $align = 'left';
        $x = $left;

        if ($iconSize > 0) {
            $emblem = $facts->tier === PuzzledTier::Full ? $this->emblemFile($facts->personality) : null;
            $this->drawIcon($canvas, $emblem, $left, $top + ($rowHeight - $iconSize) / 2, $iconSize);
            $x = $left + $iconSize + 44;
        } else {
            $align = 'center';
        }

        $y = $top + ($rowHeight - $identity['height']) / 2;

        if ($identity['label'] !== null) {
            [$labelSize, $labelText] = $identity['label'];
            [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, $labelSize);
            $texts[] = $this->line($canvas, $labelText, PuzzledCardFonts::REGULAR, $labelSize, $x, $y, $textWidth, $align, $background);
            $y += $ascent + $descent + 4;
        }

        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BOLD, $identity['size']);

        foreach ($identity['lines'] as $line) {
            $texts[] = $this->line($canvas, $line, PuzzledCardFonts::BOLD, $identity['size'], $x, $y, $textWidth, $align, $background);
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
     * The number row fitted: one figure size for the row (the widest decides), one label size for the row, each label
     * in up to two balanced lines (German and French labels are long)
     *
     * @param list<array{string, string}> $numbers
     * @return array{numbers: list<array{string, string}>, figureSize: float, labelSize: float, labels: list<list<string>>, height: float}
     */
    private function numbersLayout(array $numbers, float $width): array
    {
        if ($numbers === []) {
            return ['numbers' => [], 'figureSize' => 92.0, 'labelSize' => 32.0, 'labels' => [], 'height' => 0.0];
        }

        $columnWidth = $width / count($numbers) - 24;
        $figureSize = 92.0;
        $labelSize = 32.0;

        foreach ($numbers as [$figure, $label]) {
            $figureSize = min($figureSize, self::fitSize($figure, PuzzledCardFonts::BLACK, 92.0, $columnWidth, -1.0));
            $labelSize = min($labelSize, PuzzledCardFonts::fit($label, PuzzledCardFonts::REGULAR, 32.0, 24.0, $columnWidth, 2)[0]);
        }

        $labels = array_map(
            static fn (array $number): array => PuzzledCardFonts::wrap($number[1], PuzzledCardFonts::REGULAR, $labelSize, $columnWidth, 2),
            $numbers,
        );
        $lines = max(array_map(count(...), $labels));

        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, 92);
        [$labelAscent, $labelDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, $labelSize);

        return [
            'numbers' => $numbers,
            'figureSize' => $figureSize,
            'labelSize' => $labelSize,
            'labels' => $labels,
            'height' => ($ascent + $descent) * 0.9 + $lines * ($labelAscent + $labelDescent) * 0.95,
        ];
    }

    /**
     * @param list<PuzzledCardText> $texts
     * @param array{numbers: list<array{string, string}>, figureSize: float, labelSize: float, labels: list<list<string>>, height: float} $layout
     * @param callable(float): array{int, int, int} $background
     */
    private function drawNumbers(Imagick $canvas, array &$texts, array $layout, float $left, float $top, float $width, callable $background): void
    {
        if ($layout['numbers'] === []) {
            return;
        }

        $cell = $width / count($layout['numbers']);
        $columnWidth = $cell - 24;
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::BLACK, 92);
        [$labelAscent, $labelDescent] = PuzzledCardFonts::lineMetrics(PuzzledCardFonts::REGULAR, $layout['labelSize']);
        $figureSize = $layout['figureSize'];

        foreach ($layout['numbers'] as $index => [$figure]) {
            $x = $left + $index * $cell + 12;
            // Smaller figures keep their baseline on the row's
            $texts[] = $this->line($canvas, $figure, PuzzledCardFonts::BLACK, $figureSize, $x, $top + ($ascent - $ascent * $figureSize / 92), $columnWidth, 'center', $background, letterSpacing: -1.0);
            $y = $top + ($ascent + $descent) * 0.9;

            foreach ($layout['labels'][$index] ?? [] as $labelLine) {
                $texts[] = $this->line($canvas, $labelLine, PuzzledCardFonts::REGULAR, $layout['labelSize'], $x, $y, $columnWidth, 'center', $background);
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
        null|string $ink = null,
        bool $cut = false,
    ): PuzzledCardText {
        $drawn = PuzzledCardFonts::normalize($text);
        $shortened = $cut;

        if ($shortenable) {
            $drawn = PuzzledCardFonts::ellipsize($drawn, $weight, $size, $maxWidth, $letterSpacing);
            $shortened = $drawn !== PuzzledCardFonts::normalize($text);
        }

        $width = PuzzledCardFonts::width($drawn, $weight, $size, $letterSpacing);
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics($weight, $size);
        $x = $align === 'center' ? $left + ($maxWidth - $width) / 2 : $left;
        $ink ??= self::inkFor($background, $top, $top + $ascent + $descent);

        PuzzledCardFonts::annotate($canvas, $drawn, $weight, $size, $ink, $x, $top + $ascent, $letterSpacing);

        return new PuzzledCardText($drawn, $weight, $size, $x, $top, $width, $ascent + $descent, $maxWidth, $ink, $shortened);
    }

    /**
     * A label on its own white plate (navy ink): readable wherever the gradient turns, centred in the column
     */
    private function pill(Imagick $canvas, string $text, string $weight, float $size, float $left, float $top, float $maxWidth): PuzzledCardText
    {
        $padX = 30;
        $padY = 14;
        [$size, $lines] = PuzzledCardFonts::fit($text, $weight, $size, 24.0, $maxWidth - 2 * $padX, 1);
        $text = $lines[0] ?? $text;
        $width = PuzzledCardFonts::width($text, $weight, $size);
        [$ascent, $descent] = PuzzledCardFonts::lineMetrics($weight, $size);
        $height = $ascent + $descent + 2 * $padY;
        $x = $left + ($maxWidth - $width) / 2 - $padX;

        $plate = new ImagickDraw();
        $plate->setFillColor(new ImagickPixel('rgba(255, 255, 255, 0.96)'));
        $plate->roundRectangle($x, $top, $x + $width + 2 * $padX, $top + $height, $height / 2, $height / 2);
        $canvas->drawImage($plate);

        return $this->line($canvas, $text, $weight, $size, $left, $top + $padY, $maxWidth, 'center', static fn (): array => [255, 255, 255], ink: self::NAVY);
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
     * The Story's covers: as many pieces as there are covers (storyGrid()), as large as the space allows - one cover
     * (and the single tier) as ONE big piece
     *
     * @param list<null|string> $coverBytes
     */
    private function storyMosaic(PuzzledCardFacts $facts, array $coverBytes, int $maxHeight): Imagick
    {
        $pictures = $this->pictures($facts, $coverBytes, 8);

        try {
            if ($facts->tier === PuzzledTier::Single || count($pictures) === 1) {
                // The piece's box is its side + a tab (26 %) + the outline's margin
                return $this->bigPiece($pictures[0] ?? null, (int) max(200, min(420, ($maxHeight - 24) / 1.26)));
            }

            [$cols, $rows] = self::storyGrid(count($pictures));
            $cell = (int) max(100, min(340, floor(self::STORY_COLUMN / $cols), floor($maxHeight / $rows)));
            // As many covers as places: a 7th cover is left out rather than an empty 8th place drawn
            $mosaic = $this->jigsawMosaic(array_slice($pictures, 0, $cols * $rows), $cols, $rows, $cell, self::seedOf($facts->playerId));
            self::roundCorners($mosaic, 28);

            return $mosaic;
        } finally {
            self::clearPictures($pictures);
        }
    }

    /**
     * The og's covers in OG_MOSAIC × OG_MOSAIC: one picture cut into 3 × 3 pieces, else a grid of as many pieces as
     * there are covers (ogGrid())
     *
     * @param list<null|string> $coverBytes
     */
    private function ogMosaic(PuzzledCardFacts $facts, array $coverBytes): Imagick
    {
        $pictures = $this->pictures($facts, $coverBytes, 9);
        $inner = self::OG_MOSAIC - 2 * self::OG_INSET;

        try {
            if (self::ogCutsOnePicture(count($pictures))) {
                $mosaic = $this->jigsawMosaic($pictures, 3, 3, intdiv($inner, 3), self::seedOf($facts->playerId), onePicture: true);
            } else {
                [$cols, $rows] = self::ogGrid(count($pictures));
                $cell = (int) floor(min($inner / $cols, $inner / $rows));
                $mosaic = $this->jigsawMosaic(array_slice($pictures, 0, $cols * $rows), $cols, $rows, $cell, self::seedOf($facts->playerId));
            }

            self::roundCorners($mosaic, 22);

            return $mosaic;
        } finally {
            self::clearPictures($pictures);
        }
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
     * The personality emblem, else the piece emblem (pieceEmblem()) - both in the emblems' house style on their disc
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

        $emblem = $this->pieceEmblem($size);
        self::compositeWithShadow($canvas, $emblem, (int) round($left), (int) round($top), 0.22);
        $emblem->clear();
    }

    /**
     * The emblem of a card without a personality emblem (the short and community tiers, a personality whose art is not
     * there): one JigsawGeometry piece in the emblems' house style - a pale coral disc, a coral piece with a navy
     * outline and one white highlight
     */
    public function pieceEmblem(int $size): Imagick
    {
        $emblem = new Imagick();
        $emblem->newImage($size, $size, new ImagickPixel('transparent'));
        $emblem->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $emblem->setImageFormat('png');

        // The disc as large as the emblem art's (EMBLEM_DISC): same circle, same place
        $radius = $size * self::EMBLEM_DISC / 2;
        $disc = new Imagick();
        $disc->newPseudoImage($size, $size, 'radial-gradient:#fff7f5-#ffdcd5');
        $disc->setImageFormat('png');
        $disc->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
        $circle = new Imagick();
        $circle->newImage($size, $size, new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->circle(($size - 1) / 2, ($size - 1) / 2, ($size - 1) / 2 + $radius, ($size - 1) / 2);
        $circle->drawImage($draw);
        $disc->compositeImage($circle, Imagick::COMPOSITE_DSTIN, 0, 0);
        $circle->clear();
        $emblem->compositeImage($disc, Imagick::COMPOSITE_OVER, 0, 0);
        $disc->clear();

        // The piece with its tabs (top, right: 19.5 % of its side out) centred on the disc
        $side = $size * self::EMBLEM_DISC * 0.44;
        $reach = $side * 0.195;
        $x0 = ($size - $side - $reach) / 2;
        $y0 = ($size - $side - $reach) / 2 + $reach;
        $points = array_map(
            static fn (array $point): array => ['x' => $point[0], 'y' => $point[1]],
            $this->jigsawGeometry->polygon($this->jigsawGeometry->piece([1, 1, -1, -1], $side, $x0, $y0), 24),
        );

        $piece = new ImagickDraw();
        $piece->setFillColor(new ImagickPixel(self::CORAL));
        $piece->setStrokeColor(new ImagickPixel(self::OUTLINE));
        $piece->setStrokeWidth(max(2.0, $size * 0.032));
        $piece->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        $piece->polygon($points);
        $emblem->drawImage($piece);

        // One highlight: a short arc in the piece's top-left corner, clear of its tab and its blank
        $arc = [];

        for ($step = 0; $step <= 12; $step++) {
            $t = $step / 12;
            $arc[] = [
                'x' => $x0 + $side * ((1 - $t) ** 2 * 0.15 + 2 * (1 - $t) * $t * 0.15 + $t ** 2 * 0.33),
                'y' => $y0 + $side * ((1 - $t) ** 2 * 0.33 + 2 * (1 - $t) * $t * 0.15 + $t ** 2 * 0.15),
            ];
        }

        $highlight = new ImagickDraw();
        $highlight->setFillColor(new ImagickPixel('none'));
        $highlight->setFillOpacity(0);
        $highlight->setStrokeColor(new ImagickPixel('rgba(255, 255, 255, 0.85)'));
        $highlight->setStrokeWidth(max(2.0, $size * 0.03));
        $highlight->setStrokeLineCap(Imagick::LINECAP_ROUND);
        $highlight->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
        $highlight->polyline($arc);
        $emblem->drawImage($highlight);

        return $emblem;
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
        $stops = self::stops($variant);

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
