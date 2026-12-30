<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\ResultImageCache;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\ImagesWithMetadata;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The result share image is fetched by social crawlers: a missing photo must never
 * answer 500 (Sentry WEB-CT) - the image is drawn over the placeholder, and not kept.
 */
final class ResultImageControllerTest extends WebTestCase
{
    // TIME_06: solo time of PLAYER_REGULAR (public profile, name "John Doe")
    private const string TIME = PuzzleSolvingTimeFixture::TIME_06;
    private const string PHOTO = 'players/' . PlayerFixture::PLAYER_REGULAR . '/finished-for-card.jpg';
    private const string JPEG_SIGNATURE = "\xFF\xD8\xFF";
    private const string OTHER_PHOTO = 'players/' . PlayerFixture::PLAYER_REGULAR . '/finished-for-card-2.jpg';

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingPhotos(): iterable
    {
        yield 'puzzle without any image' => ['UPDATE puzzle SET image = NULL, hide_image_until = NULL WHERE id = :puzzleId'];
        yield 'photo known to the database, gone from storage' => ["UPDATE puzzle SET image = 'gone-from-storage.jpg', hide_image_until = NULL WHERE id = :puzzleId"];
        yield 'image hidden until a round starts' => ["UPDATE puzzle SET image = 'hidden.jpg', hide_image_until = " . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :puzzleId"];
    }

    public function testTheShareImageCarriesNoneOfThePhotosMetadata(): void
    {
        $client = self::createClient();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $time = $database->fetchAssociative(
            'SELECT id, player_id FROM puzzle_solving_time WHERE finished_puzzle_photo IS NULL ORDER BY id LIMIT 1',
        );
        self::assertIsArray($time);
        $timeId = $time['id'];
        $playerId = $time['player_id'];
        assert(is_string($timeId) && is_string($playerId));

        // A phone photo taken at home: GPS position, camera, comment
        $photo = "players/$playerId/finished-with-gps.jpg";
        /** @var Filesystem $filesystem */
        $filesystem = self::getContainer()->get(Filesystem::class);
        $filesystem->write($photo, ImagesWithMetadata::jpeg(600, 400));
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET finished_puzzle_photo = :photo WHERE id = :id',
            ['photo' => $photo, 'id' => $timeId],
        );

        // The card of whoever may edit the result: drawn over the photo (docs/features/result-photos.md §4)
        $client->request('GET', '/result-image/' . $timeId . '?e=' . self::getContainer()->get(ResultCardPhoto::class)->editorKey($timeId));

        self::assertResponseIsSuccessful();
        $jpeg = (string) $client->getResponse()->getContent();
        self::assertStringStartsWith(self::JPEG_SIGNATURE, $jpeg);
        self::assertStringNotContainsString('Exif', $jpeg);
        self::assertStringNotContainsString('http://ns.adobe.com/xap/', $jpeg);
        self::assertStringNotContainsString(ImagesWithMetadata::CAMERA, $jpeg);
    }

    #[DataProvider('missingPhotos')]
    public function testAMissingPhotoIsDrawnOverThePlaceholderAndNotKept(string $sql): void
    {
        $client = self::createClient();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $time = $database->fetchAssociative(
            'SELECT id, puzzle_id, player_id FROM puzzle_solving_time WHERE finished_puzzle_photo IS NULL ORDER BY id LIMIT 1',
        );
        self::assertIsArray($time);
        $timeId = $time['id'];
        $playerId = $time['player_id'];
        assert(is_string($timeId) && is_string($playerId));
        $database->executeStatement($sql, ['puzzleId' => $time['puzzle_id']]);

        $client->request('GET', '/result-image/' . $timeId);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertContains($client->getResponse()->headers->getCacheControlDirective('max-age'), [null, '0']);
        self::assertNull($client->getResponse()->getEtag(), 'nothing to revalidate a placeholder card with');
        self::assertNull($client->getResponse()->getLastModified());
        self::assertStringStartsWith(self::JPEG_SIGNATURE, (string) $client->getResponse()->getContent());

        /** @var Filesystem $filesystem */
        $filesystem = self::getContainer()->get(Filesystem::class);
        self::assertFalse(
            $filesystem->fileExists("players/$playerId/results/$timeId.jpg"),
            'a placeholder version is never stored',
        );
    }

    public function testTheCardIsAnInlineJpeg(): void
    {
        $client = self::createClient();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertResponseHeaderSame('Content-Disposition', 'inline');
        self::assertStringStartsWith(self::JPEG_SIGNATURE, (string) $client->getResponse()->getContent());
    }

