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
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardRenderer;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The automatic image checks of the Puzzled share cards (PLAN §7.1): size and file limits, nothing but the gradient in
 * the Story's safe zones, every text in a font that has its glyphs, every text inside its box, every text ≥ 4.5:1
 * against the background sampled next to it - for every tier in every locale, plus the hard names (long, private,
 * CJK) and the pictures that make the files big (noisy covers, the worst case for JPEG and PNG).
 */
final class PuzzledCardRendererTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];
    private const string CJK_NAME = '山田 花子 (はなこ)';
    private const string LONG_NAME = 'Maximiliane Alexandra von Hohenzollern-Sigmaringen der Große';

    private static null|string $emblemDirectory = null;

    public static function setUpBeforeClass(): void
    {
        // A stand-in emblem (the art lives in public/img/puzzled/emblems): one personality has it, the others fall back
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
     * @return iterable<string, array{PuzzledTier, string}>
     */
    public static function tiersAndLocales(): iterable
    {
        foreach (PuzzledTier::cases() as $tier) {
            foreach (self::LOCALES as $locale) {
                yield "{$tier->value}, {$locale}" => [$tier, $locale];
            }
        }
    }

    #[DataProvider('tiersAndLocales')]
    public function testTheStoryCardPassesTheImageChecks(PuzzledTier $tier, string $locale): void
    {
        $facts = self::facts($tier);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $locale, []);

        // No picture: a PNG, within the limit
        self::assertSame('image/png', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        self::assertSafeZonesHoldOnlyTheGradient($canvas);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);

        $drawn = array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts);
        self::assertContains(PuzzledCardRenderer::BRAND, $drawn, 'The brand is never translated');
        self::assertContains($facts->name, $drawn);
        self::assertContains(PuzzledCardRenderer::SITE . ' · ' . $facts->code, $drawn);

        $canvas->clear();
    }

    /**
     * @return iterable<string, array{PuzzledTier}>
     */
    public static function tiers(): iterable
    {
        foreach (PuzzledTier::cases() as $tier) {
            yield $tier->value => [$tier];
        }
    }

    #[DataProvider('tiers')]
    public function testTheOgImagePassesTheImageChecks(PuzzledTier $tier): void
    {
        $facts = self::facts($tier, covers: 9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Og, 'en', self::noisyCovers(count($facts->covers)));

        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::OG_MAX_BYTES, strlen($image->content), 'og image over 300 KB');

        $canvas = self::decoded($image, 1200, 630);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Og);

        // Almost no text: the brand only
        self::assertSame([PuzzledCardRenderer::BRAND], array_map(static fn (PuzzledCardText $text): string => $text->text, $image->texts));
        $canvas->clear();
    }

    public function testAStoryWithPicturesIsAJpegUnderTheLimit(): void
    {
        $facts = self::facts(PuzzledTier::Full, covers: 9);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, 'de', self::noisyCovers(9));

        self::assertSame('image/jpeg', $image->mimeType);
        self::assertLessThan(PuzzledCardRenderer::STORY_MAX_BYTES, strlen($image->content));

        $canvas = self::decoded($image, 1080, 1920);
        self::assertSafeZonesHoldOnlyTheGradient($canvas, tolerance: 6);
        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
        $canvas->clear();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hardNames(): iterable
    {
        yield 'long name' => [self::LONG_NAME, 'en'];
        yield 'CJK name, English card' => [self::CJK_NAME, 'en'];
        yield 'CJK name, Japanese card' => [self::CJK_NAME, 'ja'];
        yield 'Cyrillic and Latin' => ['Ольга Řeháková', 'cs'];
        yield 'private: the code' => ['#PZPRIVATE', 'fr'];
    }

    #[DataProvider('hardNames')]
    public function testHardNamesFitWithoutBoxes(string $name, string $locale): void
    {
        $facts = self::facts(PuzzledTier::Full, name: $name);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Story, $locale, []);
        $canvas = self::decoded($image, 1080, 1920);

        self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
        $nameText = $image->texts[0];

        if ($name === self::LONG_NAME) {
            self::assertTrue($nameText->shortened);
            self::assertStringEndsWith('…', $nameText->text);
        } else {
            self::assertFalse($nameText->shortened);
            self::assertSame($name, $nameText->text);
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
                if (str_starts_with((string) $key, 'puzzled.card.') === false && preg_match('/^puzzled\.personality\.[a-z_]+\.name$/', (string) $key) !== 1) {
                    continue;
                }

                self::assertIsString($text);

                foreach ([PuzzledCardFonts::REGULAR, PuzzledCardFonts::BOLD, PuzzledCardFonts::BLACK] as $weight) {
                    self::assertSame([], PuzzledCardFonts::missing($text, $weight), "{$locale} {$key}: no font has these characters");
                }

                $checked++;
            }
        }

        self::assertGreaterThan(10, $checked);
    }

    public function testAMissingEmblemIsTheWhitePiece(): void
    {
        $renderer = $this->renderer();

        self::assertNotNull($renderer->emblemFile(PuzzledPersonality::Steady));
        self::assertNull($renderer->emblemFile(PuzzledPersonality::Zen));
        self::assertNull($renderer->emblemFile(null));

        // Both draw (and pass the checks)
        foreach ([PuzzledPersonality::Steady, PuzzledPersonality::Zen] as $personality) {
            $image = $renderer->draw(self::facts(PuzzledTier::Full, personality: $personality), PuzzledCardVariant::Story, 'en', []);
            $canvas = self::decoded($image, 1080, 1920);
            self::assertTextsPass($image, $canvas, PuzzledCardVariant::Story);
            $canvas->clear();
        }
    }

    public function testAnUnreadableCoverIsAColourTile(): void
    {
        $facts = self::facts(PuzzledTier::Short, covers: 3);
        $image = $this->renderer()->draw($facts, PuzzledCardVariant::Og, 'en', ['not an image', null, self::noisyCovers(1)[0]]);

        self::assertSame('image/jpeg', $image->mimeType);
        self::decoded($image, 1200, 630)->clear();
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
        string $name = 'Simona Nováková',
        int $covers = 0,
        PuzzledPersonality $personality = PuzzledPersonality::Steady,
    ): PuzzledCardFacts {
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
        );
    }

    /**
     * Noise is the worst case for both encoders - real covers come out smaller
     *
     * @return list<string>
     */
    private static function noisyCovers(int $count): array
    {
        $covers = [];

        for ($index = 0; $index < $count; $index++) {
            $cover = new Imagick();
            $cover->newPseudoImage(1000, 750, 'plasma:fractal');
            $cover->addNoiseImage(Imagick::NOISE_GAUSSIAN);
            $cover->setImageFormat('jpeg');
            $covers[] = $cover->getImageBlob();
            $cover->clear();
        }

        return $covers;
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
     * Instagram's buttons cover the top 250 and the bottom 340 px of a Story: every sampled pixel there is the gradient
     */
    private static function assertSafeZonesHoldOnlyTheGradient(Imagick $canvas, int $tolerance = 3): void
    {
        $height = $canvas->getImageHeight();
        $rows = [...range(0, PuzzledCardRenderer::SAFE_TOP - 1, 3), ...range($height - PuzzledCardRenderer::SAFE_BOTTOM, $height - 1, 3)];

        $worst = ['deviation' => 0, 'at' => ''];

        foreach ($rows as $y) {
            $expected = PuzzledCardRenderer::gradientAt(PuzzledCardVariant::Story, $y);
            /** @var list<int> $pixels */
            $pixels = $canvas->exportImagePixels(0, $y, $canvas->getImageWidth(), 1, 'RGB', Imagick::PIXEL_CHAR);

            for ($i = 0, $count = count($pixels); $i < $count; $i += 3 * 3) {
                for ($channel = 0; $channel < 3; $channel++) {
                    $deviation = abs($expected[$channel] - $pixels[$i + $channel]);

                    if ($deviation > $worst['deviation']) {
                        $worst = ['deviation' => $deviation, 'at' => sprintf('x %d, row %d', intdiv($i, 3), $y)];
                    }
                }
            }
        }

        self::assertLessThanOrEqual($tolerance, $worst['deviation'], "Something but the background in a safe zone at {$worst['at']}");
    }

    private static function assertTextsPass(PuzzledCardImage $image, Imagick $canvas, PuzzledCardVariant $variant): void
    {
        self::assertNotSame([], $image->texts);

        foreach ($image->texts as $index => $text) {
            $label = sprintf('"%s" (%s %s px)', $text->text, $text->weight, $text->size);

            // Glyphs: every character drawn has a font
            self::assertSame([], PuzzledCardFonts::missing($text->text, $text->weight), "{$label}: characters without a font");

            // Fit: inside its box; only the name (the first line) may be shortened
            self::assertLessThanOrEqual($text->maxWidth + 0.5, $text->width, "{$label} is wider than its box");
            self::assertGreaterThan(0, $text->width, "{$label} drew nothing");

            if ($index > 0) {
                self::assertFalse($text->shortened, "{$label} was cut");
            }

            self::assertGreaterThanOrEqual(0, $text->x);
            self::assertLessThanOrEqual($variant->width(), $text->x + $text->width);

            if ($variant === PuzzledCardVariant::Story) {
                self::assertGreaterThanOrEqual(PuzzledCardRenderer::SAFE_TOP, $text->top, "{$label} is in the top safe zone");
                self::assertLessThanOrEqual($variant->height() - PuzzledCardRenderer::SAFE_BOTTOM, $text->top + $text->height, "{$label} is in the bottom safe zone");
            }

            // Contrast against the background sampled right next to the line, left and right
            $ink = PuzzledCardRenderer::rgb($text->ink);

            foreach ([$text->x - 6, $text->x + $text->width + 6] as $x) {
                $x = (int) max(0, min($variant->width() - 1, round($x)));

                for ($y = $text->top + 4; $y < $text->top + $text->height - 4; $y += 6) {
                    $pixel = $canvas->getImagePixelColor($x, (int) round($y))->getColor();
                    $background = [(int) $pixel['r'], (int) $pixel['g'], (int) $pixel['b']];
                    self::assertGreaterThanOrEqual(
                        PuzzledCardRenderer::MIN_CONTRAST,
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
