<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The site search's filter chips (docs/features/site-search.md, Jan's F18): All · Puzzles 128 · Players 12 … above the
 * results (outside their listbox), each type's real total, `type` on the results endpoint and the search page; the
 * numbers keep the rows' guarantees - a blocked player or a private one found by name is in no number.
 */
final class SiteSearchFiltersTest extends WebTestCase
{
    public function testTheChipsShowEveryTypeWithResultsAndItsTotal(): void
    {
        $crawler = $this->get('/en/search/results?q=riverbend');

        $filters = $crawler->filter('[data-site-search-filters]');
        self::assertCount(1, $filters);
        self::assertSame('all', $filters->attr('data-type'));
        self::assertNull($filters->attr('hidden'));
        self::assertSame('Filter the results by type', $filters->filter('[role="group"]')->attr('aria-label'));
        // Outside the results: the listbox holds options only
        self::assertCount(0, $crawler->filter('[data-site-search-group] [data-site-search-filters]'));

        $chips = $filters->filter('button.ss-filter');
        self::assertSame('all', $chips->first()->attr('data-type'));
        self::assertSame('true', $chips->first()->attr('aria-pressed'));
        self::assertSame('All', trim($chips->first()->text()));

        $types = $chips->each(static fn (Crawler $chip): string => (string) $chip->attr('data-type'));
        self::assertContains('organizers', $types);
        self::assertContains('events', $types);
        $events = $filters->filter('[data-type="events"]');
        self::assertSame('false', $events->attr('aria-pressed'));
        self::assertSame('button', $events->attr('type'));
        self::assertStringStartsWith('Events', trim($events->text()));

        // The number is the whole list: the events chip says what the Events chip lists
        $eventsOnly = $this->get('/en/search/results?q=riverbend&type=events');
        self::assertCount((int) $events->filter('.ss-filter-count')->text(), $eventsOnly->filter('[data-site-search-group="events"] [data-site-search-option]'));
    }

