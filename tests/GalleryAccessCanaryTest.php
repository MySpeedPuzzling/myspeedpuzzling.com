<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\ChangeGalleryVisibility;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\ResetGalleryLink;
use SpeedPuzzling\Web\Message\ResetPhotoWallLink;
use SpeedPuzzling\Web\Message\ShareGalleryWith;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who opens a shared gallery (docs/features/galleries.md §3.2) - every surface reached by a token: `/g/`, the gallery
 * page and its card. Each state that must not open is the one 404 page with `no-store` for a guest and for a signed-in
 * stranger, next to a control that does open. **Add every new gallery surface (album pages, the profile row, "Shared
 * with you", event photos) here.**
 *
 * The owner is John (public, PLAYER_REGULAR) with TIME_08 (PUZZLE_500_02) shown to others - on his photo wall (G1) and
 * in an album of his shared by link (G2), with chosen people or on his profile (G3: CHOSEN is Michael).
 */
final class GalleryAccessCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_NAME = PlayerFixture::PLAYER_REGULAR_NAME;
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;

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

    /**
     * Albums (G2): the same 404 matrix on `/g/`, the album's page and its card - Only me, a reset link, hidden by
     * moderators, Paused (the owner turned private after sharing). The owner still opens their own album by its token
     * (GalleryAccess: the owner sees every state of theirs), never its card.
     */
    public function testEveryStateThatMustNotOpenIsTheOne404PageOnEveryAlbumSurface(): void
    {
        $browser = $this->browser();
        $this->seed();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $album = $this->album();
        $token = $this->albumToken($album);
        $card = $this->cardPath($browser, $token);

        // The control: a working link opens everywhere
        $this->assertOpen($browser, $token, $card);

        // Only me
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::OnlyMe));
        $this->assertClosed($browser, $token, $card, 'album only me', ownerToo: false);
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Link, reuseOldLink: true));
        $token = $this->albumToken($album);
        $card = $this->cardPath($browser, $token);
        $this->assertOpen($browser, $token, $card);

        // Reset: the old token is nobody's
        $bus->dispatch(new ResetGalleryLink($album, self::OWNER));
        $this->assertClosed($browser, $token, $card, 'album reset', ownerToo: true);
        $token = $this->albumToken($album);
        $card = $this->cardPath($browser, $token);

        // Hidden by moderators
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $album]);
        $this->assertClosed($browser, $token, $card, 'album hidden by moderators', ownerToo: false);
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = NULL WHERE id = :id', ['id' => $album]);

        // Paused: the owner turned private after sharing
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $this->assertClosed($browser, $token, $card, 'album paused', ownerToo: false);
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);

        // Back to shared: open again (the canary still sings)
        $this->assertOpen($browser, $token, $card);
    }

    /**
     * Albums (G2): a secret puzzle's finish, one needing verification and an imported one are in nobody's view of the
     * album and on no card - the owner's page keeps the item, marked, never as shown
     */
    public function testAnAlbumShowsNoSecretPuzzleNoFinishNeedingVerificationAndNoImportedOne(): void
    {
        $browser = $this->browser();
        $this->seed();
        $album = $this->album();
        $token = $this->albumToken($album);

        $changes = [
            'hide_until' => ["UPDATE puzzle SET hide_until = '2099-12-31 00:00:00' WHERE id = :puzzle", 'UPDATE puzzle SET hide_until = NULL WHERE id = :puzzle', 'hidden_puzzle'],
            'hide_image_until' => ["UPDATE puzzle SET hide_image_until = '2099-12-31 00:00:00' WHERE id = :puzzle", 'UPDATE puzzle SET hide_image_until = NULL WHERE id = :puzzle', 'hidden_puzzle'],
            'needs verification' => ['UPDATE puzzle_solving_time SET suspicious = true WHERE id = :time', 'UPDATE puzzle_solving_time SET suspicious = false WHERE id = :time', 'needs_verification'],
            'imported' => ["UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :time", 'UPDATE puzzle_solving_time SET created_via = :via WHERE id = :time', null],
        ];
        $via = $this->connection()->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $parameters = ['puzzle' => PuzzleFixture::PUZZLE_500_02, 'time' => PuzzleSolvingTimeFixture::TIME_08];

        foreach ($changes as $change => [$apply, $revert, $badge]) {
            $this->connection()->executeStatement($apply, $parameters);

            foreach ([null, self::STRANGER, self::OWNER] as $viewer) {
                $this->as($browser, $viewer);
                $browser->request('GET', '/en/gallery/' . $token);
                self::assertResponseIsSuccessful($change);
                self::assertStringNotContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent(), $change . ' for ' . ($viewer ?? 'guest'));
            }

            $gallery = self::getContainer()->get(GetGallery::class)->byTokenForGuests($token);
            self::assertNotNull($gallery);
            $facts = self::getContainer()->get(GetSharedResultPhotos::class)->cardFactsOfGallery($gallery);
            self::assertSame([[], 0, 0, 0], [$facts->photoPaths, $facts->photos, $facts->puzzles, $facts->pieces], $change . ': the card counts nothing of it');

            // The owner's page keeps the item, never as shown
            $crawler = $browser->request('GET', '/en/my-galleries/' . $album);
            self::assertResponseIsSuccessful();
            $state = $crawler->filter('[data-testid="my-gallery-item-state"]');
            self::assertCount(1, $state, $change . ': the item is marked for the owner');
            self::assertNotSame('shown', $state->attr('data-state'));

            if ($badge !== null) {
                self::assertSame($badge, $state->attr('data-state'), $change);
            }

            $this->connection()->executeStatement($revert, [...$parameters, 'via' => $via]);
        }

        // The control
        $this->as($browser, null);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertStringContainsString('players/p/john-cover.jpg', (string) $browser->getResponse()->getContent());
    }

    /**
     * G3, the full matrix of §3.2 for "Chosen people" and "On my profile" on `/g/`, the page and the card - for a guest,
     * a stranger and the chosen person: a block either way, a private owner with and without the allow list, the choice
     * after a switch to Only me, moderators' hide. Every view sends `no-store`; the card is the guests' rule for everybody
     * (never a chosen gallery's, a profile gallery's only of a public owner).
     */
    public function testChosenPeopleAndTheProfileFollowTheMatrixOnEverySurface(): void
    {
        $browser = $this->browser();
        $this->seed();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $album = $this->album();
        $token = $this->albumToken($album);
        $card = $this->cardPath($browser, $token);

        // "Report gallery" of a link by its id: never without the proof the page renders (§4.3), a made-up one neither
        $this->as($browser, self::STRANGER);
        $proof = self::getContainer()->get(GalleryReportProof::class)->of($album, $token);
        foreach (['', '?proof=0123456789abcdef'] as $query) {
            $browser->request('GET', '/en/report/gallery/' . $album . $query);
            self::assertResponseStatusCodeSame(404, "the report of a link by its id{$query}");
        }
        $browser->request('GET', '/en/report/gallery/' . $album . '?proof=' . $proof);
        self::assertResponseIsSuccessful('No canary: the report with the proof');

        // On my profile, public owner: everybody, the card too
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Profile));
        $this->assertMatrix($browser, $album, $token, $card, 'profile, public owner', guest: true, stranger: true, chosen: true, cardOpens: true);

        // Chosen people: the chosen person only, never a card
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Chosen));
        $this->assertMatrix($browser, $album, $token, $card, 'chosen, nobody chosen yet', guest: false, stranger: false, chosen: false, cardOpens: false);
        $bus->dispatch(new ShareGalleryWith($album, self::OWNER, self::CHOSEN));
        $this->assertMatrix($browser, $album, $token, $card, 'chosen', guest: false, stranger: false, chosen: true, cardOpens: false);

        // A block either way outranks the choice
        foreach ([[self::OWNER, self::CHOSEN], [self::CHOSEN, self::OWNER]] as [$blocker, $blocked]) {
            $bus->dispatch(new BlockUser($blocker, $blocked));
            $this->assertMatrix($browser, $album, $token, $card, "chosen, {$blocker} blocked {$blocked}", guest: false, stranger: false, chosen: false, cardOpens: false);
            $this->connection()->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => $blocker]);
        }

        // A private owner: being chosen never unmasks - only with the allow list too
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $this->assertMatrix($browser, $album, $token, $card, 'chosen, private owner', guest: false, stranger: false, chosen: false, cardOpens: false);
        $this->connection()->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (gen_random_uuid(), :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );
        $this->assertMatrix($browser, $album, $token, $card, 'chosen, private owner, on the list', guest: false, stranger: false, chosen: true, cardOpens: false);

        // On the profile of a private owner: the allow list only, no card (it is the guests')
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Profile));
        $this->assertMatrix($browser, $album, $token, $card, 'profile, private owner', guest: false, stranger: false, chosen: true, cardOpens: false);
        $this->connection()->executeStatement('DELETE FROM private_profile_viewer WHERE owner_id = :owner', ['owner' => self::OWNER]);
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);

        // The choice is kept through Only me, and means nothing there
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::OnlyMe));
        $this->assertMatrix($browser, $album, $token, $card, 'only me with a chosen row', guest: false, stranger: false, chosen: false, cardOpens: false);

        // Hidden by moderators
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Chosen));
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $album]);
        $this->assertMatrix($browser, $album, $token, $card, 'chosen, hidden by moderators', guest: false, stranger: false, chosen: false, cardOpens: false);
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = NULL WHERE id = :id', ['id' => $album]);

        // The canary still sings
        $this->assertMatrix($browser, $album, $token, $card, 'chosen again', guest: false, stranger: false, chosen: true, cardOpens: false);
    }

    /**
     * G3: the profile's galleries row and "Shared with you" lock the shared cache (GalleryAccess::hasShownSharedGallery())
     * whenever they list an album for who the viewer is - chosen, or on a private owner's allow list - and never for a
     * public owner's profile album, which is everybody's
     */
    public function testTheProfileRowAndSharedWithYouLockTheSharedCacheForWhoTheViewerIs(): void
    {
        $browser = $this->browser();
        $this->seed();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $album = $this->album();
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Chosen));
        $bus->dispatch(new ShareGalleryWith($album, self::OWNER, self::CHOSEN));
        $profile = '/en/player-profile/' . self::OWNER;

        $locks = function (null|string $viewer, string $url, bool $listed, bool $locked, string $state) use ($browser): void {
            $this->as($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful("{$state}: {$url}");
            self::assertSame($listed, str_contains((string) $browser->getResponse()->getContent(), 'Canary album'), "{$state}: {$url} lists the album");
            self::assertSame($locked, self::getContainer()->get(GalleryAccess::class)->hasShownSharedGallery(), "{$state}: {$url} locks the shared cache");
        };

        $locks(self::CHOSEN, $profile, true, true, 'chosen');
        $locks(self::CHOSEN, '/en/my-galleries', true, true, 'chosen');
        $locks(self::STRANGER, $profile, false, false, 'chosen, a stranger');

        // On the profile of a public owner: everybody's, no lock (the control)
        $bus->dispatch(new ChangeGalleryVisibility($album, self::OWNER, GalleryVisibility::Profile));
        $locks(self::STRANGER, $profile, true, false, 'profile, public owner');

        // On the profile of a private owner: the allow list only, and locked
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $this->connection()->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (gen_random_uuid(), :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );
        $locks(self::CHOSEN, $profile, true, true, 'profile, private owner, on the list');
    }

    private function assertMatrix(KernelBrowser $browser, string $album, string $token, string $card, string $state, bool $guest, bool $stranger, bool $chosen, bool $cardOpens): void
    {
        foreach ([[null, $guest], [self::STRANGER, $stranger], [self::CHOSEN, $chosen]] as [$viewer, $opens]) {
            $this->as($browser, $viewer);
            $who = $viewer ?? 'guest';

            foreach (['/g/' . $token, '/en/gallery/' . $token] as $url) {
                $browser->request('GET', $url);
                self::assertSame($opens ? ($url === '/en/gallery/' . $token ? 200 : 302) : 404, $browser->getResponse()->getStatusCode(), "{$state}: {$url} ({$who})");
                self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'), "{$state}: {$url} ({$who})");
            }

            if ($opens) {
                self::assertStringContainsString('players/p/john-cover.jpg', $this->pageOf($browser, $token), "{$state}: no canary ({$who})");
            } else {
                self::assertStringNotContainsString(self::OWNER_NAME, self::withoutTheOwnersMenu($browser, $viewer), "{$state}: the 404 names the owner ({$who})");
            }

            $browser->request('GET', $card);
            self::assertSame($cardOpens ? 200 : 404, $browser->getResponse()->getStatusCode(), "{$state}: the card ({$who})");

            // "Report gallery" by its id: Chosen and the profile are reached by who the viewer is, no proof - so the
            // report opens exactly when the album does
            if ($viewer !== null) {
                $browser->request('GET', '/en/report/gallery/' . $album);
                self::assertSame($opens ? 200 : 404, $browser->getResponse()->getStatusCode(), "{$state}: the report by id ({$who})");
            }
        }
    }

    private function assertOpen(KernelBrowser $browser, string $token, string $card): void
    {
        foreach ([null, self::STRANGER] as $viewer) {
            $this->as($browser, $viewer);

            foreach (['/en/gallery/' . $token, $card] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful('No canary: ' . $url);
            }

            self::assertStringContainsString('players/p/john-cover.jpg', $this->pageOf($browser, $token), 'No canary: the album shows no photo');
        }
    }

    private function pageOf(KernelBrowser $browser, string $token): string
    {
        $browser->request('GET', '/en/gallery/' . $token);

        return (string) $browser->getResponse()->getContent();
    }

    /**
     * John's album "Shared by link" holding TIME_08
     */
    private function album(): string
    {
        $album = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($album, self::OWNER, 'Canary album', null, GalleryVisibility::Link, resultIds: [PuzzleSolvingTimeFixture::TIME_08]));

        return $album;
    }

    private function albumToken(string $album): string
    {
        $token = $this->connection()->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $album]);
        self::assertIsString($token);

        return $token;
    }

    /**
     * The owner reads his own name in the head of the computer's menu Me: that one element is left out, for him alone.
     * Everything else on the page is looked at, and for everybody else the whole page.
     */
    private static function withoutTheOwnersMenu(KernelBrowser $browser, null|string $viewer): string
    {
        $page = (string) $browser->getResponse()->getContent();

        if ($viewer !== self::OWNER) {
            return $page;
        }

        $page = (string) preg_replace('~<span class="desk-me-who"><b>' . preg_quote(self::OWNER_NAME, '~') . '</b>~', '', $page, -1, $count);
        self::assertLessThanOrEqual(1, $count, 'The owner\'s menu Me names him once (the card\'s address has no menu)');

        return $page;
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
                self::assertStringNotContainsString(self::OWNER_NAME, self::withoutTheOwnersMenu($browser, $viewer), "{$state}: {$url} names the owner");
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
