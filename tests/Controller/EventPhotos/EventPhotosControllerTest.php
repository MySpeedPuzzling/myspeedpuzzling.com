<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventPhotos;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Value\CardKind;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An event's Photos page (docs/features/galleries.md §3.3, §6.2; E1).
 *
 * WJPC 2024 (one-time, public, no maintainers): TIME_09 (John), TIME_10 (Jane - private), TIME_11 (the admin - two
 * photos). The admin is its team (CompetitionEditVoter); Michael (PLAYER_WITH_FAVORITES) is not.
 */
final class EventPhotosControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string PAGE = '/en/events/wjpc-2024/photos';
    private const string TEAM = PlayerFixture::PLAYER_ADMIN;
    private const string NOT_TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAGuestSeesTheCommunityFinishesOfAPublicEvent(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, follow"]'));
        // Official has no photo and the guest is not the team: no tabs, Community it is
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-tab-official"]'));
        // A square per photo: John's and the admin's two - private Jane's never
        self::assertCount(3, $crawler->filter('[data-testid="event-photos-grid"] figure'));
        self::assertStringContainsString('wjpc-admin-second', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('wjpc-jane', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-hide"]'));
        self::assertCount(1, $crawler->filter('[data-share-link], .ep-share'), 'The Share button');
        self::assertStringContainsString('/event-photos-card/' . self::EVENT . '-en-', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame('summary_large_image', $crawler->filter('meta[name="twitter:card"]')->attr('content'));

        // A tab that is not shown falls back to Community
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-testid="event-photos-grid"] figure'));
    }

    /**
     * docs/features/galleries.md §5.2: a guest pays the event, the summary and the tab's page - the og:image card's version
     * comes from the page's own rows
     */
    public function testAGuestPaysTheEventAndTwoStatements(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        $browser->request('GET', self::PAGE);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->queryCount($browser), implode("\n\n", $this->executedSql($browser)));
    }

    public function testAnEventWithoutSharedFinishesSaysSo(): void
    {
        $crawler = $this->browser()->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-community-empty"]'));
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-grid"]'));
    }

    public function testTheTeamSeesTheTabsAndHidesAndShowsAFinishAgain(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        TestingLogin::asPlayer($browser, self::TEAM);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-tab-official"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-tab-community"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-team-note"]'));
        self::assertCount(2, $crawler->filter('[data-testid="event-photos-team-item"]'));

        $official = $browser->request('GET', self::PAGE . '?view=official');
        self::assertCount(1, $official->filter('[data-testid="event-photos-official-empty"]'));

        // Hide the admin's own finish. Opened at the bare address (the event page's card links it), the form comes back to
        // that very address and replaces the page - never a second copy of it (a new screen in the apps)
        $form = $this->formOf($crawler, PuzzleSolvingTimeFixture::TIME_11, 'hide');
        self::assertSame(self::PAGE, $form->filter('input[name="return"]')->attr('value'));
        self::assertSame('replace', $form->attr('data-turbo-action'));
        self::assertSame(self::PAGE . '?view=community', $this->formOf($browser->request('GET', self::PAGE . '?view=community'), PuzzleSolvingTimeFixture::TIME_11, 'hide')->filter('input[name="return"]')->attr('value'));
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $this->tokenOf($form), 'return' => self::PAGE . '?view=community']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::PAGE . '?view=community', $browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->hiddenCount());

        // A double tap changes nothing
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $this->tokenOf($form)]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->hiddenCount());

        // The team still sees it, marked - with Show again
        $crawler = $browser->request('GET', self::PAGE . '?view=community');
        self::assertCount(2, $crawler->filter('[data-testid="event-photos-team-item"]'));
        self::assertCount(1, $crawler->filter('[data-hidden-from-event]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-show"]'));
        // Its counts say what others see, and how many it hid (the admin's two photos)
        self::assertStringContainsString('1 photo players shared', $crawler->filter('[data-testid="event-photos-count"]')->text());
        self::assertSame('2 photos hidden', $crawler->filter('[data-testid="event-photos-hidden-count"]')->text());
        self::assertSame('Community 1', trim($crawler->filter('[data-testid="event-photos-tab-community"]')->text()));

        // Everybody else does not
        $browser->getCookieJar()->clear();
        $guest = $browser->request('GET', self::PAGE);
        self::assertCount(1, $guest->filter('[data-testid="event-photos-grid"] figure'), 'John\'s only');
        self::assertStringNotContainsString('wjpc-admin', (string) $browser->getResponse()->getContent());

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=community');
        $form = $this->formOf($crawler, PuzzleSolvingTimeFixture::TIME_11, 'unhide');
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $this->tokenOf($form)]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/event-photos/' . self::EVENT . '?view=community', $browser->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->hiddenCount());
    }

    public function testNobodyButTheTeamHidesAFinishAndAForeignFormIsRefused(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        $hide = '/en/event-photos/' . self::EVENT . '/result/' . PuzzleSolvingTimeFixture::TIME_09 . '/hide';

        $browser->request('POST', $hide, ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::NOT_TEAM);
        $browser->request('POST', $hide, ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::TEAM);
        $browser->request('POST', $hide, ['_token' => 'not-the-token']);
        self::assertResponseStatusCodeSame(403);

        // A result of another event: the handler refuses it
        $crawler = $browser->request('GET', self::PAGE);
        $token = $this->tokenOf($this->formOf($crawler, PuzzleSolvingTimeFixture::TIME_09, 'hide'));
        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/result/' . PuzzleSolvingTimeFixture::TIME_37 . '/hide', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->hiddenCount());
    }

    public function testADraftOrAnUnapprovedEventIsTheTeamsPreviewOnly(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        $this->connection()->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => self::EVENT]);

        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::NOT_TEAM);
        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-event-photos-not-public]'));
        // Nothing is published before the event is: no finishes, no Share, no card
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-community-empty"]'));
        self::assertCount(0, $crawler->filter('.ep-share'));
        self::assertStringNotContainsString('/event-photos-card/', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));

        // Waiting for approval: PLAYER_REGULAR maintains it
        $unapproved = '/en/events/unapproved-puzzle-event/photos';
        $browser->getCookieJar()->clear();
        $browser->request('GET', $unapproved);
        self::assertResponseStatusCodeSame(404);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $unapproved);
        self::assertResponseIsSuccessful();
    }

    public function testAnEditionLivesUnderItsSeriesAndTheIdRouteFindsTheRightPage(): void
    {
        $browser = $this->browser();
        $edition = '/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/lantern-night-one/photos';

        $browser->request('GET', '/en/events/lantern-night-one/photos?view=community');
        self::assertResponseStatusCodeSame(301);
        self::assertSame($edition . '?view=community', $browser->getResponse()->headers->get('Location'));

        // Only the page's own parameters go along - a crafted one never moves the redirect nor answers 500
        foreach (['?seriesSlug=evil&editionSlug=other&page=2', '?_locale=xx&page=2', '?seriesSlug=a/b&page=2', '?view=elsewhere&page=x&page=2'] as $query) {
            $browser->request('GET', '/en/events/lantern-night-one/photos' . $query);
            self::assertResponseStatusCodeSame(301, $query);
            self::assertSame($edition . '?page=2', $browser->getResponse()->headers->get('Location'), $query);
        }

        $crawler = $browser->request('GET', $edition);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(OrganizationFixture::SERIES_LANTERN_NIGHTS_NAME, $crawler->filter('.ev-crumbs')->text());

        $browser->request('GET', '/en/event-photos/' . OrganizationFixture::EDITION_LANTERN_1 . '?view=community');
        self::assertResponseStatusCodeSame(302);
        self::assertSame($edition . '?view=community', $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', '/en/event-photos/' . self::EVENT);
        self::assertResponseStatusCodeSame(302);
        self::assertSame(self::PAGE, $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', '/en/events/no-such-event/photos');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWithTheFlagOffEveryRouteIsNotFoundAndNothingIsRead(): void
    {
        $this->overrideFeatureFlagEnv('EVENT_PHOTOS', false);
        $browser = $this->browser();
        $this->seedPhotos();
        TestingLogin::asPlayer($browser, self::TEAM);

        foreach ([self::PAGE, '/en/event-photos/' . self::EVENT, '/event-photos-card/' . self::EVENT . '-en-0123456789abcdef.jpg'] as $url) {
            $this->startCountingQueries($browser);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);

            foreach ($this->executedSql($browser) as $sql) {
                self::assertStringNotContainsString('result_media', $sql, $url);
                self::assertStringNotContainsString('event_hidden_result', $sql, $url);
            }
        }

        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/result/' . PuzzleSolvingTimeFixture::TIME_09 . '/hide', ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);

        // The event page has no Photos card
        $crawler = $browser->request('GET', '/en/events/wjpc-2024');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-event-photos-card]'));
        self::assertStringNotContainsString('/en/event-photos/', (string) $browser->getResponse()->getContent());

        // ... nor its ⋯ menu (a frame of its own) an item
        $crawler = $browser->request('GET', '/en/event-actions/competition/' . self::EVENT, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('turbo-frame#event-manage-menu .ev-action')->count(), 'The team sees the menu - or the test proves nothing');
        self::assertStringNotContainsString('/en/event-photos/', (string) $browser->getResponse()->getContent());
    }

    public function testTheEventPageLinksItsPhotosFromItsFirstDayForAMonthAndAfterThatWhileItHasSome(): void
    {
        $browser = $this->browser();
        $event = '/en/events/wjpc-2024';
        $dated = static fn (int $daysAgo): string => 'UPDATE competition SET date_from = ' . TestClock::SQL_TODAY . ' - ' . $daysAgo . ', date_to = ' . TestClock::SQL_TODAY . ' - ' . $daysAgo . " WHERE id = '" . self::EVENT . "'";

        // WJPC 2024 is a month away and has no photo: no card yet
        $crawler = $browser->request('GET', $event);
        self::assertCount(0, $crawler->filter('[data-event-photos-card]'));

        $this->connection()->executeStatement($dated(3));
        $crawler = $browser->request('GET', $event);
        self::assertCount(1, $crawler->filter('[data-event-photos-card]'), 'Its days and the month after: an invitation');
        self::assertSame(self::PAGE, $crawler->filter('[data-event-photos-card]')->attr('href'));
        self::assertStringContainsString('Add your photos from this event', $crawler->filter('[data-event-photos-card]')->text(), 'Community uploads on: it asks for the visitor\'s photos');

        $this->connection()->executeStatement($dated(40));
        $crawler = $browser->request('GET', $event);
        self::assertCount(0, $crawler->filter('[data-event-photos-card]'), 'An old event without photos');

        $this->seedPhotos();
        $crawler = $browser->request('GET', $event);
        self::assertCount(1, $crawler->filter('[data-event-photos-card]'), 'An old event with shared finishes');
    }

    public function testTheCardOfTheSharedPageIsKeptAndAnyOtherVersionReadsItUncached(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();

        $crawler = $browser->request('GET', self::PAGE);
        $card = (string) parse_url((string) $crawler->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);

        $browser->request('GET', $card);
        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertSame('strict-origin', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('max-age=', (string) $response->headers->get('Cache-Control'), 'The guest page\'s version is the current card');
        self::assertNotNull($response->headers->get('ETag'));

        // A made-up version gets the kept card of the current facts - read, never drawn again - and is not to be kept.
        // The kept file is swapped for a marker: whatever answers it was read from the cache
        $version = (string) preg_replace('~^.*-([0-9a-f]{16})\.jpg$~', '$1', $card);
        self::getContainer()->get(CardCache::class)->write(CardCache::pathOf(CardKind::EventPhotos, strtolower(self::EVENT), $version), 'kept card');
        $browser->request('GET', '/event-photos-card/' . self::EVENT . '-en-0123456789abcdef.jpg');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-cache', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertNull($browser->getResponse()->headers->get('ETag'));
        self::assertSame('kept card', (string) $browser->getResponse()->getContent());

        // A draft has no card
        $this->connection()->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => self::EVENT]);
        $browser->request('GET', $card);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The card draws the covers it can decode and leaves out one it cannot (a HEIC, a broken file) - never a 500
     */
    public function testTheCardDrawsARealPhotoAndSkipsOneItCannotDecode(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        $filesystem = self::getContainer()->get(Filesystem::class);
        $filesystem->write('players/p/wjpc-john-cover.jpg', (string) file_get_contents(__DIR__ . '/../../fixtures/result-image/photo.jpg'));
        $filesystem->write('players/p/wjpc-admin-cover.jpg', 'not an image');

        $crawler = $browser->request('GET', self::PAGE);
        $card = (string) parse_url((string) $crawler->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
        $browser->request('GET', $card);

        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $browser->getResponse()->headers->get('Content-Type'));
        $size = getimagesizefromstring((string) $browser->getResponse()->getContent());
        self::assertNotFalse($size);
        self::assertSame([1200, 630], [$size[0], $size[1]]);
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function seedPhotos(): void
    {
        $this->photos(PuzzleSolvingTimeFixture::TIME_09, 'wjpc-john', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_10, 'wjpc-jane', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_11, 'wjpc-admin', 2);
    }

    private function photos(string $timeId, string $prefix, int $count): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (:photo, :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['photo' => Uuid::uuid7()->toString(), 'id' => $timeId, 'path' => 'players/p/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
        );
    }

    private function formOf(Crawler $crawler, string $timeId, string $action): Crawler
    {
        $form = $crawler->filter('form[action$="/result/' . $timeId . '/' . ($action === 'hide' ? 'hide' : 'show') . '"]');
        self::assertCount(1, $form, "The {$action} form of {$timeId}");

        return $form;
    }

    private function tokenOf(Crawler $form): string
    {
        return (string) $form->filter('input[name="_token"]')->attr('value');
    }

    private function hiddenCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM event_hidden_result WHERE competition_id = :id', ['id' => self::EVENT]);
        self::assertIsInt($count);

        return $count;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
