<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ResultSocial;

use Imagick;
use ImagickPixel;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCardRenderer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The story card's geometry (docs/features/home-feed/phase-3-reactions-share.md "The story share card"): a contained
 * picture - a box image, a small or a wide photo, the usual case - is never drawn under the text, and a card without a
 * picture has its text in the middle, not under an empty top half.
 */
final class ResultStoryCardRendererTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function providePictures(): iterable
    {
        yield 'box image' => [900, 903];
        yield 'wide photo' => [1600, 900];
        yield 'small portrait' => [600, 1000];
        yield 'tall narrow' => [500, 2000];
    }

    #[DataProvider('providePictures')]
    public function testAContainedPictureEndsAboveTheText(int $width, int $height): void
    {
        $renderer = self::renderer();

        foreach ([self::facts('Neuschwanstein Castle in Winter Snow at Night with a Very Long Name', true, true), self::facts('Cats', false, false)] as $facts) {
            $layout = $renderer->layout($facts, 'en');
            $box = $renderer->pictureBox($width, $height, $layout['textTop']);
            $nameTop = $layout['name'] - 62;

            self::assertGreaterThanOrEqual(ResultStoryCardRenderer::SAFE_TOP, $box['y'], 'Under Instagram\'s top bar.');
            self::assertLessThan($nameTop, $box['y'] + $box['height'] + 40, 'The picture reaches the puzzle name.');
            self::assertLessThanOrEqual($width, $box['width'], 'Upscaled.');
            self::assertLessThanOrEqual(ResultStoryCardRenderer::WIDTH, $box['x'] * 2 + $box['width']);
        }
    }

    public function testEveryCardRenders(): void
    {
        $renderer = self::renderer();
        $facts = self::facts('Neuschwanstein Castle in Winter Snow at Night', true, true);

        $picture = new Imagick();
        $picture->newImage(900, 903, new ImagickPixel('#f4f1e8'));
        $picture->setImageFormat('jpeg');
        $box = $picture->getImageBlob();
        $picture->clear();

        foreach (['no picture' => null, 'box image' => $box] as $case => $photo) {
            $jpeg = $renderer->render($facts, 'en', $photo, null);
            $card = new Imagick();
            $card->readImageBlob($jpeg);
            self::assertSame([ResultStoryCardRenderer::WIDTH, ResultStoryCardRenderer::HEIGHT], [$card->getImageWidth(), $card->getImageHeight()], $case);

            if ($photo !== null) {
                // The light box image never reaches the name: the row just above the name is dark (the scrim on blur)
                $layout = $renderer->layout($facts, 'en');
                $pixel = $card->getImagePixelColor(ResultStoryCardRenderer::WIDTH >> 1, $layout['textTop'] - 10)->getColor();
                self::assertLessThan(140, max($pixel['r'], $pixel['g'], $pixel['b']), 'The picture is drawn under the text.');
            }

            $card->clear();
        }
    }

    public function testWithoutAPictureTheTextSitsInTheMiddle(): void
    {
        $renderer = self::renderer();
        $facts = self::facts('Cats', false, false);
        $layout = $renderer->layout($facts, 'en');

        $method = new \ReflectionMethod($renderer, 'centred');
        /** @var array{textTop: int, blockBottom: int, footer: int} $centred */
        $centred = $method->invoke($renderer, $layout);
        $above = $centred['textTop'] - ResultStoryCardRenderer::SAFE_TOP;
        $below = $centred['footer'] - 160 - $centred['blockBottom'];

        self::assertLessThan($layout['textTop'] - 200, $centred['textTop'], 'The text did not move up.');
        self::assertEqualsWithDelta($above, $below + 40, 2, 'The block is not centred between the top bar and the footer.');
        self::assertSame($layout['footer'], $centred['footer'], 'The footer moved.');
    }

    private static function renderer(): ResultStoryCardRenderer
    {
        self::bootKernel();

        return self::getContainer()->get(ResultStoryCardRenderer::class);
    }

    private static function facts(string $puzzleName, bool $pills, bool $pair): ResultStoryFacts
    {
        return new ResultStoryFacts(
            timeId: '018d0006-0000-0000-0000-000000000018',
            puzzleName: $puzzleName,
            brandName: 'Ravensburger',
            piecesCount: 1000,
            seconds: 4512,
            firstTry: $pills,
            unboxed: false,
            personalBest: $pills,
            rank: $pills ? 12 : null,
            total: $pills ? 214 : null,
            playerName: 'Anna Example',
            playerAvatar: null,
            withNames: $pair ? ['Petr Example'] : [],
            teamName: null,
            photoPath: null,
            isPhoto: false,
        );
    }
}