    public function testAKeptCardIsServedWithoutDrawing(): void
    {
        $client = self::createClient();
        // One container for both requests: the kept cards live in its in-memory storage
        $client->disableReboot();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        $first = (string) $client->getResponse()->getContent();

        // Nothing to draw from any more - only the kept card can answer
        self::getContainer()->get(Filesystem::class)->delete(self::PHOTO);

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        self::assertSame(md5($first), md5((string) $client->getResponse()->getContent()));
        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testAPrivateProfilesCardIsKeptApartAndNamesNobody(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        $nameless = (string) $client->getResponse()->getContent();

        $keptWhilePrivate = $this->keptCards();
        self::assertCount(1, $keptWhilePrivate);
        self::assertStringEndsWith('-hidden.jpg', $keptWhilePrivate[0], 'the named card is never written for a private profile');
        self::assertSame(md5($nameless), md5((string) self::getContainer()->get(ResultImageCache::class)->read($keptWhilePrivate[0])?->content));

        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        // The next request reads the player afresh, as a new request in production does
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        $named = (string) $client->getResponse()->getContent();

        self::assertNotSame(md5($nameless), md5($named), 'the card kept while private is not served once public');
        $namedCards = array_values(array_diff($this->keptCards(), $keptWhilePrivate));
        self::assertCount(1, $namedCards);
        self::assertStringEndsWith('.jpg', $namedCards[0]);
        self::assertStringEndsNotWith('-hidden.jpg', $namedCards[0]);
        self::assertSame(md5($named), md5((string) self::getContainer()->get(ResultImageCache::class)->read($namedCards[0])?->content));
    }

    public function testTheCardIsKeptByTheBrowserForAnHour(): void
    {
        $client = self::createClient();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());

        $response = $client->getResponse();
        self::assertResponseIsSuccessful();
        // Only the player's own browser: a shared cache could keep a named card after the profile turned private
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
        self::assertNotNull($response->getEtag());
        self::assertNotNull($response->getLastModified());
    }

