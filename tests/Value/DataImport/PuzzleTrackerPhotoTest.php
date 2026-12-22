<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\DataImport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Message\AddPhotoToResult;
use SpeedPuzzling\Web\Value\DataImport\PuzzleTrackerPhoto;

/**
 * Which links of a file are followed (docs/features/data-import/photos.md): the player's own Puzzle Tracker uploads only.
 */
final class PuzzleTrackerPhotoTest extends TestCase
{
    private const string OWN = 'https://firebasestorage.googleapis.com/v0/b/puzzletracker-96482.appspot.com/o/user%2FaBcDeFgH12345678%2Fimage%2F0a1b2c3d-1111-2222-3333-444455556666?alt=media&token=99998888-aaaa-bbbb-cccc-777766665555';

    public function testAPlayersOwnUploadIsTakenAndItsTwoAddressesAreOnePhoto(): void
    {
        $photo = PuzzleTrackerPhoto::tryFrom(self::OWN);
        $withPort = PuzzleTrackerPhoto::tryFrom(str_replace('.com/v0', '.com:443/v0', self::OWN));

        self::assertNotNull($photo);
        self::assertNotNull($withPort);
        self::assertSame([self::OWN, self::OWN], [$photo->url, $withPort->url]);
        self::assertSame($photo->token(), $withPort->token());
        self::assertMatchesRegularExpression('/^' . AddPhotoToResult::TOKEN_PATTERN . '$/', $photo->token());
    }

    #[DataProvider('provideOther')]
    public function testNothingElseIsFollowed(string $link): void
    {
        self::assertNull(PuzzleTrackerPhoto::tryFrom($link));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOther(): iterable
    {
        yield 'the app\'s catalogue picture' => ['https://storage.googleapis.com/puzzletracker-96482.appspot.com/puzzle-images/some-puzzle.jpg'];
        yield 'plain http' => [str_replace('https:', 'http:', self::OWN)];
        yield 'another host' => [str_replace('firebasestorage.googleapis.com', 'firebasestorage.googleapis.com.example.org', self::OWN)];
        yield 'credentials before the host' => [str_replace('https://', 'https://firebasestorage.googleapis.com@', self::OWN)];
        yield 'another port' => [str_replace('.com/v0', '.com:8080/v0', self::OWN)];
        yield 'another bucket' => [str_replace('puzzletracker-96482', 'somebody-else', self::OWN)];
        yield 'another folder' => [str_replace('%2Fimage%2F', '%2Fsecret%2F', self::OWN)];
        yield 'a way out of the folder' => [str_replace('%2Fimage%2F', '%2Fimage%2F..%2F', self::OWN)];
        yield 'a fragment' => [self::OWN . '#x'];
        yield 'a second line' => [self::OWN . "\n"];
        yield 'no link' => ['yes'];
        yield 'nothing' => [''];
    }
}
