<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventPhotos;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Community tab's uploads (docs/features/galleries.md §3.3, §4.2-§4.8, §6.5, §7; E3): the upload for a signed-in
 * player (a guest is asked to sign in), each upload's credit (masked: "A puzzler", no id anywhere), its ⋯ menu - Delete
 * for its uploader, Hide / Show again for the team, Report photo and Block this player for everybody else -, the
 * report and the block, the organisers' notification, the moderators' Remove photo, and EVENT_COMMUNITY_UPLOADS off.
 *
 * WJPC 2024: public, its team = the admin. PLAYER_REGULAR uploads, PLAYER_WITH_STRIPE is a stranger (and the Results
 * Cup's organiser); PLAYER_WITH_FAVORITES is on PLAYER_PRIVATE's allow list.
 */
final class CommunityEventPhotosControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string PAGE = '/en/events/wjpc-2024/photos?view=community';
    private const string ATTACH = '/en/event-photos/' . self::EVENT . '/community/attach';
    private const string TEAM = PlayerFixture::PLAYER_ADMIN;
    private const string UPLOADER = PlayerFixture::PLAYER_REGULAR;
    private const string STRANGER = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAPlayerUploadsAndDeletesTheirOwnPhoto(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::UPLOADER);
        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $upload = $crawler->filter('[data-testid="event-photos-upload-community"] [data-controller="event-photos-upload"]');
        self::assertCount(1, $upload);
        self::assertStringContainsString('/community/attach', (string) $upload->attr('data-event-photos-upload-attach-url-value'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-rights"]'));
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-private-note"]'), 'A public player is credited by name');
        $token = (string) $upload->attr('data-event-photos-upload-token-value');

        $stashToken = EventPhotoSeeding::stashed(self::getContainer(), self::UPLOADER, ExifPhotos::jpeg(64, 48, null));
        $this->attach($browser, 'nope', $stashToken);
        self::assertResponseStatusCodeSame(403);
        $this->attach($browser, $token, $stashToken, rights: false);
        self::assertResponseStatusCodeSame(422);
        $photoId = Uuid::uuid7()->toString();
        $this->attach($browser, $token, $stashToken, photoId: $photoId);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->uploadCount());

        // Their photo, credited to them, with Delete; the rights are not asked again
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-rights"]'));
        $tile = $crawler->filter('[data-testid="event-photos-upload-item"]');
        self::assertCount(1, $tile);
        self::assertCount(1, $tile->filter('[data-testid="event-photos-upload-delete"]'));
        self::assertCount(0, $tile->filter('[data-testid="event-photos-upload-report"]'), 'Never one\'s own');
        self::assertCount(0, $tile->filter('[data-testid="event-photos-upload-hide"]'));
        self::assertSame('John Doe', trim($tile->filter('.ep-upload-caption a')->text()));

        $browser->submit($tile->filter('[data-testid="event-photos-upload-delete"]')->form());
        self::assertResponseRedirects();
        self::assertSame(0, $this->uploadCount());
    }

    public function testAGuestIsAskedToSignInAndSeesNoMenuButReport(): void
    {
        $browser = $this->browser();
        EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-sign-in"]'));
        self::assertCount(0, $crawler->filter('[data-controller="event-photos-upload"]'));
        $tile = $crawler->filter('[data-testid="event-photos-upload-item"]');
        self::assertCount(1, $tile);
        self::assertStringContainsString('/login?return=', (string) $tile->filter('[data-testid="event-photos-upload-report"]')->attr('href'));
        self::assertCount(0, $tile->filter('[data-testid="event-photos-upload-block"], [data-testid="event-photos-upload-delete"], [data-testid="event-photos-upload-hide"]'));
        self::assertStringContainsString('support@', $tile->filter('[data-testid="event-photos-upload-report-without-account"]')->text(), 'The support e-mail right under Report (§4.3)');
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-report-sign-in"]'));
        self::assertStringContainsString('support@', $crawler->filter('[data-testid="event-photos-report-line"]')->text());
    }

    /**
     * Q 4: a private uploader is "A puzzler" for anybody who may not see them - no name, no id anywhere in the page (the
     * image URLs carry none: the path has no player id), also in the team's manage mode
     */
    public function testAPrivateUploadersIdIsNowhereInThePage(): void
    {
        $browser = $this->browser();
        EventPhotoSeeding::community($this->connection(), self::EVENT, PlayerFixture::PLAYER_PRIVATE);

        foreach ([null, self::STRANGER, self::TEAM] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $crawler = $browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-masked"]'), (string) $viewer);
            self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $browser->getResponse()->getContent(), (string) $viewer);
        }

        // On her allow list: her name
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-upload-masked"]'));

        // Their own page: a note that others see "A puzzler"
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-private-note"]'));
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-upload-masked"]'), 'Their own photo is theirs');
    }

    public function testTheTeamHidesAnUploadNobodyElseSeesAndItsUploaderSeesItMarked(): void
    {
        $browser = $this->browser();
        EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-team-note"]'));
        $browser->submit($crawler->filter('[data-testid="event-photos-upload-hide"]')->form());
        self::assertResponseRedirects();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-hidden-badge"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-show"]'));

        TestingLogin::asPlayer($browser, self::STRANGER);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-upload-item"]'));

        TestingLogin::asPlayer($browser, self::UPLOADER);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-hidden-own"]'));

        // Nobody but the team hides: not found
        TestingLogin::asPlayer($browser, self::STRANGER);
        $photo = $this->connection()->fetchOne("SELECT id FROM event_photo WHERE kind = 'community'");
        self::assertIsString($photo);
        $browser->request('POST', '/en/event-photos/photo/' . $photo . '/unhide', ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAStrangerReportsAPhotoAsShowingThemAndBlocksItsUploader(): void
    {
        $browser = $this->browser();
        $photoId = EventPhotoSeeding::community($this->connection(), self::EVENT, PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($browser, self::STRANGER);

        $crawler = $browser->request('GET', self::PAGE);
        $tile = $crawler->filter('[data-testid="event-photos-upload-item"]');
        $reportUrl = (string) $tile->filter('[data-testid="event-photos-upload-report"]')->attr('href');
        self::assertSame($reportUrl, $tile->filter('a[data-photo-viewer-target="item"]')->attr('data-report-url'), 'Report photo in the viewer too');

        $crawler = $browser->request('GET', $reportUrl);
        self::assertResponseIsSuccessful();
        $browser->submit($crawler->filter('[data-testid="content-report-form"]')->form(), ['content_report_form[reason]' => 'privacy']);
        self::assertResponseRedirects();
        self::assertSame('privacy', $this->connection()->fetchOne("SELECT reason FROM content_report WHERE subject_type = 'event_photo' AND subject_id = :id", ['id' => $photoId]));

        // Block a masked uploader from their photo (App Store 1.2): back to the page, the photo gone for the blocker
        $browser->submit($tile->filter('[data-testid="event-photos-upload-block"]')->form());
        self::assertResponseRedirects();
        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => self::STRANGER, 'blocked' => PlayerFixture::PLAYER_PRIVATE]));
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-upload-item"]'));

        // Their blocklist: a masked row ("Hidden Puzzler"), never her name, code or id (BlocklistCanaryTest)
        $crawler = $browser->request('GET', '/en/blocked-users');
        self::assertCount(1, $crawler->filter('[data-testid="blocked-player-masked"]'));
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());

        // A photo they no longer see is not reported, nor is one's own
        $browser->request('GET', $reportUrl);
        self::assertResponseStatusCodeSame(404);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', $reportUrl);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheModeratorsSeeTheReportedPhotoAndRemoveIt(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $photoId = EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER);
        $path = EventPhotoSeeding::pathOf($connection, $photoId);
        TestingLogin::asPlayer($browser, self::STRANGER);
        $crawler = $browser->request('GET', '/en/report/event_photo/' . $photoId);
        $browser->submit($crawler->filter('[data-testid="content-report-form"]')->form(), ['content_report_form[reason]' => 'inappropriate_photo']);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', '/admin/moderation');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="content-report-event-photo"]'));
        self::assertStringContainsString('WJPC 2024', $crawler->filter('[data-testid="content-report-event-photo-state"]')->text());
        $browser->submit($crawler->filter('[data-testid="remove-event-photo"]')->form());
        self::assertResponseRedirects();

        self::assertSame(0, $this->uploadCount());
        self::assertSame(1, $connection->fetchOne("SELECT COUNT(*) FROM moderation_action WHERE action_type = 'event_photo_removed' AND reason LIKE :path", ['path' => '%' . $path . '%']));
        $crawler = $browser->request('GET', '/admin/moderation');
        self::assertStringContainsString('The photo is gone', $crawler->filter('[data-testid="content-reports"]')->text());
    }

    public function testTheOrganiserReadsOneNotificationNamingNoUploader(): void
    {
        $browser = $this->browser();
        $event = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        TestingLogin::asPlayer($browser, self::UPLOADER);
        $browser->request('GET', '/en/event-photos/' . $event . '/community/attach');
        self::assertResponseStatusCodeSame(405, 'POST only');

        foreach ([self::UPLOADER, PlayerFixture::PLAYER_WITH_FAVORITES] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $crawler = $browser->request('GET', '/en/events/results-cup/photos?view=community');
            $token = (string) $crawler->filter('[data-controller="event-photos-upload"]')->attr('data-event-photos-upload-token-value');
            $browser->request('POST', '/en/event-photos/' . $event . '/community/attach', [
                'photo_token' => EventPhotoSeeding::stashed(self::getContainer(), $player, ExifPhotos::jpeg(64, 48, null)),
                'rights' => '1',
            ], server: ['HTTP_X_CSRF_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']);
            self::assertResponseStatusCodeSame(201);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-testid="event-photos-notification"]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('New community photos at', $rows->text());
        self::assertStringNotContainsString('John Doe', $rows->text());
        self::assertStringContainsString('view=community', (string) $crawler->filter('[data-testid="event-photos-notification-open"]')->attr('href'));
    }

    /**
     * EVENT_COMMUNITY_UPLOADS off: no upload and no sign-in line, the attach refuses - the finishes and the uploads made
     * before stay as they were, with their menu
     */
    public function testWithCommunityUploadsOffNothingIsUploaded(): void
    {
        $this->overrideFeatureFlagEnv('EVENT_COMMUNITY_UPLOADS', false);
        $browser = $this->browser();
        EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);
        TestingLogin::asPlayer($browser, self::STRANGER);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-controller="event-photos-upload"], [data-testid="event-photos-upload-sign-in"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-item"]'));

        $token = EventPhotoSeeding::stashed(self::getContainer(), self::STRANGER, ExifPhotos::jpeg(64, 48, null));
        $this->attach($browser, 'whatever', $token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->uploadCount());
        self::assertNull(self::getContainer()->get(\SpeedPuzzling\Web\Services\PhotoStash\PhotoStash::class)->describe($token, self::STRANGER), 'The upload is let go');
    }

    /**
     * A guest's Community page lists exactly what the card shows (no blocks, no allow list, no uploads of their own): its
     * og:image is the current card - kept, cacheable - with an upload beside a shared finish
     */
    public function testTheGuestPagesCardIsTheCurrentCardWithUploads(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/p/community-finish.jpg' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_09]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => PuzzleSolvingTimeFixture::TIME_09]);
        $upload = EventPhotoSeeding::pathOf($connection, EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER));

        $crawler = $browser->request('GET', self::PAGE);
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('community-finish.jpg', $html, 'No canary: the finish is not on the page');
        self::assertStringContainsString($upload, $html, 'No canary: the upload is not on the page');
        $facts = self::getContainer()->get(GetEventPhotos::class)->cardFacts(self::EVENT);
        self::assertNotNull($facts);
        self::assertContains($upload, $facts->covers);
        self::assertSame(2, $facts->count);

        $card = (string) parse_url((string) $crawler->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
        self::assertStringStartsWith('/event-photos-card/', $card);
        $browser->request('GET', $card);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('max-age=', (string) $browser->getResponse()->headers->get('Cache-Control'), 'The guest page\'s version is the current card');
    }

    /**
     * The page's upload is offered while the event is public; once it is not (here: its approval taken back), the attach
     * with that page's valid token is not found and stores nothing
     */
    public function testAnEventThatIsNotPublicTakesNoUpload(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $event = CompetitionFixture::COMPETITION_UNAPPROVED;
        $connection->executeStatement('UPDATE competition SET approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $event]);
        TestingLogin::asPlayer($browser, self::STRANGER);
        $crawler = $browser->request('GET', '/en/events/unapproved-puzzle-event/photos?view=community');
        $token = (string) $crawler->filter('[data-controller="event-photos-upload"]')->attr('data-event-photos-upload-token-value');
        self::assertNotSame('', $token, 'Public: the upload is offered - or the test proves nothing');

        $connection->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => $event]);
        $browser->request('POST', '/en/event-photos/' . $event . '/community/attach', [
            'photo_token' => EventPhotoSeeding::stashed(self::getContainer(), self::STRANGER, ExifPhotos::jpeg(64, 48, null)),
            'rights' => '1',
        ], server: ['HTTP_X_CSRF_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM event_photo WHERE competition_id = :event', ['event' => $event]));
    }

    /**
     * An event back to draft after uploads: its team still sees them in manage mode (Hide), but no Report photo and no
     * Block this player - only the team sees the page, and neither would find the photo
     */
    public function testUploadsOfAnEventThatIsNotPublicOfferTheTeamNoReport(): void
    {
        $browser = $this->browser();
        EventPhotoSeeding::community($this->connection(), CompetitionFixture::COMPETITION_UNAPPROVED, self::UPLOADER);
        TestingLogin::asPlayer($browser, self::TEAM);

        $crawler = $browser->request('GET', '/en/events/unapproved-puzzle-event/photos?view=community');
        self::assertResponseIsSuccessful();
        $tile = $crawler->filter('[data-testid="event-photos-upload-item"]');
        self::assertCount(1, $tile->filter('[data-testid="event-photos-upload-hide"]'), 'No canary: the team sees no upload');
        self::assertCount(0, $tile->filter('[data-testid="event-photos-upload-report"], [data-testid="event-photos-upload-block"]'));
        self::assertSame('', $tile->filter('a[data-photo-viewer-target="item"]')->attr('data-report-url'));
    }

    /**
     * The open upload costs a signed-in player one statement (whether they confirmed the rights before -
     * EventPhotoRepository::hasCommunityFrom()); the uploads themselves ride on the summary and the tab's one statement
     */
    public function testTheOpenUploadCostsOneStatement(): void
    {
        $counts = [];

        foreach ([false, true] as $open) {
            self::ensureKernelShutdown();
            $this->overrideFeatureFlagEnv('EVENT_COMMUNITY_UPLOADS', $open);
            $browser = $this->browser();
            EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);
            TestingLogin::asPlayer($browser, self::STRANGER);
            $browser->request('GET', self::PAGE);

            $this->startCountingQueries($browser);
            $browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            $counts[] = $this->queryCount($browser);
        }

        self::assertSame($counts[0] + 1, $counts[1], 'Uploads open: one statement more');
    }

    private function attach(KernelBrowser $browser, string $pageToken, string $stashToken, bool $rights = true, null|string $photoId = null): void
    {
        $fields = ['photo_token' => $stashToken, 'rights' => $rights ? '1' : '0'];

        if ($photoId !== null) {
            $fields['photo_id'] = $photoId;
        }

        $browser->request('POST', self::ATTACH, $fields, server: ['HTTP_X_CSRF_TOKEN' => $pageToken, 'HTTP_ACCEPT' => 'application/json']);
    }

    private function uploadCount(): int
    {
        $count = $this->connection()->fetchOne("SELECT COUNT(*) FROM event_photo WHERE competition_id = :event AND kind = 'community'", ['event' => self::EVENT]);
        self::assertIsInt($count);

        return $count;
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