    public function testAChosenTypeShowsOnlyItsGroup(): void
    {
        $crawler = $this->get('/en/search/results?q=riverbend&type=events');

        self::assertSame('events', $crawler->filter('[data-site-search-filters]')->attr('data-type'));
        self::assertSame('true', $crawler->filter('[data-site-search-filters] [data-type="events"]')->attr('aria-pressed'));
        self::assertSame('false', $crawler->filter('[data-site-search-filters] [data-type="all"]')->attr('aria-pressed'));
        self::assertSame(['events'], $crawler->filter('[data-site-search-group]')->each(static fn (Crawler $group): string => (string) $group->attr('data-site-search-group')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTypesAnsweringAll(): iterable
    {
        yield 'nothing of that type for this text' => ['artists'];
        yield 'not a type' => ['../../etc'];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideTypesAnsweringAll')]
    public function testAnythingElseAnswersAll(string $type): void
    {
        $crawler = $this->get('/en/search/results?q=riverbend&type=' . rawurlencode($type));

        self::assertSame('all', $crawler->filter('[data-site-search-filters]')->attr('data-type'));
        self::assertGreaterThan(1, $crawler->filter('[data-site-search-group]')->count());
    }

    public function testASingleTypeOfResultsHasNoChips(): void
    {
        // Only the organizer is named like this
        $crawler = $this->get('/en/search/results?q=' . rawurlencode(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . ' zzz'));

        self::assertCount(0, $crawler->filter('button.ss-filter'));
    }

    public function testTheSearchPageTakesTheTypeAndWorksWithoutJavaScript(): void
    {
        $crawler = $this->get('/en/search?q=riverbend&type=events');

        self::assertSame(['events'], $crawler->filter('.ss-page [data-site-search-group]')->each(static fn (Crawler $group): string => (string) $group->attr('data-site-search-group')));
        $chip = $crawler->filter('.ss-page [data-site-search-filters] [data-type="organizers"]');
        // Its own form's submit button: ?q=riverbend&type=organizers without JavaScript
        self::assertSame('submit', $chip->attr('type'));
        self::assertSame('ss-form-page', $chip->attr('form'));
        self::assertSame('type', $chip->attr('name'));
        self::assertCount(1, $crawler->filter('form#ss-form-page input[name="q"]'));
    }

    /**
     * The players' number comes from the very statement that lists them: what the blocker does not see is not counted
     */
    public function testABlockedPlayerIsInNoNumber(): void
    {
        $browser = $this->client();
        $this->addPuzzleNamed('Player of the Year');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // "player" finds the fixture players by code (the private one only by her exact code - not here) and the puzzle
        $before = $this->playersShown($browser, 'player');
        self::assertContains(PlayerFixture::PLAYER_WITH_STRIPE, $before['ids'], 'No canary: she is not found before the block.');
        self::assertTrue($before['chip'], 'No canary: "player" finds one type only - the number is not shown.');

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $after = $this->playersShown($browser, 'player');
        self::assertTrue($after['chip']);

        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $after['ids']);
        self::assertSame($before['count'] - 1, $after['count']);
        self::assertSame(count($before['ids']), $before['count']);
        self::assertSame(count($after['ids']), $after['count']);
    }

    /**
     * A private player is found by her exact code only - a search for anything else does not count her
     */
    public function testAPrivatePlayerIsCountedOnlyWhereSheIsShown(): void
    {
        $browser = $this->client();
        $this->addPuzzleNamed('Player of the Year');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $byWord = $this->playersShown($browser, 'player');
        self::assertTrue($byWord['chip']);
        self::assertNotContains(PlayerFixture::PLAYER_PRIVATE, $byWord['ids']);
        self::assertSame(count($byWord['ids']), $byWord['count']);

        $byCode = $this->playersShown($browser, '#player2');
        self::assertSame([PlayerFixture::PLAYER_PRIVATE], $byCode['ids']);
        self::assertSame(1, $byCode['count']);
    }

    /**
     * A chosen type with more than the 30 rows shown ends with "Show all N …" - an option like the puzzles' one -
     * opening the group's own list with the text: the Players page's instant search
     */
    public function testAChosenTypeWithMoreThanThirtyEndsWithShowAll(): void
    {
        $this->client();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        for ($i = 1; $i <= 31; $i++) {
            $entityManager->persist(new Player(id: Uuid::uuid7(), code: 'zyx' . $i, userId: null, name: 'Zyxwal ' . $i, registeredAt: TestClock::now()));
        }
        $this->addPuzzleNamed('Zyxwal sunrise');
        $entityManager->flush();

        $players = $this->get('/en/search/results?q=zyxwal&type=players');
        self::assertCount(30, $players->filter('[data-site-search-group="players"] a[href*="/player-profile/"]'));
        $more = $players->filter('[data-site-search-group="players"] [data-site-search-show-all="players"]');
        self::assertCount(1, $more);
        self::assertSame('option', $more->attr('role'));
        self::assertNotNull($more->attr('data-site-search-option'));
        self::assertSame('/en/puzzlers?search=zyxwal', $more->attr('href'));
        self::assertSame('Show all 31 players', trim($more->text()));

        // The mixed view keeps its few rows - the chip is the way to more
        self::assertCount(0, $this->get('/en/search/results?q=zyxwal')->filter('[data-site-search-show-all]'));
    }

    /**
     * Brands: the A–Z directory has no text filter - it opens at the typed text's first letter, without a number
     */
    public function testBrandsShowAllOpensTheDirectoryAtTheLetter(): void
    {
        $this->client();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $admin = $entityManager->find(Player::class, Uuid::fromString(PlayerFixture::PLAYER_ADMIN));
        for ($i = 1; $i <= 31; $i++) {
            $brand = new Manufacturer(Uuid::uuid7(), 'Quokkabox ' . $i, approved: true, addedByUser: $admin, addedAt: TestClock::now(), slug: 'quokkabox-' . $i);
            $entityManager->persist($brand);
            $entityManager->persist(new Puzzle(Uuid::uuid7(), 500, 'Quokkabox puzzle ' . $i, approved: true, manufacturer: $brand));
        }
        $entityManager->flush();

        $more = $this->get('/en/search/results?q=quokkabox&type=brands')->filter('[data-site-search-show-all="brands"]');
        self::assertSame('/en/puzzle/brands#brands-q', $more->attr('href'));
        self::assertSame('Brands A–Z', trim($more->text()));
    }

    public function testAChosenTypeWithEverythingShownHasNoShowAll(): void
    {
        self::assertCount(0, $this->get('/en/search/results?q=riverbend&type=events')->filter('[data-site-search-show-all]'));
    }

    /**
     * The organizations directory starts its filter box with ?q= (the site search's "Show all N organizers")
     */
    public function testTheOrganizationsDirectoryTakesTheText(): void
    {
        $crawler = $this->get('/en/organizations?q=' . rawurlencode('riverbend <b>'));

        self::assertSame('riverbend <b>', $crawler->filter('#ev-org-dir-filter-input')->attr('value'));
        self::assertSame('', (string) $this->get('/en/organizations')->filter('#ev-org-dir-filter-input')->attr('value'));
    }

    /**
     * The empty state's favourites (GetCoPuzzlers::favoritesInPickerOrder(), the viewer's own rules): a favourite the
     * viewer blocked is gone, a private one is shown by code only with "See all" leading to the favourites page
     */
    public function testTheFavouritesRowHidesABlockedFavouriteAndMasksAPrivateOne(): void
    {
        $browser = $this->client();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :id',
            ['favorites' => json_encode([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_REGULAR]), 'id' => PlayerFixture::PLAYER_ADMIN],
        );
        // The admin is a stranger to the private player (not on her allow list)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $before = $browser->request('GET', '/en/search/results');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE, (string) $browser->getResponse()->getContent(), 'No canary: Sarah is not in the row.');
        self::assertSame('/en/player-favorites/' . PlayerFixture::PLAYER_ADMIN, $before->filter('.ss-see-all')->attr('href'));
        $private = $before->filter('.ss-person[href$="' . PlayerFixture::PLAYER_PRIVATE . '"]');
        self::assertCount(1, $private);
        self::assertSame('#PLAYER2', $private->attr('aria-label'), 'Private: by code only');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $after = $browser->request('GET', '/en/search/results');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, (string) $browser->getResponse()->getContent());
        self::assertCount(2, $after->filter('.ss-person'));
    }

    /**
     * The players listed with `type=players` and their chip's number (the chip row shows only with a second type: the
     * number is then read from the mixed view of the same text)
     *
     * @return array{ids: list<string>, count: int, chip: bool}
     */
    private function playersShown(KernelBrowser $browser, string $query): array
    {
        $crawler = $browser->request('GET', '/en/search/results?q=' . rawurlencode($query) . '&type=players');
        self::assertResponseIsSuccessful();

        $ids = $crawler->filter('[data-site-search-group="players"] a[href*="/player-profile/"]')->each(
            static fn (Crawler $link): string => (string) preg_replace('~^.*/player-profile/([0-9a-f-]+).*$~', '$1', (string) $link->attr('href')),
        );
        $chip = $crawler->filter('[data-site-search-filters] [data-type="players"] .ss-filter-count');

        return ['ids' => $ids, 'count' => $chip->count() > 0 ? (int) $chip->text() : count($ids), 'chip' => $chip->count() > 0];
    }

    /**
     * A puzzle named so that "player" finds a second type - the chip row and its numbers show
     */
    private function addPuzzleNamed(string $name): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Puzzle(
            Uuid::uuid7(),
            500,
            $name,
            approved: true,
            manufacturer: $entityManager->find(Manufacturer::class, Uuid::fromString(ManufacturerFixture::MANUFACTURER_RAVENSBURGER)),
        ));
        $entityManager->flush();
    }

    private function client(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    private function get(string $url): Crawler
    {
        $crawler = $this->client()->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