    public function testASignedInPlayerGetsTheSameCaching(): void
    {
        $client = self::createClient();
        // The recap page, where the card is opened, is for a signed-in player: their session must not turn it off
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());

        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertSame('3600', $client->getResponse()->headers->getCacheControlDirective('max-age'));
    }

    public function testAnUnchangedCardIsNotSentAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());
        $etag = $client->getResponse()->getEtag();
        self::assertIsString($etag);
        $lastModified = (string) $client->getResponse()->headers->get('Last-Modified');

        $client->request('GET', $this->ownersCard(), server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
        self::assertSame('', (string) $client->getResponse()->getContent());
        self::assertSame($etag, $client->getResponse()->getEtag());

        $client->request('GET', $this->ownersCard(), server: ['HTTP_IF_MODIFIED_SINCE' => $lastModified]);
        self::assertResponseStatusCodeSame(304);
    }

    public function testAChangedCardIsSentAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());
        $etag = $client->getResponse()->getEtag();
        self::assertIsString($etag);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $client->request('GET', $this->ownersCard(), server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($etag, $client->getResponse()->getEtag());
        self::assertStringStartsWith(self::JPEG_SIGNATURE, (string) $client->getResponse()->getContent());
    }

    public function testTheBrowserNeverKeepsACardLongerThanTheServer(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();

        $client->request('GET', $this->ownersCard());
        $first = (string) $client->getResponse()->getContent();

        // The card was kept 47 h 30 min ago: the server draws it again in 30 minutes, the browser keeps it no longer
        self::getContainer()->get(ClockInterface::class)->sleep(47 * 3600 + 30 * 60); // a MockClock moves on at once

        $client->request('GET', $this->ownersCard());
        self::assertSame(md5($first), md5((string) $client->getResponse()->getContent()), 'still the kept card');
        self::assertSame('1800', $client->getResponse()->headers->getCacheControlDirective('max-age'));
    }

    /**
     * Review of #649: the route is public - only the editors' `?e=` card is drawn over a photo the result does not show to
     * others; anybody else gets the box, kept apart, never the editors' card kept before
     */
    public function testOthersGetTheBoxWhileTheResultKeepsItsPhotosToItself(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();
        $box = (string) file_get_contents(__DIR__ . '/../../public/img/example-image-ok.jpg');
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $boxPath = 'puzzles/box-for-card.jpg';
        $database->executeStatement(
            'UPDATE puzzle SET image = :image, hide_image_until = NULL WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)',
            ['image' => $boxPath, 'id' => self::TIME],
        );
        self::getContainer()->get(Filesystem::class)->write($boxPath, $box);

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        $owners = (string) $client->getResponse()->getContent();

        foreach (['/result-image/' . self::TIME, '/result-image/' . self::TIME . '?e=forged'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertNotSame(md5($owners), md5((string) $client->getResponse()->getContent()), $url);
        }

        self::assertCount(2, $this->keptCards(), 'each card kept under what it shows');

        // Shown to others: everybody gets the photo - the same card as the owner's
        $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => self::TIME]);
        $client->request('GET', '/result-image/' . self::TIME);
        self::assertSame(md5($owners), md5((string) $client->getResponse()->getContent()));
    }

    /**
     * A result of an online round without the box picture (UnboxedRoundPhotosHold): while the round runs others get the box,
     * once it is over the photo - and each time the card of that moment, never the one kept from before
     */
    public function testAnUnboxedOnlineRoundKeepsThePhotoOffOthersCardUntilItIsOver(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $boxPath = 'puzzles/box-for-card.jpg';
        self::getContainer()->get(Filesystem::class)->write($boxPath, (string) file_get_contents(__DIR__ . '/../../public/img/example-image-ok.jpg'));
        $database->executeStatement(
            'UPDATE puzzle SET image = :image, hide_until = NULL, hide_image_until = NULL WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)',
            ['image' => $boxPath, 'id' => self::TIME],
        );
        $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => self::TIME]);
        $client->request('GET', '/result-image/' . self::TIME);
        $withPhoto = md5((string) $client->getResponse()->getContent());

        $database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = :id', ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'id' => self::TIME]);
        $startedAgo = static fn (int $seconds): int|string => $database->executeStatement(
            "UPDATE competition_round SET unboxed = true, minutes_limit = 60, stopwatch_status = 'running', stopwatch_started_at = :started WHERE id = :id",
            ['started' => TestClock::now()->modify("-{$seconds} seconds")->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        $startedAgo(3599);
        $client->request('GET', '/result-image/' . self::TIME);
        self::assertResponseIsSuccessful();
        $duringTheRound = md5((string) $client->getResponse()->getContent());
        self::assertNotSame($withPhoto, $duringTheRound, 'Not the photo\'s card kept from before');
        $client->request('GET', $this->ownersCard());
        self::assertSame($withPhoto, md5((string) $client->getResponse()->getContent()), 'Their own people\'s card has it all along');

        $startedAgo(3600);
        $client->request('GET', '/result-image/' . self::TIME);
        self::assertSame($withPhoto, md5((string) $client->getResponse()->getContent()), 'Over: not the box\'s card kept from the round');
        self::assertCount(2, $this->keptCards(), 'one card with the photo, one with the box');
    }

    private function ownersCard(): string
    {
        return '/result-image/' . self::TIME . '?e=' . self::getContainer()->get(ResultCardPhoto::class)->editorKey(self::TIME);
    }

    private function givePhotoToTheTime(): void
    {
        $photo = file_get_contents(__DIR__ . '/../fixtures/result-image/photo.jpg');
        self::assertIsString($photo);
        self::getContainer()->get(Filesystem::class)->write(self::PHOTO, $photo);
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET finished_puzzle_photo = :photo WHERE id = :id',
            ['photo' => self::PHOTO, 'id' => self::TIME],
        );
    }

    /**
     * A kept card shows what it showed when it was drawn: a changed result is drawn again at once
     *
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function changesOfWhatTheCardShows(): iterable
    {
        yield 'the time was edited' => ['UPDATE puzzle_solving_time SET seconds_to_solve = 2345 WHERE id = :time', []];
        yield 'the player renamed themselves' => ["UPDATE player SET name = 'Jane Roe' WHERE id = :player", []];
        yield 'the finished photo was replaced' => ['UPDATE puzzle_solving_time SET finished_puzzle_photo = :otherPhoto WHERE id = :time', ['otherPhoto' => self::OTHER_PHOTO]];
        yield 'the puzzle was renamed' => ["UPDATE puzzle SET name = 'Renamed puzzle' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)", []];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('changesOfWhatTheCardShows')]
    public function testAChangedResultIsDrawnAgain(string $sql, array $parameters): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->givePhotoToTheTime();
        self::getContainer()->get(Filesystem::class)->write(self::OTHER_PHOTO, (string) file_get_contents(__DIR__ . '/../../public/img/example-image-ok.jpg'));

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        $before = (string) $client->getResponse()->getContent();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement($sql, $parameters + ['time' => self::TIME, 'player' => PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $client->request('GET', $this->ownersCard());
        self::assertResponseIsSuccessful();
        self::assertNotSame(md5($before), md5((string) $client->getResponse()->getContent()), 'not the card kept before the change');
        self::assertCount(2, $this->keptCards(), 'the changed result has a card of its own');
    }

    /**
     * @return list<string>
     */
    private function keptCards(): array
    {
        /** @var Filesystem $keptCards */
        $keptCards = self::getContainer()->get('app.storage.result_images');

        return array_values($keptCards->listContents('players/' . PlayerFixture::PLAYER_REGULAR . '/results')
            ->map(static fn ($item): string => $item->path())
            ->toArray());
    }
}
