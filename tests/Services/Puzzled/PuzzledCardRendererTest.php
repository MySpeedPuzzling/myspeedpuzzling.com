<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardImage;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardText;
use SpeedPuzzling\Web\Results\Puzzled\RecapPersonalityReason;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardBackdrop;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardRenderer;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The automatic image checks of the Puzzled share cards (PLAN §7.1): size and file limits, nothing but the background
 * in Instagram's bars of a Story (top SAFE_TOP, bottom SAFE_BOTTOM px), every text in a font that has its glyphs, every
 * text inside its box, every text ≥ 4.5:1 against the background sampled next to it - the Colour style's white on
 * coral ≥ 3:1 (COLOUR_CONTRAST, large text's floor; so there no white text lighter than SemiBold) - for every tier in
 * every locale, every style on both cards, plus the hard names (long, private, CJK), pale covers
 * under white ink (From my puzzles) and the pictures that make the files big (noisy covers, the worst case for JPEG).
 *
 * Each image check renders, encodes and decodes a whole card, so the matrices cover each axis where it matters instead of
 * every combination: the texts' layout depends on the locale, the tier and the small text's weight (SemiBold in Colour
 * only - the widest lines), the background and contrast on the style.
 */
final class PuzzledCardRendererTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];
    private const string CJK_NAME = '山田 花子 (はなこ)';
    private const string LONG_NAME = 'Maximiliane Alexandra von Hohenzollern-Sigmaringen der Große';
    private const string LONGER_NAME = 'Maximiliane Alexandra Konstanze Wilhelmine Friederike von Hohenzollern-Sigmaringen-Veringen der Große';

    private static null|string $emblemDirectory = null;

    /** @var list<string> */
    private static array $noisyCovers = [];

    public static function setUpBeforeClass(): void
    {
        // A stand-in emblem (the art lives in public/img/puzzled/personality): one personality has it, the others fall back
        self::$emblemDirectory = sys_get_temp_dir() . '/puzzled-card-test-emblems-' . getmypid();
        @mkdir(self::$emblemDirectory, 0777, true);
        $emblem = new Imagick();
        $emblem->newImage(1024, 1024, new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('#e6f7fb'));
        $draw->circle(512, 512, 512, 46);
        $emblem->drawImage($draw);
        $emblem->setImageFormat('png');
        $emblem->writeImage(self::$emblemDirectory . '/' . PuzzledPersonality::Steady->value . '.png');
        $emblem->clear();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$emblemDirectory !== null) {
            array_map(unlink(...), glob(self::$emblemDirectory . '/*') ?: []);
            @rmdir(self::$emblemDirectory);
        }
    }

    /**
     * Every tier in every locale; the four styles take turns, so each tier and each locale meets several of them (a
     * card with covers for From my puzzles, else it would be Light)
     *
     * @return iterable<string, array{PuzzledTier, string, PuzzledCardStyle}>
     */
    public static function tiersAndLocales(): iterable
    {
        $styles = PuzzledCardStyle::cases();

        foreach (PuzzledTier::cases() as $tierIndex => $tier) {
            foreach (self::LOCALES as $localeIndex => $locale) {
                $style = $styles[($tierIndex + $localeIndex) % count($styles)];
                yield "{$tier->value}, {$locale}, {$style->value}" => [$tier, $locale, $style];
            }
        }
    }

    #[DataProvider('tiersAndLocales')]
    public function testTheStoryCardPassesTheImageChecks(PuzzledTier $tier, string $locale, PuzzledCardStyle $style): void
    {
        $covers = $style === PuzzledCardStyle::Covers ? 4 : 0;
        $facts = self::facts($tier, covers: $covers);
        $bytes = self::noisyCovers($covers);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $style, $locale, $bytes);

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        $pictures = $this->renderer()->decodedCovers($facts, $bytes);
        self::assertSafeZonesHoldOnlyTheBackground($canvas, $style, $pictures);
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);

        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);
        self::assertContains(PuzzledCardRenderer::BRAND, $drawn, 'The brand is never translated');
        self::assertContains($facts->name, $drawn);
        self::assertContains(PuzzledCardRenderer::SITE . ' · ' . $facts->code, $drawn);

        $canvas->clear();
    }

    /**
     * Every tier in Colour - the only style whose small text is SemiBold (palette 'small'), so its lines are the widest:
     * Light, Dark and From my puzzles lay the texts out alike - and every other style once, for its background and
     * contrast (From my puzzles with its mosaic twice). Each image costs a full render and decode, so the matrix is not
     * every tier in every style (2026-12-12, docs/ci-pipeline.md "Test suite speed").
     *
     * @return iterable<string, array{PuzzledTier, PuzzledCardStyle}>
     */
    public static function tiersAndStyles(): iterable
    {
        $others = [
            PuzzledTier::Full->value => PuzzledCardStyle::Light,
            PuzzledTier::Short->value => PuzzledCardStyle::Dark,
            PuzzledTier::Single->value => PuzzledCardStyle::Covers,
            PuzzledTier::Community->value => PuzzledCardStyle::Covers,
        ];

        foreach (PuzzledTier::cases() as $tier) {
            foreach ([PuzzledCardStyle::Colour, $others[$tier->value]] as $style) {
                yield "{$tier->value}, {$style->value}" => [$tier, $style];
            }
        }
    }

    #[DataProvider('tiersAndStyles')]
    public function testTheOgImagePassesTheImageChecks(PuzzledTier $tier, PuzzledCardStyle $style): void
    {
        $facts = self::facts($tier, covers: 9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Og, $style, 'en', self::noisyCovers(count($facts->covers)));

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::OG_MAX_BYTES, strlen($image->content), 'og image over 300 KB');

        $canvas = self::decoded($image, 1200, 630);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Og);

        // Whose year and where: the name, the tier's line under the emblem (the personality and why, else the kind
        // line; the community card says whose figures they are), the brand and the site - nothing else
        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);
        self::assertSame($facts->name, $drawn[0]);
        self::assertContains(PuzzledCardRenderer::BRAND, $drawn);
        self::assertSame(PuzzledCardRenderer::SITE, $drawn[count($drawn) - 1]);
        $allowed = [$facts->name, PuzzledCardRenderer::BRAND, PuzzledCardRenderer::SITE];
        $expected = match ($tier) {
            PuzzledTier::Full => ['The Metronome', 'My puzzle personality', 'Puzzles in 11 of the 12 months'],
            PuzzledTier::Short => ['Piece by piece, my puzzle year'],
            PuzzledTier::Single => ['One puzzle, and it counts'],
            PuzzledTier::Community => ['Part of a year of puzzling', 'Our community in 2026'],
        };

        foreach ($expected as $line) {
            // A line may wrap in two
            self::assertStringContainsString($line, implode(' ', $drawn));
        }

        $drawn = array_filter($drawn, static function (string $text) use ($expected): bool {
            foreach ($expected as $line) {
                if (str_contains($line, $text)) {
                    return false;
                }
            }

            return true;
        });

        self::assertSame([], array_values(array_diff($drawn, $allowed)));
        $canvas->clear();
    }

    #[DataProvider('styles')]
    public function testAStoryWithPicturesIsAJpegUnderTheLimit(PuzzledCardStyle $style): void
    {
        $facts = self::facts(PuzzledTier::Full, covers: 9);
        $bytes = self::noisyCovers(9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $style, 'de', $bytes);

        self::assertSame($style, $image->style);
        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        $pictures = $this->renderer()->decodedCovers($facts, $bytes);
        self::assertSafeZonesHoldOnlyTheBackground($canvas, $style, $pictures);
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
        $canvas->clear();
    }

    /**
     * @return iterable<string, array{PuzzledCardStyle}>
     */
    public static function styles(): iterable
    {
        foreach (PuzzledCardStyle::cases() as $style) {
            yield $style->value => [$style];
        }
    }

    /**
     * From my puzzles needs a picture: without one - none at all, or none that can be read - the card is Light
     */
    public function testFromMyPuzzlesWithoutAPictureIsLight(): void
    {
        $renderer = $this->renderer();

        foreach ([[], ['not an image', null]] as $covers) {
            foreach (PuzzledCardVariant::cases() as $variant) {
                $image = $renderer->draw(self::facts(PuzzledTier::Short, covers: count($covers)), $variant, PuzzledCardStyle::Covers, 'en', $covers);
                self::assertSame(PuzzledCardStyle::Light, $image->style);
                $canvas = self::decoded($image, $variant->width(), $variant->height());
                // Light's white, top left
                self::assertGreaterThan(245, $canvas->getImagePixelColor(10, 10)->getColor()['r']);
                self::assertTextsPass($image, $canvas, $variant);
                $canvas->clear();
            }
        }

        self::assertSame(PuzzledCardStyle::Light, PuzzledCardRenderer::drawnStyle(PuzzledCardStyle::Covers, false));
        self::assertSame(PuzzledCardStyle::Covers, PuzzledCardRenderer::drawnStyle(PuzzledCardStyle::Covers, true));
        self::assertSame(PuzzledCardStyle::Dark, PuzzledCardRenderer::drawnStyle(PuzzledCardStyle::Dark, false));
    }

    /**
     * White, pale yellow and light grey covers under white ink: the mesh's colours are held dark, every text keeps
     * 4.5:1 - the numbers on their frosted panel too
     */
    public function testFromMyPuzzlesKeepsWhiteInkReadableOnPaleCovers(): void
    {
        $pale = [];

        foreach (['#ffffff', '#fff6b0', '#e8e8e8', '#ffffff'] as $colour) {
            $cover = self::flat($colour);
            $cover->setImageFormat('jpeg');
            $pale[] = $cover->getImageBlob();
            $cover->clear();
        }

        foreach ([PuzzledTier::Full, PuzzledTier::Community] as $tier) {
            foreach (PuzzledCardVariant::cases() as $variant) {
                $image = $this->renderer()->draw(self::facts($tier, covers: 4), $variant, PuzzledCardStyle::Covers, 'en', $pale);
                self::assertSame(PuzzledCardStyle::Covers, $image->style);
                $canvas = self::decoded($image, $variant->width(), $variant->height());
                self::assertTextsPass($image, $canvas, $variant);
                $canvas->clear();
            }
        }
    }

    public function testThePuzzleIconIsTheSitesIcon(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../../templates/_puzzle_icon.html.twig');
        self::assertSame(1, preg_match('/<path d="([^"]+)"/', $template, $match));
        self::assertSame($match[1], PuzzledCardRenderer::PUZZLE_ICON);

        // Drawn as a line, not a filled blob: the middle of the piece stays empty
        $icon = PuzzledCardRenderer::puzzleIcon(240, PuzzledCardRenderer::CORAL);
        self::assertLessThan(0.05, $icon->getImagePixelColor(120, 120)->getColorValue(Imagick::COLOR_ALPHA));
        $icon->clear();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hardNames(): iterable
    {
        yield 'long name' => [self::LONG_NAME, 'en'];
        yield 'longer name' => [self::LONGER_NAME, 'en'];
        yield 'CJK name, English card' => [self::CJK_NAME, 'en'];
        yield 'CJK name, Japanese card' => [self::CJK_NAME, 'ja'];
        yield 'Cyrillic and Latin' => ['Ольга Řeháková', 'cs'];
        yield 'private: the code' => ['#PZPRIVATE', 'fr'];
    }

    #[DataProvider('hardNames')]
    public function testHardNamesFitWithoutBoxes(string $name, string $locale): void
    {
        $facts = self::facts(PuzzledTier::Full, name: $name);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, PuzzledCardStyle::Dark, $locale, []);
        $canvas = self::decoded($image, 1080, 1920);

        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
        // The name's lines: everything drawn before the brand
        $nameLines = [];

        foreach ($image->texts as $text) {
            if ($text->text === PuzzledCardRenderer::BRAND) {
                break;
            }

            $nameLines[] = $text;
        }

        self::assertNotSame([], $nameLines);
        self::assertLessThanOrEqual(2, count($nameLines));
        // Rejoined as written: a line broken after a hyphen (Hohenzollern-|Sigmaringen) takes no space
        $joined = (string) preg_replace('/([\-‐]) /u', '$1', implode(' ', array_map(static fn (PuzzledCardText $text): string => $text->text, $nameLines)));
        $last = $nameLines[count($nameLines) - 1];

        if (count($nameLines) === 2) {
            // Room between the name's second line and the title: ≥ 20 px of rows without ink (white on Dark)
            $brand = array_values(array_filter($image->texts, static fn (PuzzledCardText $text): bool => $text->text === PuzzledCardRenderer::BRAND))[0];
            $ink = [];

            for ($y = (int) $last->top; $y < (int) ($brand->top + $brand->height); $y++) {
                /** @var list<int> $row */
                $row = $canvas->exportImagePixels(PuzzledCardRenderer::STORY_SIDE, $y, 600, 1, 'R', Imagick::PIXEL_CHAR);
                $ink[$y] = $row !== [] && max($row) > 200;
            }

            $longest = 0;
            $run = 0;
            $seenInk = false;

            foreach ($ink as $hasInk) {
                $run = $hasInk ? 0 : $run + 1;
                $seenInk = $seenInk || $hasInk;
                $longest = $seenInk ? max($longest, $run) : $longest;
            }

            self::assertGreaterThanOrEqual(20, $longest, 'The name\'s second line runs into the title');
        }

        if ($name === self::LONG_NAME) {
            // Two lines (shrunk only as much as two lines need) and whole - nothing cut
            self::assertCount(2, $nameLines);
            self::assertGreaterThan(40.0, $last->size);
            self::assertFalse($last->shortened);
            self::assertSame($name, $joined);
        } elseif ($name === self::LONGER_NAME) {
            // Two lines, shrunk to the smallest size, only then shortened at a word boundary - never mid-word, never
            // after a hyphen or a short word ("Hohenzollern-…", "von…")
            self::assertCount(2, $nameLines);
            self::assertTrue($last->shortened);
            self::assertSame(40.0, $last->size);
            self::assertStringEndsWith('…', $last->text);
            $kept = mb_substr($joined, 0, -1);
            self::assertTrue(str_starts_with($name, $kept), "\"{$joined}\" is not the start of the name");
            self::assertContains(mb_substr($name, mb_strlen($kept), 1), [' ', '-'], "\"{$joined}\" cuts a word");
            self::assertDoesNotMatchRegularExpression('/[\-‐]$/u', $kept);
            self::assertFalse(PuzzledCardFonts::isGlue((string) preg_replace('/^.*[ \-]/u', '', $kept)), "\"{$joined}\" ends with a short word");
        } else {
            self::assertCount(1, $nameLines);
            self::assertFalse($last->shortened);
            self::assertSame($name, $last->text);
        }

        $canvas->clear();
    }

    public function testCharactersNoFontHasAreLeftOutNeverBoxes(): void
    {
        self::assertSame(['😀'], PuzzledCardFonts::missing('Jan 😀', PuzzledCardFonts::BOLD));
        self::assertSame([['Jan ok', self::rubik('Bold')]], PuzzledCardFonts::runs('Jan 😀 ok', PuzzledCardFonts::BOLD));
        self::assertSame([], PuzzledCardFonts::missing(self::CJK_NAME . ' Ølga Ž ž ß', PuzzledCardFonts::BOLD));
        // ICU's narrow no-break space (fr, cs grouping) is drawn as Rubik's no-break space
        self::assertSame([], PuzzledCardFonts::missing("12\u{202F}300", PuzzledCardFonts::BLACK));
    }

    public function testEveryCardStringOfEveryLocaleHasItsGlyphs(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $checked = 0;

        foreach (self::LOCALES as $locale) {
            foreach ($translator->getCatalogue($locale)->all('messages') as $key => $text) {
                if (str_starts_with((string) $key, 'puzzled.card.') === false && $key !== 'puzzled.story.community.podium' && preg_match('/^puzzled\.personality\.[a-z_]+\.name$/', (string) $key) !== 1) {
                    continue;
                }

                self::assertIsString($text);

                foreach ([PuzzledCardFonts::REGULAR, PuzzledCardFonts::MEDIUM, PuzzledCardFonts::SEMIBOLD, PuzzledCardFonts::BOLD, PuzzledCardFonts::EXTRABOLD, PuzzledCardFonts::BLACK] as $weight) {
                    self::assertSame([], PuzzledCardFonts::missing($text, $weight), "{$locale} {$key}: no font has these characters");
                }

                $checked++;
            }
        }

        self::assertGreaterThan(10, $checked);
    }

    public function testAPrivatePlayersCodeIsShownOnceAsTheName(): void
    {
        $facts = self::facts(PuzzledTier::Full, name: '#PZCARD');
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, PuzzledCardStyle::Light, 'en', []);
        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);

        self::assertSame('#PZCARD', $drawn[0]);
        self::assertContains(PuzzledCardRenderer::SITE, $drawn);
        self::assertCount(1, array_filter($drawn, static fn (string $text): bool => str_contains($text, 'PZCARD')));
    }

    /**
     * The share step's preview alt: the card's bold line and its numbers as plain text - without the card's "≈"
     */
    public function testTheCardDescribesItselfAsText(): void
    {
        $renderer = $this->renderer();

        $full = $renderer->describe(self::facts(PuzzledTier::Full), 'en');
        self::assertSame('The Metronome. Puzzles in 11 of the 12 months', $full['line']);
        self::assertSame('1,234 puzzles, 1,246,345 pieces, 1,234 hours on the clock', $full['numbers']);

        self::assertSame('The Metronome. Month after month, keeping the rhythm', $renderer->describe(self::facts(PuzzledTier::Full, reason: false), 'en')['line']);
        self::assertSame('Piece by piece, my puzzle year', $renderer->describe(self::facts(PuzzledTier::Short), 'en')['line']);
        self::assertSame('メトロノーム。12か月のうち11か月でパズル', $renderer->describe(self::facts(PuzzledTier::Full), 'ja')['line']);

        $community = $renderer->describe(self::facts(PuzzledTier::Community), 'ja');
        self::assertStringNotContainsString('≈', $full['numbers']);
        self::assertStringContainsString('6,789', $community['numbers']);
        self::assertStringContainsString('、', $community['numbers']);
    }

    public function testEveryTabCarriesItsOwnPicture(): void
    {
        $geometry = new JigsawGeometry();
        $coral = self::flat('#ff0000');
        $blue = self::flat('#0000ff');
        $cell = 200;

        foreach ([3, 11, 12345] as $seed) {
            $mosaic = $this->renderer()->jigsawMosaic([$coral, $blue], 2, 1, $cell, $seed);
            self::assertSame(2 * $cell, $mosaic->getImageWidth());

            // The one inner edge: +1 bulges into the right piece (the left piece's tab), -1 into the left one
            $sign = $geometry->edges(2, 1, $seed)['v'][1][0];
            $inTab = $sign === 1 ? (int) round($cell * 1.12) : (int) round($cell * 0.88);
            $pixel = $mosaic->getImagePixelColor($inTab, intdiv($cell, 2))->getColor();
            $owner = $sign === 1 ? 'left (red)' : 'right (blue)';
            self::assertSame($sign === 1 ? 255 : 0, (int) $pixel['r'], "seed {$seed}: the tab at x {$inTab} is not its own piece's picture ({$owner})");
            self::assertSame($sign === 1 ? 0 : 255, (int) $pixel['b'], "seed {$seed}: the tab at x {$inTab} is not its own piece's picture ({$owner})");

            // Away from the tab each piece is its own picture
            self::assertSame(255, (int) $mosaic->getImagePixelColor(intdiv($cell, 2), 20)->getColor()['r']);
            self::assertSame(255, (int) $mosaic->getImagePixelColor($cell + intdiv($cell, 2), 20)->getColor()['b']);
            $mosaic->clear();
        }

        $coral->clear();
        $blue->clear();
    }

    public function testEveryCoverIsAPieceAndTheGridSpansTheColumn(): void
    {
        // Every cover a piece, never an empty place: as many places as covers, or one more with a double-wide piece -
        // in the Story's flat band, a tall box and the og's square choice
        foreach (range(1, 9) as $covers) {
            foreach ([[908.0, 441.0], [908.0, 480.0], [908.0, 700.0], [470.0, 470.0]] as [$width, $height]) {
                [$cols, $rows] = PuzzledCardRenderer::storyGrid($covers, $width, $height);
                $wide = PuzzledCardRenderer::wideCells($covers, $cols, $rows);
                self::assertSame($covers, $cols * $rows - count($wide), "{$covers} covers in {$width} × {$height}: {$cols}×{$rows}");
                [$cellWidth, $cellHeight] = PuzzledCardRenderer::gridCells($cols, $rows, $width, $height);
                self::assertGreaterThanOrEqual(0.79, $cellWidth / $cellHeight, "{$cols}×{$rows} too tall a piece");
                self::assertLessThanOrEqual(1.51, $cellWidth / $cellHeight, "{$cols}×{$rows} too flat a piece");
                self::assertLessThanOrEqual($height + 0.01, $rows * $cellHeight);

                if ($wide !== []) {
                    self::assertLessThanOrEqual(2.11, 2 * $cellWidth / $cellHeight, "{$covers} covers: the double-wide piece crops its cover to a strip");
                }
            }
        }

        // The Story's band: every grid (no covers: the 3 × 2 of tints; one cover is one big piece, centred) spans the
        // column exactly
        foreach ([0, ...range(2, 9)] as $covers) {
            [$cols, $rows] = PuzzledCardRenderer::storyGrid($covers, 908.0, 480.0);
            [$cellWidth] = PuzzledCardRenderer::gridCells($cols, $rows, 908.0, 480.0);
            self::assertEqualsWithDelta(908.0, $cols * $cellWidth, 0.5, "{$covers} covers: {$cols}×{$rows} does not span the column");
        }

        self::assertSame([4, 1], PuzzledCardRenderer::storyGrid(4, 908.0, 480.0));
        self::assertSame([3, 2], PuzzledCardRenderer::storyGrid(6, 908.0, 480.0));
        // The og shows 5 covers as 3 + 2
        self::assertSame([3, 2], PuzzledCardRenderer::storyGrid(5, 470.0, 470.0));
        self::assertSame([[0, 1]], PuzzledCardRenderer::wideCells(5, 3, 2));
    }

    public function testADoubleWidePieceIsOnePicture(): void
    {
        $colours = ['#ff0000', '#00ff00', '#0000ff', '#ffff00', '#00ffff'];
        $pictures = array_map(self::flat(...), $colours);
        $mosaic = $this->renderer()->jigsawMosaic($pictures, 3, 2, 200, 7, wide: [[0, 1]]);

        // Where the cut between the bottom row's first two cells would run: the 4th picture (yellow), no seam
        $pixel = $mosaic->getImagePixelColor(200, 300)->getColor();
        self::assertSame([255, 255, 0], [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']]);
        // The 5th picture takes the last cell
        $pixel = $mosaic->getImagePixelColor(500, 300)->getColor();
        self::assertSame([0, 255, 255], [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']]);

        $mosaic->clear();
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
    }

    /**
     * Light's coral text (the year in the title) reaches 4:1 on white and 3.5:1 on the Story's glows wherever the title
     * lies (worst 5 %; nowhere under 3:1); the brand coral (2.8:1) stays an accent
     */
    public function testLightsCoralTextIsDeepEnough(): void
    {
        $coral = PuzzledCardRenderer::rgb(PuzzledCardRenderer::TEXT_CORAL);
        self::assertGreaterThanOrEqual(4.0, PuzzledCardRenderer::contrast($coral, [255, 255, 255]));
        self::assertSame(PuzzledCardRenderer::TEXT_CORAL, PuzzledCardRenderer::palette(PuzzledCardStyle::Light)['year']);

        $image = $this->renderer()->draw(self::facts(PuzzledTier::Full), PuzzledCardVariant::Story, PuzzledCardStyle::Light, 'en', []);
        $titles = array_values(array_filter($image->texts, static fn (PuzzledCardText $text): bool => $text->text === PuzzledCardRenderer::BRAND));
        self::assertCount(1, $titles);
        $title = $titles[0];
        $background = PuzzledCardBackdrop::draw(PuzzledCardStyle::Light, PuzzledCardVariant::Story);
        $contrasts = [];

        for ($y = (int) $title->top; $y < $title->top + $title->height; $y += 4) {
            for ($x = (int) $title->x; $x < $title->x + $title->width; $x += 8) {
                $pixel = $background->getImagePixelColor($x, $y)->getColor();
                $contrasts[] = PuzzledCardRenderer::contrast($coral, [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']]);
            }
        }

        $background->clear();
        sort($contrasts);
        self::assertGreaterThanOrEqual(3.5, $contrasts[(int) floor(count($contrasts) * 0.05)]);
        self::assertGreaterThanOrEqual(3.0, $contrasts[0]);
    }

    /**
     * From my puzzles is a mesh of the covers' own colours: two to six of them, every one dark enough for white ink,
     * one hue family, the same covers always the same colours - for colourful, very light, very dark, grey and single
     * dull covers
     */
    public function testFromMyPuzzlesIsAMeshOfTheCoversColours(): void
    {
        $sets = [
            'colourful' => ['#e63946', '#2a9d8f', '#f4a261', '#457b9d', '#9b5de5'],
            'very light' => ['#ffffff', '#fff8ee', '#f2f6ff'],
            'very dark' => ['#05060a', '#1a1020', '#101a14'],
            'grey' => ['#cccccc', '#555555', '#888888'],
            'one grey-blue' => ['#8796aa'],
            'yellow only' => ['#ffd400', '#e8b100'],
        ];

        foreach ($sets as $name => $colours) {
            $pictures = array_map(self::flat(...), $colours);
            $palette = PuzzledCardBackdrop::palette($pictures);
            self::assertGreaterThanOrEqual(2, count($palette), "{$name}: too few colours");
            self::assertLessThanOrEqual(6, count($palette), "{$name}: too many colours");
            self::assertSame($palette, PuzzledCardBackdrop::palette($pictures), "{$name}: not the same twice");

            foreach ($palette as $rgb) {
                $ink = array_map(static fn (float $channel): int => (int) round($channel * 255), $rgb);
                self::assertGreaterThanOrEqual(5.9, PuzzledCardRenderer::contrast([255, 255, 255], $ink), "{$name}: a colour too light for white ink");
            }

            array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
        }

        // ONE hue family, never through mud: a red, a teal, an orange, a blue and a violet give the strongest hue and its
        // neighbours within 60° - none of them olive, khaki or brown (50-150° held dark)
        foreach (['colourful', 'yellow only'] as $name) {
            $hues = array_map(static fn (array $rgb): float => PuzzledCardBackdrop::oklch($rgb)[2], PuzzledCardBackdrop::palette(array_map(self::flat(...), $sets[$name])));
            self::assertGreaterThanOrEqual(2, count($hues));

            foreach ($hues as $hue) {
                self::assertLessThanOrEqual(60.5, PuzzledCardBackdrop::apart($hue, $hues[0]), "{$name}: {$hue}° is not of the family of {$hues[0]}°");
                self::assertFalse($hue >= 50 && $hue < 150, "{$name}: {$hue}° is mud held dark");
            }
        }
    }

    /**
     * The mesh's darkest stop is a deep version of the family's coolest hue, never a red (held that dark a red is brick
     * or brown): a red family's ground turns towards plum
     */
    public function testTheMeshGroundIsNeverARed(): void
    {
        self::assertEqualsWithDelta(323.2, PuzzledCardBackdrop::groundHue(358.0), 0.5);
        self::assertEqualsWithDelta(255.0, PuzzledCardBackdrop::groundHue(255.0), 0.01);

        foreach ([0.0, 15.0, 35.0, 49.0, 345.0, 350.0] as $red) {
            $ground = PuzzledCardBackdrop::groundHue($red);
            self::assertFalse($ground >= 345 || $ground < 50, sprintf('%.0f° stays a red (%.0f°)', $red, $ground));
        }

        // A red-only set: the Story's darkest corner (the ground, far from every glow) is no red
        $reds = array_map(self::flat(...), ['#e63946', '#c0392b', '#d62839']);
        $mesh = PuzzledCardBackdrop::draw(PuzzledCardStyle::Covers, PuzzledCardVariant::Story, $reds);
        $pixel = $mesh->getImagePixelColor(1060, 1900)->getColor();
        $hue = PuzzledCardBackdrop::oklch([$pixel['r'] / 255, $pixel['g'] / 255, $pixel['b'] / 255])[2];
        self::assertFalse($hue >= 345 || $hue < 50, sprintf('the darkest corner is a red (%.0f°)', $hue));
        $mesh->clear();
        array_map(static fn (Imagick $picture): bool => $picture->clear(), $reds);
    }

    /**
     * A space-grouped figure (cs, fr) is drawn with a wide gap - two no-break spaces - so "351 708" never reads
     * "351708" in the heavy weight; the alt text keeps the locale's own grouping
     */
    public function testSpaceGroupedFiguresGetAWideGap(): void
    {
        foreach (['cs', 'fr'] as $locale) {
            $image = $this->renderer()->draw(self::facts(PuzzledTier::Community), PuzzledCardVariant::Story, PuzzledCardStyle::Light, $locale, []);
            $figures = array_values(array_filter($image->texts, static fn (PuzzledCardText $text): bool => preg_match('/^[\d\x{00A0}]+$/u', $text->text) === 1 && preg_match('/\d\x{00A0}/u', $text->text) === 1));
            self::assertNotSame([], $figures, "{$locale}: no grouped figure drawn");

            foreach ($figures as $figure) {
                self::assertMatchesRegularExpression('/^\d{1,3}(\x{00A0}\x{00A0}\d{3})+$/u', $figure->text, "{$locale}: {$figure->text}");
            }

            self::assertDoesNotMatchRegularExpression('/\x{00A0}\x{00A0}/u', $this->renderer()->describe(self::facts(PuzzledTier::Community), $locale)['numbers']);
        }

        // Only a gap between two digits is kept: any other no-break space folds into a breakable one, as before
        self::assertSame("351\u{00A0}\u{00A0}708", PuzzledCardFonts::normalize("351\u{00A0}\u{00A0}708"));
        self::assertSame('Puzzled 2026 : à vous', PuzzledCardFonts::normalize("Puzzled\u{00A0}2026\u{00A0}:\u{00A0}à vous"));
    }

    public function testLinesBreakLikePeopleWrite(): void
    {
        $width = PuzzledCardFonts::width('Piece by piece, my puzzle', PuzzledCardFonts::BOLD, 52);

        // Balanced: never one word alone on the second line
        $lines = PuzzledCardFonts::wrap('Piece by piece, my puzzle year', PuzzledCardFonts::BOLD, 52, $width, 2);
        self::assertCount(2, $lines);
        self::assertStringContainsString(' ', $lines[1]);

        // Japanese: between characters, but never a line starting with small kana, ー or closing punctuation
        $japanese = 'パズルのコンテストでチャレンジャーになった。「ありがとう」と言った。';

        foreach ([180, 230, 300, 360] as $maxWidth) {
            $lines = PuzzledCardFonts::lines($japanese, PuzzledCardFonts::BOLD, 40, $maxWidth);
            self::assertSame($japanese, implode('', $lines));

            foreach ($lines as $index => $line) {
                self::assertDoesNotMatchRegularExpression('/^[ぁぃぅぇぉっゃゅょァィゥェォッャュョー、。」』）]/u', $line, "line {$index} at {$maxWidth} px: {$line}");
                self::assertDoesNotMatchRegularExpression('/[「『（]$/u', $line, "line {$index} at {$maxWidth} px: {$line}");
            }
        }

        // A name is shortened at a word boundary: never after a hyphen, never after a short word
        foreach ([500, 700, 900] as $maxWidth) {
            $name = PuzzledCardFonts::ellipsize(self::LONG_NAME, PuzzledCardFonts::BOLD, 40, $maxWidth);
            self::assertMatchesRegularExpression('/^Maximiliane( Alexandra)?( von Hohenzollern)?…$/u', $name, "at {$maxWidth} px");
        }

        // No short word is left at a line's end (a no-break space after it, as people write) - in every locale
        $texts = [
            'Pieza a pieza, mi año de puzzles',
            'Parte de un año de puzzles',
            'Au cœur d’une année de puzzles',
            'Puzzleur du week-end',
            'minutes on the clock',
            'hodiny na stopkách',
            'Ein Puzzle – und das zählt',
            'Součást roku plného puzzlí',
        ];

        foreach ($texts as $text) {
            $full = PuzzledCardFonts::width($text, PuzzledCardFonts::BOLD, 52);

            foreach ([0.7, 0.85] as $share) {
                $lines = PuzzledCardFonts::lines($text, PuzzledCardFonts::BOLD, 52, $full * $share);
                self::assertSame(preg_replace('/\s+/u', '', $text), preg_replace('/\s+/u', '', implode('', $lines)), "{$text}: lost letters");

                foreach (array_slice($lines, 0, -1) as $line) {
                    $lastWord = (string) preg_replace('/^.*[ \-]/u', '', $line);
                    self::assertFalse(PuzzledCardFonts::isGlue($lastWord), "\"{$text}\" at {$share}: \"{$line}\" ends with a short word");
                    self::assertStringEndsNotWith('-', $line, "\"{$text}\" at {$share}: \"{$line}\" (week-|end)");
                }
            }
        }

        // A text of short words only still breaks - between words, never inside one
        $lines = PuzzledCardFonts::lines('a la de un en el y mi tu', PuzzledCardFonts::BOLD, 52, PuzzledCardFonts::width('a la de un', PuzzledCardFonts::BOLD, 52));
        self::assertGreaterThan(1, count($lines));
        self::assertSame('a la de un en el y mi tu', implode(' ', $lines));
    }

    /**
     * @return iterable<string, array{PuzzledPersonality, string}>
     */
    public static function personalitiesAndLocales(): iterable
    {
        foreach (PuzzledPersonality::cases() as $personality) {
            foreach (self::LOCALES as $locale) {
                yield "{$personality->value}, {$locale}" => [$personality, $locale];
            }
        }
    }

    /**
     * Every personality's name in every locale fits both cards whole - shrunk at most to the smallest size, in at most
     * two lines, never with an ellipsis (de "Wochenend-Puzzler", "Puzzler ohne Vorlage" are the tightest)
     */
    #[DataProvider('personalitiesAndLocales')]
    public function testEveryPersonalityNameFitsWhole(PuzzledPersonality $personality, string $locale): void
    {
        $renderer = $this->renderer();
        $layout = $renderer->personalityLayout(self::facts(PuzzledTier::Full, personality: $personality), $locale);
        $expected = self::getContainer()->get(TranslatorInterface::class)->trans('puzzled.personality.' . $personality->value . '.name', locale: $locale);

        foreach (['story' => $layout['story'], 'og' => $layout['og']] as $card => [$size, $lines]) {
            self::assertNotSame([], $lines, "{$card}: nothing drawn");
            self::assertLessThanOrEqual(2, count($lines), "{$card}: \"{$expected}\" takes more than two lines");

            foreach ($lines as $line) {
                self::assertStringEndsNotWith('…', $line, "{$card}: \"{$expected}\" was cut at {$size} px");
            }

            // Every letter is there (lines are split at spaces or between characters)
            self::assertSame(
                preg_replace('/\s+/u', '', PuzzledCardFonts::normalize($expected)),
                preg_replace('/\s+/u', '', implode('', $lines)),
                "{$card}: \"{$expected}\" lost letters",
            );
        }

        // The og's text column is wide enough: one line, never under OG_MIN_TEXT ("Wochenend- / Puzzler" was a mid-phrase
        // break)
        [$ogSize, $ogLines] = $layout['og'];
        self::assertCount(1, $ogLines, "og: \"{$expected}\" breaks into " . implode(' / ', $ogLines));
        self::assertGreaterThanOrEqual(PuzzledCardRenderer::OG_MIN_TEXT, $ogSize);
    }

    /**
     * The og's kickers ("My puzzle personality", "Our community in 2026") are one line in every locale, at
     * OG_MIN_TEXT px or more
     */
    public function testTheOgKickersAreOneLine(): void
    {
        $renderer = $this->renderer();
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (self::LOCALES as $locale) {
            foreach ([PuzzledTier::Full, PuzzledTier::Community] as $tier) {
                $kicker = $tier === PuzzledTier::Full
                    ? $translator->trans('puzzled.card.personality', locale: $locale)
                    : $translator->trans('puzzled.card.community_numbers', ['%year%' => 2026], locale: $locale);
                $image = $renderer->draw(self::facts($tier), PuzzledCardVariant::Og, PuzzledCardStyle::Light, $locale, []);
                $drawn = array_values(array_filter($image->texts, static fn (PuzzledCardText $text): bool => $text->text === PuzzledCardFonts::normalize($kicker)));

                self::assertCount(1, $drawn, "{$locale} {$tier->value}: \"{$kicker}\" is not one line");
                self::assertGreaterThanOrEqual(PuzzledCardRenderer::OG_MIN_TEXT, $drawn[0]->size);
            }
        }
    }

    /**
     * Every personality's why line in every locale, for every plural form and 4-digit figures, and its line when there
     * is no count: whole on both cards - at most two lines, never cut, no letter lost, the Story's at 32 px or more,
     * the og's at OG_MIN_TEXT px or more; one line while it fits at that smallest size (a low row keeps the covers
     * big, and Japanese is never broken between two characters)
     */
    #[DataProvider('personalitiesAndLocales')]
    public function testEveryWhyLineFitsWhole(PuzzledPersonality $personality, string $locale): void
    {
        $renderer = $this->renderer();
        $reasons = [null, new RecapPersonalityReason(1, 40), new RecapPersonalityReason(3, 40), new RecapPersonalityReason(7, 40), new RecapPersonalityReason(11, 12), new RecapPersonalityReason(12, 12), new RecapPersonalityReason(22, 40), new RecapPersonalityReason(1234, 1500)];

        foreach ($reasons as $reason) {
            $facts = self::facts(PuzzledTier::Full, personality: $personality, reason: $reason ?? false);
            $expected = $renderer->why($facts, $locale);
            self::assertNotNull($expected);
            self::assertDoesNotMatchRegularExpression('/%[a-z]+%/', $expected, "{$locale}: a placeholder left in \"{$expected}\"");
            $layout = $renderer->personalityLayout($facts, $locale);

            foreach (['story' => [$layout['storyWhy'], 32.0, 650.0], 'og' => [$layout['ogWhy'], PuzzledCardRenderer::OG_MIN_TEXT, 462.0]] as $card => [$why, $floor, $column]) {
                self::assertNotNull($why, "{$card}: no why line");
                [$size, $lines] = $why;
                $label = sprintf('%s %s: "%s"', $card, $locale, $expected);
                self::assertNotSame([], $lines, "{$label}: nothing drawn");
                self::assertLessThanOrEqual(2, count($lines), "{$label} takes more than two lines");
                self::assertGreaterThanOrEqual($floor, $size, "{$label} shrank to {$size} px");

                foreach ($lines as $line) {
                    self::assertStringEndsNotWith('…', $line, "{$label} was cut");
                }

                self::assertSame(
                    preg_replace('/\s+/u', '', PuzzledCardFonts::normalize($expected)),
                    preg_replace('/\s+/u', '', implode('', $lines)),
                    "{$label} lost letters",
                );

                // personalityLayout() lays out in SemiBold (the Colour style's weight, the widest)
                if (PuzzledCardFonts::width($expected, PuzzledCardFonts::SEMIBOLD, $floor) <= $column) {
                    self::assertCount(1, $lines, "{$label} takes two lines though it fits one");
                }
            }
        }
    }

    /**
     * The why line: the owner's own count when above 0 (formatted like the panel's figures), else the personality's
     * line; only the full tier, never "you"
     */
    public function testTheWhyLineIsTheOwnersReasonElseTheLine(): void
    {
        $renderer = $this->renderer();

        self::assertSame('Puzzles in 11 of the 12 months', $renderer->why(self::facts(PuzzledTier::Full), 'en'));
        self::assertSame('Puzzles in every month of the year', $renderer->why(self::facts(PuzzledTier::Full, reason: new RecapPersonalityReason(12, 12)), 'en'));
        self::assertSame('Month after month, keeping the rhythm', $renderer->why(self::facts(PuzzledTier::Full, reason: false), 'en'));
        self::assertSame('Month after month, keeping the rhythm', $renderer->why(self::facts(PuzzledTier::Full, reason: new RecapPersonalityReason(0, 40)), 'en'));
        self::assertSame('1,234 of 1,500 puzzles at events', $renderer->why(self::facts(PuzzledTier::Full, personality: PuzzledPersonality::EventRegular, reason: new RecapPersonalityReason(1234, 1500)), 'en'));
        self::assertSame('1 of 40 puzzles at an event', $renderer->why(self::facts(PuzzledTier::Full, personality: PuzzledPersonality::EventRegular, reason: new RecapPersonalityReason(1, 40)), 'en'));
        self::assertSame('68% of puzzles at the weekend', $renderer->why(self::facts(PuzzledTier::Full, personality: PuzzledPersonality::Weekender, reason: new RecapPersonalityReason(27, 40)), 'en'));
        self::assertSame("3 z mých 40 puzzlí byla na akcích", $renderer->why(self::facts(PuzzledTier::Full, personality: PuzzledPersonality::EventRegular, reason: new RecapPersonalityReason(3, 40)), 'cs'));

        foreach ([PuzzledTier::Short, PuzzledTier::Single, PuzzledTier::Community] as $tier) {
            $facts = self::facts($tier, reason: new RecapPersonalityReason(3, 4));
            self::assertNull($renderer->why($facts, 'en'));
            self::assertNull($renderer->personalityLayout($facts, 'en')['storyWhy']);
        }

        // Written for whoever sees the card: never "you"/"your" (en), "tvůj/tvých" (cs), "dein/du" (de)
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (['en' => '/\byour?\b/i', 'cs' => '/\btv(ůj|ých|oje|é)\b|\bty\b/iu', 'de' => '/\b(du|dein\w*)\b/iu', 'es' => '/\b(tus?|tú)\b/iu', 'fr' => '/\b(vous|vos|votre)\b/iu', 'ja' => '/あなた/u'] as $locale => $you) {
            foreach ($translator->getCatalogue($locale)->all('messages') as $key => $text) {
                if (preg_match('/^puzzled\.card\.(reason|line)\./', (string) $key) === 1) {
                    self::assertIsString($text);
                    self::assertDoesNotMatchRegularExpression($you, $text, "{$locale} {$key} speaks to the viewer");
                }
            }
        }
    }

    /**
     * Every locale's longest why line in Colour - the only style whose small text is SemiBold, so its lines are the
     * widest (Light, Dark and From my puzzles lay the texts out alike) - and the tallest identity row (fr event_regular,
     * whose name takes two lines: "Habitué / des événements") in every style, for their backgrounds, contrast, safe
     * zones and file sizes (From my puzzles with 9 noisy covers)
     *
     * @return iterable<string, array{string, PuzzledCardStyle, null|PuzzledPersonality}>
     */
    public static function localesAndStyles(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield "{$locale}, colour" => [$locale, PuzzledCardStyle::Colour, null];
        }

        foreach (PuzzledCardStyle::cases() as $style) {
            yield "fr, {$style->value}, the tallest row" => ['fr', $style, PuzzledPersonality::EventRegular];
        }
    }

    /**
     * The longest why line of each locale (4-digit figures, the personality whose line is widest) under a two-line
     * name, in every style (9 covers on From my puzzles, the tints on the others), on both cards: inside its box, out
     * of the Story's safe zones, inside the og, every contrast
     */
    #[DataProvider('localesAndStyles')]
    public function testTheLongestWhyLinePassesTheImageChecks(string $locale, PuzzledCardStyle $style, null|PuzzledPersonality $personality): void
    {
        $renderer = $this->renderer();
        $reason = new RecapPersonalityReason(1234, 1500);
        $longest = [-1.0, PuzzledPersonality::Steady];

        foreach (PuzzledPersonality::cases() as $candidate) {
            $layout = $renderer->personalityLayout(self::facts(PuzzledTier::Full, personality: $candidate, reason: $reason), $locale);
            self::assertNotNull($layout['storyWhy']);
            self::assertNotNull($layout['ogWhy']);
            [$size, $lines] = $layout['storyWhy'];
            $widest = 0.0;

            foreach ($lines as $line) {
                $widest = max($widest, PuzzledCardFonts::width($line, PuzzledCardFonts::MEDIUM, $size));
            }

            // Most lines first (the Story's, then the og's), then the widest
            $score = count($lines) * 1000 + count($layout['ogWhy'][1]) * 100 + $widest / 10;

            if ($score > $longest[0]) {
                $longest = [$score, $candidate];
            }
        }

        $covers = $style === PuzzledCardStyle::Covers ? 9 : 0;
        $facts = self::facts(PuzzledTier::Full, name: self::LONG_NAME, covers: $covers, personality: $personality ?? $longest[1], reason: $reason);
        $why = $renderer->why($facts, $locale);
        $bytes = self::noisyCovers($covers);

        foreach (PuzzledCardVariant::cases() as $variant) {
            $image = $renderer->draw($facts, $variant, $style, $locale, $bytes);
            $canvas = self::decoded($image, $variant->width(), $variant->height());
            self::assertTextsPass($image, $canvas, $variant);
            self::assertLessThan($variant === PuzzledCardVariant::Og ? PuzzledCardRenderer::OG_MAX_BYTES : PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

            if ($variant === PuzzledCardVariant::Story) {
                $pictures = $renderer->decodedCovers($facts, $bytes);
                self::assertSafeZonesHoldOnlyTheBackground($canvas, $image->style, $pictures);
                array_map(static fn (Imagick $picture): bool => $picture->clear(), $pictures);
            }

            $drawn = implode('', array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts));
            self::assertStringContainsString((string) preg_replace('/\s+/u', '', PuzzledCardFonts::normalize((string) $why)), (string) preg_replace('/\s+/u', '', $drawn), "{$variant->value}: the why line is not drawn");
            $canvas->clear();
        }
    }

    public function testAMissingPersonalityIconIsThePuzzleIcon(): void
    {
        $renderer = $this->renderer();

        self::assertNotNull($renderer->emblemFile(PuzzledPersonality::Steady));
        self::assertNull($renderer->emblemFile(PuzzledPersonality::Zen));
        self::assertNull($renderer->emblemFile(null));

        // Both draw (and pass the checks)
        foreach ([PuzzledPersonality::Steady, PuzzledPersonality::Zen] as $personality) {
            $image = $renderer->draw(self::facts(PuzzledTier::Full, personality: $personality), PuzzledCardVariant::Story, PuzzledCardStyle::Colour, 'en', []);
            $canvas = self::decoded($image, 1080, 1920);
            self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
            $canvas->clear();
        }
    }

    public function testAnUnreadableCoverIsAColourTile(): void
    {
        $facts = self::facts(PuzzledTier::Short, covers: 3);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Og, PuzzledCardStyle::Covers, 'en', ['not an image', null, self::noisyCovers(1)[0]]);

        self::assertSame('image/jpeg', $image->mimeType);
        // One picture is enough for From my puzzles
        self::assertSame(PuzzledCardStyle::Covers, $image->style);
        self::decoded($image, 1200, 630)->clear();
    }

    private static function flat(string $colour): Imagick
    {
        $picture = new Imagick();
        $picture->newImage(800, 600, new ImagickPixel($colour));
        $picture->setImageColorspace(Imagick::COLORSPACE_SRGB);

        return $picture;
    }

    private function renderer(): PuzzledCardRenderer
    {
        $container = self::getContainer();
        assert(self::$emblemDirectory !== null);

        return new PuzzledCardRenderer(
            $container->get(ImageManager::class),
            new JigsawGeometry(),
            $container->get(TranslatorInterface::class),
            new NullLogger(),
            self::$emblemDirectory,
        );
    }

    private static function facts(
        PuzzledTier $tier,
        string $name = 'Věra Příkladová',
        int $covers = 0,
        PuzzledPersonality $personality = PuzzledPersonality::Steady,
        null|false|RecapPersonalityReason $reason = null,
    ): PuzzledCardFacts {
        // null: the full tier's everyday reason (11 of the 12 months); false: none (the card says the line)
        $reason ??= $tier === PuzzledTier::Full ? new RecapPersonalityReason(11, 12) : null;

        $solves = match ($tier) {
            PuzzledTier::Full => 1234,
            PuzzledTier::Short => 3,
            PuzzledTier::Single => 1,
            PuzzledTier::Community => 0,
        };

        return new PuzzledCardFacts(
            playerId: '018d0000-0000-0000-0000-000000000001',
            year: 2026,
            tier: $tier,
            name: $name,
            code: '#PZCARD',
            personality: $tier === PuzzledTier::Full ? $personality : null,
            solves: $solves,
            pieces: $solves * 1000 + 12345,
            seconds: $tier === PuzzledTier::Single ? 2400 : 3600 * 1234,
            activeDays: min(365, $solves),
            covers: array_map(static fn (int $index): string => "puzzles/test-{$index}.jpg", $covers > 0 ? range(1, $covers) : []),
            colours: [],
            communityPuzzlers: 6789,
            communitySolves: 123456,
            communityPieces: 98765432,
            personalityReason: $reason === false ? null : $reason,
        );
    }

    /**
     * Noise is the worst case for both encoders - real covers come out smaller. Made once per process: a plasma with
     * noise took ~0.2 s, and the image checks asked for 9 of them per card - a third of this class's time.
     *
     * @return list<string>
     */
    private static function noisyCovers(int $count): array
    {
        while (count(self::$noisyCovers) < $count) {
            $cover = new Imagick();
            $cover->newPseudoImage(1000, 750, 'plasma:fractal');
            $cover->addNoiseImage(Imagick::NOISE_GAUSSIAN);
            $cover->setImageFormat('jpeg');
            self::$noisyCovers[] = $cover->getImageBlob();
            $cover->clear();
        }

        return array_slice(self::$noisyCovers, 0, $count);
    }

    private static function decoded(PuzzledCardImage $image, int $width, int $height): Imagick
    {
        $canvas = new Imagick();
        $canvas->readImageBlob($image->content);
        self::assertSame($width, $canvas->getImageWidth());
        self::assertSame($height, $canvas->getImageHeight());

        return $canvas;
    }

    /**
     * Instagram's profile bar covers the top SAFE_TOP px of a Story, its reply bar the bottom SAFE_BOTTOM px: every
     * sampled pixel there is the style's background (From my puzzles: the mesh of those covers)
     *
     * @param list<Imagick> $pictures
     */
    private static function assertSafeZonesHoldOnlyTheBackground(Imagick $canvas, PuzzledCardStyle $style, array $pictures): void
    {
        $background = PuzzledCardBackdrop::draw($style, PuzzledCardVariant::Story, $pictures);
        $height = $canvas->getImageHeight();
        $rows = [...range(0, PuzzledCardRenderer::SAFE_TOP - 1, 4), ...range($height - PuzzledCardRenderer::SAFE_BOTTOM, $height - 1, 4)];
        $worst = ['deviation' => 0, 'at' => ''];

        foreach ($rows as $y) {
            /** @var list<int> $drawn */
            $drawn = $canvas->exportImagePixels(0, $y, $canvas->getImageWidth(), 1, 'RGB', Imagick::PIXEL_CHAR);
            /** @var list<int> $expected */
            $expected = $background->exportImagePixels(0, $y, $canvas->getImageWidth(), 1, 'RGB', Imagick::PIXEL_CHAR);

            for ($i = 0, $count = count($drawn); $i < $count; $i += 3 * 5) {
                for ($channel = 0; $channel < 3; $channel++) {
                    $deviation = abs(($expected[$i + $channel] ?? 0) - $drawn[$i + $channel]);

                    if ($deviation > $worst['deviation']) {
                        $worst = ['deviation' => $deviation, 'at' => sprintf('x %d, row %d', intdiv($i, 3), $y)];
                    }
                }
            }
        }

        $background->clear();
        // The background's grain and the JPEG: a few levels
        self::assertLessThanOrEqual(12, $worst['deviation'], "Something but the background in a safe zone at {$worst['at']}");
    }

    private static function assertTextsPass(PuzzledCardImage $image, Imagick $canvas, PuzzledCardVariant $variant): void
    {
        self::assertNotSame([], $image->texts);
        // Only the name may be shortened: the lines above the brand
        $brandAt = array_search(PuzzledCardRenderer::BRAND, array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts), true);
        $nameLines = is_int($brandAt) ? $brandAt : 1;
        $column = [PuzzledCardRenderer::STORY_SIDE, $variant->width() - PuzzledCardRenderer::STORY_SIDE];

        foreach ($image->texts as $index => $text) {
            $label = sprintf('"%s" (%s %s px)', $text->text, $text->weight, $text->size);

            // Glyphs: every character drawn has a font
            self::assertSame([], PuzzledCardFonts::missing($text->text, $text->weight), "{$label}: characters without a font");

            // Fit: inside its box; only the name may be shortened
            self::assertLessThanOrEqual($text->maxWidth + 0.5, $text->width, "{$label} is wider than its box");
            self::assertGreaterThan(0, $text->width, "{$label} drew nothing");

            if ($index >= $nameLines) {
                self::assertFalse($text->shortened, "{$label} was cut");
            }

            self::assertGreaterThanOrEqual(0, $text->x);
            self::assertLessThanOrEqual($variant->width(), $text->x + $text->width);

            if ($variant === PuzzledCardVariant::Story) {
                self::assertGreaterThanOrEqual(PuzzledCardRenderer::SAFE_TOP, $text->top, "{$label} is in the top safe zone");
                self::assertLessThanOrEqual($variant->height() - PuzzledCardRenderer::SAFE_BOTTOM, $text->top + $text->height, "{$label} is in the bottom safe zone");
                self::assertGreaterThanOrEqual(PuzzledCardRenderer::STORY_SIDE - 1, $text->x, "{$label} is in the side padding");
                self::assertLessThanOrEqual($variant->width() - PuzzledCardRenderer::STORY_SIDE + 1, $text->x + $text->width, "{$label} is in the side padding");

                // Room inside: the identity's bold line ends 24 px before the column's edge, the panel's figures
                // start 40 px inside it (community-de's 351.708 sat 32 px from the panel's edge)
                if ($text->weight === PuzzledCardFonts::EXTRABOLD) {
                    self::assertLessThanOrEqual($column[1] - 24 + 1, $text->x + $text->width, "{$label} runs into the margin");
                }

                if ($text->weight === PuzzledCardFonts::BLACK && $text->text !== PuzzledCardRenderer::BRAND) {
                    self::assertGreaterThanOrEqual($column[0] + 40, $text->x, "{$label} sits at the panel's edge");
                    self::assertLessThanOrEqual($column[1] - 40, $text->x + $text->width, "{$label} sits at the panel's edge");
                }
            } else {
                // A link preview is small: nothing under OG_MIN_TEXT; everything inside the image
                self::assertGreaterThanOrEqual(PuzzledCardRenderer::OG_MIN_TEXT, $text->size, "{$label} is too small for the og");
                self::assertGreaterThanOrEqual(0, $text->top, "{$label} is above the og");
                self::assertLessThanOrEqual($variant->height(), $text->top + $text->height, "{$label} is below the og");
            }

            // Contrast against the background sampled right next to the line, left and right: 4.5:1 - only large
            // bold text (Bold or heavier, ≥ LARGE_TEXT px) in white on the Colour style's coral 3:1 (COLOUR_CONTRAST,
            // large text's floor); a kicker, a label or the site there keeps 4.5:1
            $ink = PuzzledCardRenderer::rgb($text->ink);
            $largeBold = in_array($text->weight, [PuzzledCardFonts::BOLD, PuzzledCardFonts::EXTRABOLD, PuzzledCardFonts::BLACK], true)
                && $text->size >= PuzzledCardRenderer::LARGE_TEXT;
            $floor = $image->style === PuzzledCardStyle::Colour && $text->ink === PuzzledCardRenderer::WHITE && $largeBold
                ? PuzzledCardRenderer::COLOUR_CONTRAST
                : PuzzledCardRenderer::MIN_CONTRAST;

            foreach ([$text->x - 6, $text->x + $text->width + 6] as $x) {
                $x = (int) max(0, min($variant->width() - 1, round($x)));

                for ($y = $text->top + 4; $y < $text->top + $text->height - 4; $y += 6) {
                    $pixel = $canvas->getImagePixelColor($x, (int) round($y))->getColor();
                    $background = [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']];
                    self::assertGreaterThanOrEqual(
                        $floor,
                        PuzzledCardRenderer::contrast($ink, $background),
                        sprintf('%s: contrast against rgb(%s) at %d,%d', $label, implode(',', $background), $x, (int) $y),
                    );
                }
            }
        }
    }

    private static function rubik(string $weight): string
    {
        return PuzzledCardFonts::chain(strtolower($weight))[0];
    }
}
