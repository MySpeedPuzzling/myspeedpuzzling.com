<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Services\Card\PhotoCollageCard;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The gallery's preview card (docs/features/galleries.md §5.3): drawn from facts that say nothing of who asks - the same
 * URL and the same bytes for the owner and for a guest; a photo switched off or a stop is a new URL / no card at once.
 */
final class GalleryCardControllerTest extends WebTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;

    public function testTheCardIsTheSameForEveryViewerAndMovesWithTheFacts(): void
    {
        $browser = $this->browser();
        $this->seed();
        $token = $this->share();

        $guestsCard = $this->cardUrl($browser, $token);
        TestingLogin::asPlayer($browser, self::JOHN);
        self::assertSame($guestsCard, $this->cardUrl($browser, $token), 'The owner\'s page points at the same card');

        $ownersBytes = $this->card($browser, $guestsCard);
        $browser->getCookieJar()->clear();
        $guestsBytes = $this->card($browser, $guestsCard);
        self::assertSame($ownersBytes, $guestsBytes);

        $response = $browser->getResponse();
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('max-age=', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $size = getimagesizefromstring($guestsBytes);
        self::assertNotFalse($size);
        self::assertSame([1200, 630], [$size[0], $size[1]]);

        $etag = (string) $response->headers->get('ETag');
        $browser->request('GET', $guestsCard, server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);

        // A photo switched off: the page names another card; the old URL still answers, never kept
        $this->connection()->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $newCard = $this->cardUrl($browser, $token);
        self::assertNotSame($guestsCard, $newCard);
        $browser->request('GET', $guestsCard);
        self::assertResponseIsSuccessful();
        self::assertSame('no-cache, private', $browser->getResponse()->headers->get('Cache-Control'));

        // Stopped: no card, for the owner neither
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StopSharingPhotoWall(self::JOHN));
        TestingLogin::asPlayer($browser, self::JOHN);
        $browser->request('GET', $newCard);
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testALongJapaneseOrGermanNameFitsTheCard(): void
    {
        $browser = $this->browser();
        $this->seed();
        $token = $this->share();

        foreach (['ja' => 'とても長い名前のパズル愛好家さん東京都在住', 'de' => 'Maximilian-Alexander Schwarzenberg-Grünwald'] as $locale => $name) {
            $this->connection()->executeStatement('UPDATE player SET name = :name, locale = :locale WHERE id = :id', ['name' => $name, 'locale' => $locale, 'id' => self::JOHN]);
            $bytes = $this->card($browser, $this->cardUrl($browser, $token));
            self::assertNotFalse(getimagesizefromstring($bytes), $locale);
        }

        if (is_file(PhotoCollageCard::CJK_FONT)) {
            // The fallback has no digits nor Latin letters: only the Japanese runs take it
            self::assertSame([
                ['投稿者', PhotoCollageCard::CJK_FONT],
                [': Anna ', '/fonts/Rubik.ttf'],
                ['田中', PhotoCollageCard::CJK_FONT],
                [' 12', '/fonts/Rubik.ttf'],
                ['枚', PhotoCollageCard::CJK_FONT],
            ], PhotoCollageCard::runs('投稿者: Anna 田中 12枚', '/fonts/Rubik.ttf'));

            // A name without spaces after "by": the line keeps as much of the name as fits, never only "by"
            $fitted = PhotoCollageCard::fit('投稿者: とても長い名前のパズル愛好家さん東京都在住の田中', PhotoCollageCard::LIGHT_FONT, PhotoCollageCard::LINE_SIZE, PhotoCollageCard::TEXT_WIDTH, 1);
            self::assertCount(1, $fitted);
            self::assertStringStartsWith('投稿者: とても長い名前', $fitted[0]);
            self::assertStringEndsWith('…', $fitted[0]);
        }

        self::assertSame([['Grünwald', '/fonts/Rubik.ttf']], PhotoCollageCard::runs('Grünwald', '/fonts/Rubik.ttf'));
    }

    public function testUnknownTokensAndVersionsAreNotFound(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/g/' . str_repeat('A', 22) . '/card-0123456789abcdef.jpg');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/g/' . str_repeat('A', 22) . '/card-nothex.jpg');
        self::assertResponseStatusCodeSame(404);
    }

    private function share(): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(self::JOHN));
        $token = $this->connection()->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::JOHN]);
        self::assertIsString($token);

        return $token;
    }

    /**
     * @return string the card's path from the gallery page's og:image
     */
    private function cardUrl(KernelBrowser $browser, string $token): string
    {
        $crawler = $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();
        $url = (string) $crawler->filter('meta[property="og:image"]')->attr('content');
        self::assertMatchesRegularExpression('~^http://localhost/g/' . $token . '/card-[0-9a-f]{16}\.jpg$~', $url);

        return (string) parse_url($url, PHP_URL_PATH);
    }

    private function card(KernelBrowser $browser, string $path): string
    {
        $browser->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return (string) $browser->getResponse()->getContent();
    }

    private function seed(): void
    {
        $connection = $this->connection();
        $storage = self::getContainer()->get(Filesystem::class);
        $names = ['cover', 'second', 'third'];

        foreach ($names as $position => $name) {
            $path = 'players/p/john-' . $name . '.jpg';
            $storage->write($path, ExifPhotos::jpeg(80, 60, null));

            if ($position === 0) {
                $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => $path, 'id' => PuzzleSolvingTimeFixture::TIME_08]);
            } else {
                $connection->executeStatement(
                    'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                    ['id' => PuzzleSolvingTimeFixture::TIME_08, 'path' => $path, 'position' => $position + 1],
                );
            }
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => PuzzleSolvingTimeFixture::TIME_08],
        );
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
