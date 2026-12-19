<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The gallery pages cost a fixed number of statements (docs/features/galleries.md §5.1), pinned exactly - a higher
 * number is a bug to explain, not a new number. The second request is counted (the first warms the caches).
 *
 * - `/g/{token}`: the gallery (GetGallery) - then a redirect;
 * - the gallery page for a guest: the gallery, a page of its photos with their count, the card's facts (og:image);
 * - the card: the gallery and the card's facts (the drawing is kept on disk);
 * - the owner's pages (`photo_wall`, `my_galleries`, the gallery page as its owner): what every signed-in request
 *   loads plus the page's own;
 * - an album (G2): its page by token for a guest costs what the wall's does; the owner's `my_gallery` = the gallery + its
 *   items, `gallery_pick` = the gallery + a page of finishes, `photos_select` = a page of finishes (with the total).
 *
 * More photos add no statement.
 */
final class GalleryPagesQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;

    /** The account, the profile, unread conversations, unread notifications, (the Puzzled 2026 menu row's solve check: 2026-12-11 to 2026-12-19) */
    private const int SIGNED_IN_BASELINE = 4;

    public function testThePagesCost(): void
    {
        $browser = $this->browser();
        $this->photos(PuzzleSolvingTimeFixture::TIME_08);
        $token = $this->share();

        $budgets = [
            '/g/' . $token => 1,
            '/en/gallery/' . $token => 3,
        ];
        $counted = [];

        foreach (array_keys($budgets) as $url) {
            $counted[$url] = $this->measure($browser, $url);
        }

        $card = (string) parse_url((string) $browser->request('GET', '/en/gallery/' . $token)->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
        $budgets[$card] = 2;
        $counted[$card] = $this->measure($browser, $card);

        self::assertSame($budgets, $counted);

        // Signed in: the baseline of every signed-in request, measured on a page that reads nothing of its own
        TestingLogin::asPlayer($browser, self::OWNER);
        $albumId = $this->album();
        $signedIn = [
            '/en/gallery/' . $token => $this->measure($browser, '/en/gallery/' . $token),
            '/en/share-my-photos' => $this->measure($browser, '/en/share-my-photos'),
            '/en/my-galleries' => $this->measure($browser, '/en/my-galleries'),
            '/en/my-galleries/' . $albumId => $this->measure($browser, '/en/my-galleries/' . $albumId),
            '/en/my-galleries/' . $albumId . '/add-photos' => $this->measure($browser, '/en/my-galleries/' . $albumId . '/add-photos'),
            '/en/my-photos/select' => $this->measure($browser, '/en/my-photos/select'),
        ];
        // 2026-12-08 (G2): My galleries reads the player's albums too (+1); the membership only for a non-member at the cap
        // 2026-12-08 (G3): and "Shared with you" - the albums other players chose this one for (+1)
        $base = $signedIn['/en/my-galleries'] - 3;
        self::assertSame([
            '/en/gallery/' . $token => $base + 3,
            '/en/share-my-photos' => $base + 2,
            '/en/my-galleries' => $base + 3,
            '/en/my-galleries/' . $albumId => $base + 2,
            '/en/my-galleries/' . $albumId . '/add-photos' => $base + 2,
            '/en/my-photos/select' => $base + 1,
        ], $signedIn, 'The owner\'s pages: the wall (+ its page of photos with their count, + the card\'s facts), the albums, an album and its items, the picker');
        self::assertSame(self::SIGNED_IN_BASELINE, $base, 'What every signed-in request loads');

        // More photos: the same statements
        $others = $this->connection()->fetchFirstColumn(
            'SELECT id FROM puzzle_solving_time WHERE player_id = :owner AND team IS NULL AND suspicious = false AND id <> :shown ORDER BY id LIMIT 3',
            ['owner' => self::OWNER, 'shown' => PuzzleSolvingTimeFixture::TIME_08],
        );
        self::assertCount(3, $others);

        foreach ($others as $timeId) {
            assert(is_string($timeId));
            $this->photos($timeId);
        }

        self::assertCount(4, $browser->request('GET', '/en/gallery/' . $token)->filter('.rp-tile img'), 'No canary: the photos are not listed');

        self::assertSame($signedIn['/en/gallery/' . $token], $this->measure($browser, '/en/gallery/' . $token));
        $browser->getCookieJar()->clear();
        self::assertSame(3, $this->measure($browser, '/en/gallery/' . $token));

        // An album shared by link: its page costs a guest what the wall's does
        $albumToken = $this->connection()->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $albumId]);
        self::assertIsString($albumToken);
        self::assertSame(3, $this->measure($browser, '/en/gallery/' . $albumToken));

        // 2026-12-08 (G3): its owner pays one more - the readiness of the bar ("N photos are only yours", §5.4)
        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame(self::SIGNED_IN_BASELINE + 4, $this->measure($browser, '/en/gallery/' . $albumToken), 'The album\'s page for its owner');
    }

    /**
     * An album shared by link holding the shown finish
     */
    private function album(): string
    {
        $galleryId = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new CreateGallery($galleryId, self::OWNER, 'Album', null, GalleryVisibility::Link, resultIds: [PuzzleSolvingTimeFixture::TIME_08]));

        return $galleryId;
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertLessThan(400, $browser->getResponse()->getStatusCode(), $url);

        return $this->queryCount($browser);
    }

    private function share(): string
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(self::OWNER));
        $token = $this->connection()->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::OWNER]);
        self::assertIsString($token);

        return $token;
    }

    private function photos(string $timeId): void
    {
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $timeId . '.jpg', 'id' => $timeId]);
        $this->connection()->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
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
