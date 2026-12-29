<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use Intervention\Image\ImageManager;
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
 * What the Puzzled share card tests share: the renderer with a stand-in emblem, the facts of a card, the noisy covers
 * (made once per process), and the image checks - safe zones, every text inside its box, in a font with its glyphs and
 * readable against the background next to it (PLAN §7.1). The tests are split into classes so ParaTest can run the
 * image matrices side by side (a class is one worker's job; together they took ~110-200 s in CI, 2026-12-12):
 * PuzzledCardRendererTest, PuzzledStoryCardImageChecksTest, PuzzledCardImageMatricesTest.
 */
abstract class PuzzledCardTestCase extends KernelTestCase
{
    protected const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    protected const string CJK_NAME = '山田 花子 (はなこ)';

    protected const string LONG_NAME = 'Maximiliane Alexandra von Hohenzollern-Sigmaringen der Große';

    protected const string LONGER_NAME = 'Maximiliane Alexandra Konstanze Wilhelmine Friederike von Hohenzollern-Sigmaringen-Veringen der Große';

    protected static null|string $emblemDirectory = null;

    /** @var list<string> */
    protected static array $noisyCovers = [];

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

    protected static function flat(string $colour): Imagick
    {
        $picture = new Imagick();
        $picture->newImage(800, 600, new ImagickPixel($colour));
        $picture->setImageColorspace(Imagick::COLORSPACE_SRGB);

        return $picture;
    }

    protected function renderer(): PuzzledCardRenderer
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

    protected static function facts(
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

        // The community's card is nobody's (PuzzledCardFacts::community()): no name, no code, no own numbers
        $community = $tier === PuzzledTier::Community;

        return new PuzzledCardFacts(
            playerId: $community ? PuzzledCardFacts::COMMUNITY_SUBJECT : '018d0000-0000-0000-0000-000000000001',
            year: 2026,
            tier: $tier,
            name: $community ? '' : $name,
            code: $community ? '' : '#PZCARD',
            personality: $tier === PuzzledTier::Full ? $personality : null,
            solves: $solves,
            pieces: $community ? 0 : $solves * 1000 + 12345,
            seconds: $community ? 0 : ($tier === PuzzledTier::Single ? 2400 : 3600 * 1234),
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
    protected static function noisyCovers(int $count): array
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

    protected static function decoded(PuzzledCardImage $image, int $width, int $height): Imagick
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
    protected static function assertSafeZonesHoldOnlyTheBackground(Imagick $canvas, PuzzledCardStyle $style, array $pictures): void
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

    protected static function assertTextsPass(PuzzledCardImage $image, Imagick $canvas, PuzzledCardVariant $variant): void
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

            // Fit: inside its box (ImageMagick 6 and 7 round a text's width differently, by up to a pixel); only the name may
            // be shortened
            self::assertLessThanOrEqual($text->maxWidth + 1.0, $text->width, "{$label} is wider than its box");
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

    protected static function rubik(string $weight): string
    {
        return PuzzledCardFonts::chain(strtolower($weight))[0];
    }
}
