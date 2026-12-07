<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ResetPhotoWallLink;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who opens a shared gallery (docs/features/galleries.md §3.2) - every surface reached by a token: `/g/`, the gallery
 * page and its card. Each state that must not open is the one 404 page with `no-store` for a guest and for a signed-in
 * stranger, next to a control that does open. **Add every new gallery surface (album pages, the profile row, "Shared
 * with you", event photos) here.**
 *
 * The owner is John (public, PLAYER_REGULAR) with TIME_08 (PUZZLE_500_02) shown to others.
 */
final class GalleryAccessCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_NAME = PlayerFixture::PLAYER_REGULAR_NAME;
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;

    public function testEveryStateThatMustNotOpenIsTheOne404PageOnEverySurface(): void
    {
        $browser = $this->browser();
        $this->seed();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new SharePhotoWall(self::OWNER));
        $token = $this->token();
        $card = $this->cardPath($browser, $token);

        // The control: a working link opens everywhere
        foreach ([null, self::STRANGER] as $viewer) {
            $this->as($browser, $viewer);
            foreach (['/en/gallery/' . $token, $card] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful('No canary: ' . $url);
            }
        }

        // Reset: the old token is nobody's
        $bus->dispatch(new ResetPhotoWallLink(self::OWNER));
        $this->assertClosed($browser, $token, $card, 'reset', ownerToo: true);
        $token = $this->token();
        $card = $this->cardPath($browser, $token);

        // Stopped
        $bus->dispatch(new StopSharingPhotoWall(self::OWNER));
        $this->assertClosed($browser, $token, $card, 'stopped', ownerToo: false);
        $bus->dispatch(new SharePhotoWall(self::OWNER, reuseOldLink: true));

        // Hidden by moderators
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = ' . TestClock::SQL_NOW . ' WHERE share_token = :token', ['token' => $token]);
        $this->assertClosed($browser, $token, $card, 'hidden by moderators', ownerToo: false);
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = NULL WHERE share_token = :token', ['token' => $token]);

        // Paused: the owner turned private after sharing
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $this->assertClosed($browser, $token, $card, 'paused', ownerToo: false);
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);

        // Back to shared: open again (the canary still sings)
        $this->as($browser, null);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();
    }

    public function testASecretPuzzlesPhotosAreNowhereInTheWall(): void
    {
        $browser = $this->browser();
        $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(self::OWNER));
        $token = $this->token();

        foreach (['hide_until', 'hide_image_until'] as $column) {
            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = '2099-12-31 00:00:00' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);

            foreach ([null, self::STRANGER, self::OWNER] as $viewer) {
                $this->as($browser, $viewer);
                $browser->request('GET', '/en/gallery/' . $token);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent(), $column);
            }

            $browser->request('GET', '/en/share-my-photos');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent(), 'The owner\'s preview = what the link shows');

            $gallery = self::getContainer()->get(GetGallery::class)->byTokenForGuests($token);
            self::assertNotNull($gallery);
            $facts = self::getContainer()->get(GetSharedResultPhotos::class)->cardFactsOfGallery($gallery);
            self::assertSame([[], 0, 0, 0], [$facts->photoPaths, $facts->photos, $facts->puzzles, $facts->pieces], 'The card counts nothing of it');

            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
        }

        // The control
        $this->as($browser, null);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertStringContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent());
    }

    public function testResultsNeedingVerificationAndImportedOnesAreNotInTheWall(): void
    {
        $browser = $this->browser();
        $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(self::OWNER));
        $token = $this->token();

        foreach (["suspicious = true", "created_via = 'event_import'"] as $change) {
            $before = $this->connection()->fetchAssociative('SELECT suspicious, created_via FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
            self::assertIsArray($before);
            $this->connection()->executeStatement("UPDATE puzzle_solving_time SET {$change} WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_08]);

            $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent(), $change);

            $this->connection()->executeStatement('UPDATE puzzle_solving_time SET suspicious = :suspicious, created_via = :via WHERE id = :id', [
                'suspicious' => $before['suspicious'] === true ? 'true' : 'false',
                'via' => $before['created_via'],
                'id' => PuzzleSolvingTimeFixture::TIME_08,
            ]);
        }
    }

    private function assertClosed(KernelBrowser $browser, string $token, string $card, string $state, bool $ownerToo): void
    {
        foreach ($ownerToo ? [null, self::STRANGER, self::OWNER] : [null, self::STRANGER] as $viewer) {
            $this->as($browser, $viewer);

            foreach (['/g/' . $token, '/en/gallery/' . $token, $card] as $url) {
                $browser->request('GET', $url);
                $who = $viewer ?? 'guest';
                self::assertResponseStatusCodeSame(404, "{$state}: {$url} ({$who})");
                self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'), "{$state}: {$url}");
                self::assertStringNotContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), "{$state}: {$url} names the owner");
            }
        }

        // The card has no owner's exception: it is the guests' rule for everybody
        $this->as($browser, self::OWNER);
        $browser->request('GET', $card);
        self::assertResponseStatusCodeSame(404, "{$state}: the owner's own card");
    }

    private function as(KernelBrowser $browser, null|string $viewer): void
    {
        $browser->getCookieJar()->clear();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }
    }

    private function cardPath(KernelBrowser $browser, string $token): string
    {
        $this->as($browser, null);
        $crawler = $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();

        return (string) parse_url((string) $crawler->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
    }

    private function token(): string
    {
        $token = $this->connection()->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::OWNER]);
        self::assertIsString($token);

        return $token;
    }

    private function seed(): void
    {
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/john-cover.jpg', 'id' => PuzzleSolvingTimeFixture::TIME_08]);
        $this->connection()->executeStatement(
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
