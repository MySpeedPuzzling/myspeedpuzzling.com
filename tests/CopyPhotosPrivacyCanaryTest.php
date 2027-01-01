<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The photos of a player's copy are theirs alone (docs/features/collections/home-collection/README.md "Photos of your
 * copy"). The canary: the owner of a PUBLIC collection (and of a public main collection) keeps photos of two copies -
 * and nothing another player or a guest can open carries an object key, the storage prefix, a presigned URL or a
 * caption: not the collection's page, the main collection, the library, the puzzle, the profile, the marketplace, the
 * API. The owner sees them in the section of their copy only. **Add every new surface that shows a collection, its
 * puzzles or a list made from them here.**
 */
final class CopyPhotosPrivacyCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string OTHER = PlayerFixture::PLAYER_REGULAR;

    // Words that appear nowhere else in the app
    private const string CAPTION = 'pangolin-dented-corner';
    private const string THUMB_CAPTION = 'okapi-missing-edge';

    /**
     * @return iterable<string, array{null|string, list<string>}>
     */
    public static function provideViewers(): iterable
    {
        $public = [
            '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC,
            '/en/puzzle-collection/' . self::OWNER,
            '/en/puzzle-library/' . self::OWNER,
            '/en/sell-swap-list/' . self::OWNER,
            '/en/player-profile/' . self::OWNER,
            '/en/player-results/' . self::OWNER,
            '/en/player-result-rows/' . self::OWNER . '?offset=0',
            '/en/activity-calendar/' . self::OWNER,
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_03,
            '/en/marketplace',
        ];

        yield 'another player' => [self::OTHER, [...$public, '/en/my-data?tab=puzzles', '/en/my-profile']];
        yield 'a guest' => [null, $public];
    }

    /**
     * @param list<string> $pages
     */
    #[DataProvider('provideViewers')]
    public function testNothingAnybodyElseOpensCarriesThePhotos(null|string $viewer, array $pages): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        foreach ($pages as $page) {
            $browser->followRedirects();
            $browser->request('GET', $page);
            $browser->followRedirects(false);

            self::assertResponseIsSuccessful($page);
            $this->assertCarriesNoPhoto((string) $browser->getInternalResponse()->getContent(), $secrets, $page);

            if (CollectionListAnswers::areFetchedBy($page)) {
                $this->assertCarriesNoPhoto(CollectionListAnswers::everything($browser, $page, [PuzzleFixture::PUZZLE_500_01]), $secrets, 'what it fetches: ' . $page);
            }
        }

        // The section of the owner's copy is not there for anybody else
        foreach ([CollectionItemFixture::ITEM_01, CollectionItemFixture::ITEM_12] as $itemId) {
            $browser->request('GET', '/en/your-copy/' . $itemId . '/photos');
            self::assertContains($browser->getResponse()->getStatusCode(), $viewer === null ? [302] : [404]);
            $this->assertCarriesNoPhoto((string) $browser->getResponse()->getContent(), $secrets, 'the section');
        }
    }

    /**
     * "Adding together": a person who may remove any puzzle of the list still gets no photo of a copy
     */
    public function testAPersonWhoManagesTheListGetsNoPhoto(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();

        foreach (SharedCollectionSetup::whatAManagerGets($browser, self::OTHER, CollectionFixture::COLLECTION_PUBLIC, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_04) as $where => $content) {
            $this->assertCarriesNoPhoto($content, $secrets, $where);
        }
    }

    /**
     * An organization's collection (docs/features/collections/organization-collections.md O3): the team manages it and
     * still gets no photo of the holder's copy
     */
    public function testTheTeamOfAnOrganizationsCollectionGetsNoPhoto(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();

        foreach (SharedCollectionSetup::whatTheTeamGets($browser, PlayerFixture::PLAYER_WITH_FAVORITES, CollectionFixture::COLLECTION_PUBLIC, OrganizationFixture::ORGANIZATION_RIVERBEND, PuzzleFixture::PUZZLE_500_01) as $where => $content) {
            $this->assertCarriesNoPhoto($content, $secrets, $where);
        }
    }

    /**
     * Not even the owner gets them on a collection page, a card or a list: the lists are shared between viewers. The
     * photos are in the section of the copy - nowhere else.
     */
    public function testTheOwnerSeesThemInTheSectionOfTheCopyOnly(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();
        TestingLogin::asPlayer($browser, self::OWNER);

        foreach (
            [
                '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC,
                '/en/puzzle-collection/' . self::OWNER,
                '/en/puzzle-library/' . self::OWNER,
                '/en/player-profile/' . self::OWNER,
                '/en/player-results/' . self::OWNER,
                '/en/my-profile',
                '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
                '/en/my-data?tab=puzzles',
                '/en/export-puzzler-data/' . self::OWNER . '/library/json',
            ] as $page
        ) {
            $browser->followRedirects();
            $browser->request('GET', $page);
            $browser->followRedirects(false);

            self::assertResponseIsSuccessful($page);
            $this->assertCarriesNoPhoto((string) $browser->getInternalResponse()->getContent(), $secrets, $page);

            if (CollectionListAnswers::areFetchedBy($page)) {
                $this->assertCarriesNoPhoto(CollectionListAnswers::everything($browser, $page, [PuzzleFixture::PUZZLE_500_01]), $secrets, 'what it fetches: ' . $page);
            }
        }

        // What the canary looks for is really there where the owner may see it - otherwise it would prove nothing
        $content = '';

        foreach ([CollectionItemFixture::ITEM_01, CollectionItemFixture::ITEM_12] as $itemId) {
            $browser->request('GET', '/en/your-copy/' . $itemId . '/photos');
            self::assertResponseIsSuccessful();
            $content .= (string) $browser->getResponse()->getContent();
        }

        foreach ([...$secrets, 'private/copies/', 'X-Amz-Signature', '-thumb.jpg'] as $secret) {
            self::assertStringContainsString($secret, $content);
        }
    }

    public function testTheApiCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();

        // Another player's app reading the public collections, and the owner's own app alike
        foreach ([self::OTHER, self::OWNER] as $playerId) {
            OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
                $browser,
                OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
                $playerId,
                ['profile:read', 'collections:read', 'results:read', 'statistics:read'],
            ));

            foreach (
                [
                    '/api/v1/players/' . self::OWNER . '/collections',
                    '/api/v1/players/' . self::OWNER . '/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items',
                    '/api/v1/players/' . self::OWNER . '/collections/default/items',
                    '/api/v1/me/collections',
                    '/api/v1/me/collections/default/items',
                    '/api/v1/me/library',
                ] as $url
            ) {
                $browser->request('GET', $url);

                self::assertResponseIsSuccessful($url);
                $this->assertCarriesNoPhoto((string) $browser->getResponse()->getContent(), $secrets, $url);
            }
        }
    }

    /**
     * Galleries G1: the owner's shared photos (the photo wall) are photos of results - never of a copy, for whoever
     * opens the link, nor on the owner's own sharing pages
     */
    public function testTheSharedPhotoWallCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::OWNER));
        $token = self::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::OWNER]);
        self::assertIsString($token);

        foreach ([[null, ['/en/gallery/' . $token]], [self::OTHER, ['/en/gallery/' . $token]], [self::OWNER, ['/en/gallery/' . $token, '/en/share-my-photos', '/en/my-galleries']]] as [$viewer, $pages]) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as $page) {
                $browser->request('GET', $page);
                self::assertResponseIsSuccessful($page);
                $this->assertCarriesNoPhoto((string) $browser->getResponse()->getContent(), $secrets, $page);
            }
        }
    }

    /**
     * Galleries E3: the owner's Community upload at an event - its page, for a guest, another player, the owner (their
     * own upload with its menu) and the event's team (manage mode), carries the event's photo, never the copy's
     */
    public function testTheEventsCommunityTabCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $upload = \SpeedPuzzling\Web\Tests\EventPhotoSeeding::pathOf($connection, \SpeedPuzzling\Web\Tests\EventPhotoSeeding::community($connection, \SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture::COMPETITION_WJPC_2024, self::OWNER));
        $page = '/en/events/wjpc-2024/photos?view=community';

        foreach ([null, self::OTHER, self::OWNER, \SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString($upload, $content, 'No canary: the upload is not on the page');
            $this->assertCarriesNoPhoto($content, $secrets, $page);
        }
    }

    /**
     * Galleries G2: an album of the owner, shared by link, holding their finish of a puzzle whose copy has photos
     * (TIME_34, PUZZLE_500_03 = ITEM_12) - its token page, for whoever opens it, and the owner's own album pages carry
     * the result's photo, never the copy's
     */
    public function testAnAlbumCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $secrets = $this->ownerWithPhotos();
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/p/album-finish.jpg' WHERE id = :id", ['id' => \SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_34]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => \SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_34]);
        $album = Uuid::uuid7()->toString();
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($album, self::OWNER, 'Album', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Link, resultIds: [\SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_34]));
        $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $album]);
        self::assertIsString($token);
        $tokenPage = '/en/gallery/' . $token;

        // G3: on the owner's profile (its row, `player_galleries`), for chosen people ("Shared with you") and the people's
        // page
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ChangeGalleryVisibility($album, self::OWNER, \SpeedPuzzling\Web\Value\GalleryVisibility::Profile));
        $chosen = Uuid::uuid7()->toString();
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($chosen, self::OWNER, 'Chosen', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Chosen, resultIds: [\SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture::TIME_34]));
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ShareGalleryWith($chosen, self::OWNER, self::OTHER));
        $profilePages = ['/en/player-profile/' . self::OWNER, '/en/player-profile/' . self::OWNER . '/galleries'];

        foreach ([[null, [$tokenPage, ...$profilePages]], [self::OTHER, [$tokenPage, ...$profilePages, '/en/my-galleries']], [self::OWNER, [$tokenPage, '/en/my-galleries', '/en/my-galleries/' . $album, '/en/my-galleries/' . $album . '/add-photos', '/en/my-galleries/' . $chosen . '/people', ...$profilePages]]] as [$viewer, $pages]) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as $page) {
                $browser->request('GET', $page);
                self::assertResponseIsSuccessful($page);
                $content = (string) $browser->getResponse()->getContent();
                $this->assertCarriesNoPhoto($content, $secrets, $page);

                if ($page === $tokenPage) {
                    self::assertStringContainsString('album-finish.jpg', $content, 'No canary: the album shows no photo.');
                }
            }
        }
    }

    /**
     * Two copies of the owner with photos: ITEM_01 in the PUBLIC collection, ITEM_12 in the main collection
     *
     * @return list<string> what must never show up: the object names and the captions
     */
    private function ownerWithPhotos(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $secrets = [self::CAPTION, self::THUMB_CAPTION];

        foreach ([CollectionItemFixture::ITEM_01 => self::CAPTION, CollectionItemFixture::ITEM_12 => self::THUMB_CAPTION] as $itemId => $caption) {
            $item = $entityManager->find(CollectionItem::class, $itemId);
            self::assertNotNull($item);
            self::assertSame(self::OWNER, $item->player->id->toString());

            $name = bin2hex(random_bytes(16));
            $directory = CopyPhotoLimits::directoryOf(self::OWNER);
            $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $directory . $name . '.jpg', $directory . $name . '-thumb.jpg', 0, $caption, null, TestClock::now()));
            $secrets[] = $name;
        }

        $entityManager->flush();
        $entityManager->clear();

        return $secrets;
    }

    /**
     * @param list<string> $secrets
     */
    private function assertCarriesNoPhoto(string $content, array $secrets, string $where): void
    {
        foreach ([...$secrets, 'private/copies', 'private%2Fcopies', 'private\/copies', 'X-Amz-Signature', 'X-Amz-Credential', '-thumb.jpg'] as $secret) {
            self::assertStringNotContainsString($secret, $content, $where . ' carries ' . $secret);
        }
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): the owner solved the puzzles of the photographed
     * copies this year - the story shows the puzzles' own pictures, never a photo of the copy: to the owner, to an
     * admin's preview of it, to anybody else's own story, to a guest on the owner's opt-in public page
     */
    public function testThePuzzledStoryCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        $secrets = $this->ownerWithPhotos();
        $connection = self::getContainer()->get(Connection::class);
        YearRecapSeeding::result($connection, self::OWNER, PuzzleFixture::PUZZLE_500_01, '2026-02-02 10:00:00');
        YearRecapSeeding::result($connection, self::OWNER, PuzzleFixture::PUZZLE_500_03, '2026-03-03 10:00:00');

        foreach ([self::OWNER => '/en/puzzled/2026', PlayerFixture::PLAYER_ADMIN => '/en/puzzled/2026?as=player4', self::OTHER => '/en/puzzled/2026'] as $viewer => $url) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $this->assertCarriesNoPhoto((string) $browser->getResponse()->getContent(), $secrets, $url);
        }

        // The owner's opt-in public page (docs/features/puzzled-2026.md "The public page"), watched by a guest
        $connection->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => self::OWNER]);
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/puzzled/2026/player4');
        self::assertResponseIsSuccessful();
        $this->assertCarriesNoPhoto((string) $browser->getResponse()->getContent(), $secrets, 'the public page');
    }
}
