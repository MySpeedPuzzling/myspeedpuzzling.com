<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Card;

use Imagick;
use ImagickDraw;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PhotoCollageCardTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function photoCounts(): iterable
    {
        foreach ([0, 1, 2, 3, 4, 5] as $count) {
            yield "$count photos" => [$count];
        }
    }

    #[DataProvider('photoCounts')]
    public function testEveryCardIsA1200By630Jpeg(int $count): void
    {
        $photos = array_map(static fn (int $index): string => self::photo(['red', 'green', 'blue', 'yellow', 'black'][$index]), $count === 0 ? [] : range(0, $count - 1));

        $card = $this->card(new InMemoryLogger())->draw($photos, 'Summer puzzles', ['by Jane', '12 photos · 4 puzzles · 3000 pieces']);

        $size = getimagesizefromstring($card);
        self::assertNotFalse($size);
        self::assertSame([PhotoCollageCard::WIDTH, PhotoCollageCard::HEIGHT], [$size[0], $size[1]]);
        self::assertSame('image/jpeg', $size['mime']);
    }

    public function testThePhotosFillTheLeftSquareCoverFirst(): void
    {
        $card = new Imagick();
        $card->readImageBlob($this->card(new InMemoryLogger())->draw([self::photo('red'), self::photo('blue')], 'Two', []));

        // The cover takes the left half, the second photo the right half of the square; the text panel stays dark
        self::assertGreaterThan(200, $card->getImagePixelColor(150, 300)->getColor()['r']);
        self::assertGreaterThan(200, $card->getImagePixelColor(470, 300)->getColor()['b']);
        self::assertLessThan(80, $card->getImagePixelColor(1150, 600)->getColor()['r']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function tileCounts(): iterable
    {
        foreach ([1, 2, 3, 4] as $count) {
            yield "$count photos" => [$count];
        }
    }

    #[DataProvider('tileCounts')]
    public function testTheTilesCoverTheSquareExactlyOnce(int $count): void
    {
        $tiles = PhotoCollageCard::tiles($count);
        self::assertCount($count, $tiles);

        $area = 0;

        foreach ($tiles as [$x, $y, $width, $height]) {
            self::assertGreaterThanOrEqual(0, $x);
            self::assertGreaterThanOrEqual(0, $y);
            self::assertLessThanOrEqual(PhotoCollageCard::HEIGHT, $x + $width);
            self::assertLessThanOrEqual(PhotoCollageCard::HEIGHT, $y + $height);
            $area += $width * $height;
        }

        self::assertSame(PhotoCollageCard::HEIGHT ** 2, $area);
        self::assertSame([0, 0], array_slice($tiles[0], 0, 2), 'The cover first, top left');
    }

    public function testNoPhotosNoTilesAndNeverMoreThanFour(): void
    {
        self::assertSame([], PhotoCollageCard::tiles(0));
        self::assertSame(PhotoCollageCard::tiles(4), PhotoCollageCard::tiles(9));
    }

    public function testAPhotoThatDoesNotDecodeIsLeftOutAndSaidSo(): void
    {
        $logger = new InMemoryLogger();
        $card = $this->card($logger)->draw(['not a photo', self::photo('red')], 'One left', []);

        self::assertNotFalse(getimagesizefromstring($card));
        self::assertTrue($logger->hasRecord('warning', 'could not be decoded'));
    }

    public function testTheCardCarriesNoMetadataOfThePhotos(): void
    {
        $photo = new Imagick();
        $photo->newImage(400, 400, 'red');
        $photo->setImageFormat('jpeg');
        $photo->commentImage('taken at home, 50.08N 14.42E');

        $card = new Imagick();
        $card->readImageBlob($this->card(new InMemoryLogger())->draw([$photo->getImageBlob()], 'Private', []));

        self::assertSame([], $card->getImageProperties('comment', false));
        self::assertSame([], array_diff(array_keys($card->getImageProfiles('*', false)), ['icc', 'icm']));
    }

    public function testAShortTitleIsOneLine(): void
    {
        self::assertSame(['Summer'], self::fitTitle('  Summer  '));
        self::assertSame([], self::fitTitle(''));
    }

    public function testALongTitleIsTwoLinesThenAnEllipsis(): void
    {
        $lines = self::fitTitle('Foul Play & Cabernet - A Mystery Jigsaw Thriller with a Secret Puzzle Image and much more');

        self::assertCount(PhotoCollageCard::TITLE_LINES, $lines);
        self::assertStringStartsWith('Foul Play', $lines[0]);
        self::assertStringEndsWith('…', $lines[1]);

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(PhotoCollageCard::TEXT_WIDTH, self::width($line));
        }
    }

    public function testAWordLongerThanALineIsBrokenLetterByLetter(): void
    {
        $lines = self::fitTitle(str_repeat('W', 40));

        self::assertCount(2, $lines);
        self::assertStringEndsWith('…', $lines[1]);
        self::assertLessThanOrEqual(PhotoCollageCard::TEXT_WIDTH, self::width($lines[0]));
        self::assertSame([str_repeat('W', 3)], self::fitTitle(str_repeat('W', 3)));
    }

    private function card(InMemoryLogger $logger): PhotoCollageCard
    {
        self::bootKernel();

        return new PhotoCollageCard(self::getContainer()->get(ImageManager::class), $logger);
    }

    private static function photo(string $color): string
    {
        $photo = new Imagick();
        $photo->newImage(800, 600, $color);
        $photo->setImageFormat('jpeg');

        return $photo->getImageBlob();
    }

    /**
     * @return list<string>
     */
    private static function fitTitle(string $title): array
    {
        return PhotoCollageCard::fit($title, PhotoCollageCard::REGULAR_FONT, PhotoCollageCard::TITLE_SIZE, PhotoCollageCard::TEXT_WIDTH, PhotoCollageCard::TITLE_LINES);
    }

    private static function width(string $line): float
    {
        $draw = new ImagickDraw();
        $draw->setFont(PhotoCollageCard::REGULAR_FONT);
        $draw->setFontSize(PhotoCollageCard::TITLE_SIZE);
        $canvas = new Imagick();
        $canvas->newImage(1, 1, 'none');

        /** @var array{textWidth: float} $metrics */
        $metrics = $canvas->queryFontMetrics($draw, $line);

        return $metrics['textWidth'];
    }
}
