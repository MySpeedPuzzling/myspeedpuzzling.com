<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Twig\NewPageBadgeTwigExtension;
use SpeedPuzzling\Web\Value\PlayerResultsAddress;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * The page with every result of a player and what the profile keeps of them (docs/features/player-results-page.md)
 */
final class PlayerResultsControllerTest extends WebTestCase
{
    private const string PROFILE = '/en/player-profile/';
    private const string RESULTS = '/en/player-results/';

    public function testTheListHasAPageOfItsOwnInEveryLanguage(): void
    {
        $browser = self::createClient();

        foreach (['/en/player-results/', '/vysledky-hrace/', '/de/spieler-ergebnisse/', '/es/resultados-jugador/', '/fr/resultats-joueur/', '/ja/プレイヤー記録/'] as $address) {
            $page = $browser->request('GET', $address . PlayerFixture::PLAYER_REGULAR);
            self::assertResponseIsSuccessful($address);
            self::assertGreaterThan(1, $page->filter('tr[id^="solved-"]')->count(), $address);
        }

        $page = $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['Profile', 'Results', 'Statistics', 'Library'], $this->tabs($page));
        self::assertSame('page', $page->filter('.player-head-tabs .page-tab.active')->attr('aria-current'));
        self::assertSame('Results', trim($page->filter('.player-head-tabs .page-tab.active')->text()));
        self::assertCount(1, $page->filter('h1'));

        $browser->request('GET', self::RESULTS . 'not-a-player');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Free for everybody, on the own page and on somebody else's, alone and together
     */
    public function testTheBestTimesAreFirstAndAnOrderInTheAddressIsKept(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->solveAgain(5000);
        $this->solveAgain(null, PuzzleFixture::PUZZLE_9000);
        $results = self::RESULTS . PlayerFixture::PLAYER_REGULAR;

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $viewer === null ?: TestingLogin::asPlayer($browser, $viewer);

            foreach (['solo', 'duo'] as $category) {
                $times = $this->times($browser->request('GET', $results . '?category=' . $category));
                $inOrder = $times;
                sort($inOrder);
                self::assertGreaterThan(1, count($times), $category);
                self::assertSame($inOrder, $times, $category);
            }

            $page = $browser->request('GET', $results);
            self::assertCount(1, $page->filter('.filter-sort [data-live-sort-param="newest"]'), 'One tap away');
            self::assertSame('solved-solo-' . PuzzleFixture::PUZZLE_9000, $page->filter('tr[id^="solved-"]')->last()->attr('id'), 'Without a time: at the end');
            self::assertStringContainsString('01:23:20', $browser->request('GET', $results . '?sort=newest')->filter('#solved-solo-' . PuzzleFixture::PUZZLE_500_01)->text());
        }
    }

    /**
     * "Newest" shows the last attempt, the place belongs to the fastest one
     */
    public function testAPlaceStandsOnlyBesideTheTimeThatEarnedIt(): void
    {
        $browser = self::createClient();
        $row = '#solved-solo-' . PuzzleFixture::PUZZLE_500_01;
        $place = $row . ' .result-row-rank, ' . $row . ' .result-row-place b';
        self::assertGreaterThan(0, $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR)->filter($place)->count());

        $this->solveAgain(5000);

        $newest = $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR . '?sort=newest');
        self::assertStringContainsString('01:23:20', $newest->filter($row)->text());
        self::assertCount(0, $newest->filter($place));
        self::assertGreaterThan(0, $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR)->filter($place)->count());
    }

    /**
     * The gate stands in the page, the list does not know who asks
     */
    public function testAHiddenPrivateProfileSaysOnlyThatItIsOne(): void
    {
        $browser = self::createClient();

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $viewer === null ?: TestingLogin::asPlayer($browser, $viewer);

            foreach (['', '?sort=fastest&category=duo'] as $query) {
                $page = $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_PRIVATE . $query);
                self::assertResponseIsSuccessful();
                self::assertCount(1, $page->filter('[data-testid="private-profile"]'));
                self::assertCount(0, $page->filter('tr[id^="solved-"], .page-tabs, .part-count, [data-kept-rows]'));
                self::assertSame('noindex, nofollow', $page->filter('meta[name="robots"]')->attr('content'));
            }
        }

        // …while a player on the allow list and the owner see the list; a search engine is still kept out
        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $page = $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_PRIVATE);
            self::assertCount(0, $page->filter('[data-testid="private-profile"]'));
            self::assertGreaterThan(0, $page->filter('tr[id^="solved-"]')->count());
            self::assertStringStartsWith('noindex', (string) $page->filter('meta[name="robots"]')->attr('content'));
        }
    }

    public function testOnlyThePlainAddressOfAListWithResultsIsForSearchEngines(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        // The numbers of a finished run of the statistics (the preview's): somebody without any is asked again soon
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO community_player_stats (player_id, solved_total, pieces_total, solves7d, pieces7d, solves30d, solves_prev30d,
                solves_this_month, pieces_this_month, solves_last_month, pieces_last_month, monthly_solves, favorites_count, computed_at)
             VALUES (:id, 20, 9000, 0, 0, 0, 0, 0, 0, 0, 0, '[]', 0, :now)",
            ['id' => PlayerFixture::PLAYER_REGULAR, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
        );
        self::getContainer()->get('profile_card_numbers_cache')->clear();
        $robots = fn (string $address): null|string => ($meta = $browser->request('GET', self::RESULTS . $address)->filter('meta[name="robots"]'))->count() > 0 ? $meta->attr('content') : null;

        self::assertSame('index, follow', $robots(PlayerFixture::PLAYER_REGULAR));
        self::assertSame('index, follow', $robots(PlayerFixture::PLAYER_REGULAR . '?return=/en/players'));
        self::assertSame('noindex, follow', $robots(PlayerFixture::PLAYER_REGULAR . '?sort=fastest'));
        self::assertSame('noindex, follow', $robots(PlayerFixture::PLAYER_REGULAR . '?search=lake'));
        self::assertSame('noindex, follow', $robots($this->newPlayer()));

        $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString('public', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringEndsWith(self::RESULTS . PlayerFixture::PLAYER_REGULAR, (string) $browser->request('GET', self::RESULTS . PlayerFixture::PLAYER_REGULAR . '?sort=fastest')->filter('link[rel="canonical"]')->attr('href'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideOldAddresses(): iterable
    {
        $profile = self::PROFILE . PlayerFixture::PLAYER_REGULAR;
        $results = self::RESULTS . PlayerFixture::PLAYER_REGULAR;

        yield 'a saved filter' => [$profile . '?category=solo&search=lake&sort=fastest&brand=&from=2026-01-01', $results . '?category=solo&search=lake&sort=fastest&brand=&from=2026-01-01'];
        yield 'a pair' => [$profile . '?team=018d0000-0000-0000-0000-0000000000aa&category=duo', $results . '?team=018d0000-0000-0000-0000-0000000000aa&category=duo'];
        yield 'with a way back' => [$profile . '?sort=newest&return=%2Fen%2Fplayers', $results . '?sort=newest&return=%2Fen%2Fplayers'];
        yield 'levels' => [$profile . '?difficulty%5B0%5D=2&difficulty%5B1%5D=3', $results . '?difficulty%5B0%5D=2&difficulty%5B1%5D=3'];
        yield 'Czech' => ['/profil-hrace/' . PlayerFixture::PLAYER_REGULAR . '?pieces=500', '/vysledky-hrace/' . PlayerFixture::PLAYER_REGULAR . '?pieces=500'];
        yield 'words of the router itself' => [$profile . '?sort=newest&_locale=de&playerId=y', $results . '?sort=newest&_locale=de&playerId=y'];
    }

    #[DataProvider('provideOldAddresses')]
    public function testAFilterInAnOldProfileAddressLeadsToTheResults(string $old, string $new): void
    {
        $browser = self::createClient();
        $browser->request('GET', $old);

        self::assertResponseRedirects($new, 302);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testAnyOtherProfileAddressIsStillTheProfile(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::PROFILE . PlayerFixture::PLAYER_REGULAR . '?return=/en/players&utm_source=x');

        self::assertResponseIsSuccessful();
    }

    public function testEveryFilterTheListKeepsInTheAddressIsKnown(): void
    {
        $inTheAddress = [];

        foreach (new ReflectionClass(PlayerSolvedPuzzles::class)->getProperties() as $property) {
            $url = ($property->getAttributes(LiveProp::class)[0] ?? null)?->newInstance()->url();

            if ($url instanceof UrlMapping) {
                $inTheAddress[] = $url->as ?? $property->getName();
            }
        }

        self::assertNotSame([], $inTheAddress);
        self::assertEqualsCanonicalizing($inTheAddress, PlayerResultsAddress::PARAMETERS);
    }

    public function testTheProfileKeepsTheLatestAndTheWayToAll(): void
    {
        $browser = self::createClient();
        $page = $browser->request('GET', self::PROFILE . PlayerFixture::PLAYER_WITH_STRIPE);

        $latest = $page->filter('[data-testid="latest-results"]');
        self::assertSame('Latest results', trim($latest->filter('.part-title')->text()));
        self::assertCount(5, $latest->filter('tr[id^="activity-"]'));
        self::assertSame(self::RESULTS . PlayerFixture::PLAYER_WITH_STRIPE, $latest->filter('a[data-testid="all-results"]')->attr('href'));
        self::assertCount(0, $page->filter('tr[id^="solved-"], .show-rest'));
        // The same page for every guest: nothing for people who knew it before
        self::assertCount(0, $page->filter('[data-testid="results-moved"]'));
        self::assertSame(['way-to-calendar'], $this->waysIn($page), 'No row for what there is none of');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::PROFILE . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame('Your latest results', trim($page->filter('[data-testid="latest-results"] .part-title')->text()));
        self::assertSame('Search and filters are on Results, the average time is on Statistics', trim($page->filter('[data-testid="results-moved"]')->text()));
        self::assertSame(['way-to-achievements'], $this->waysIn($page), 'No row for nobody: no pair, no team, nobody followed; the months lead to the Calendar');
    }

    public function testAPlayerWithoutAResultSaysItInOneSentence(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $player = $this->newPlayer();

        $page = $browser->request('GET', self::PROFILE . $player);
        self::assertSame('No puzzles here yet.', trim($page->filter('[data-testid="latest-results"]')->text()));
        self::assertCount(0, $page->filter('[data-testid="all-results"], [data-testid="profile-ways-in"]'));

        TestingLogin::asPlayer($browser, $player);
        $page = $browser->request('GET', self::PROFILE . $player);
        self::assertCount(1, $page->filter('[data-testid="latest-results"] a[href="/en/puzzle-add"]'));
        self::assertSame([], $this->waysIn($page), 'OwnProfileTest has the states of one\'s own');
    }

    /**
     * The achievements lost their tab: they are a row, on somebody else's profile once there is one
     */
    public function testTheAchievementsHaveAWayInWhereverTheyHadATab(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $rows = function (null|string $viewer, string $player) use ($browser): int {
            $viewer === null ?: TestingLogin::asPlayer($browser, $viewer);

            return $browser->request('GET', self::PROFILE . $player)->filter('[data-testid="way-to-achievements"]')->count();
        };
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM badge WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        // Nobody else sees the achievements of a player without a membership
        self::assertSame(0, $rows(null, PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $rows(null, PlayerFixture::PLAYER_WITH_STRIPE));
        // Not revealed yet is the owner's matter: everybody else sees the medal
        $database->executeStatement("INSERT INTO badge (id, player_id, type, earned_at, tier) VALUES (:id, :player, 'streak', :day, 1)", ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'day' => '2026-10-01 10:00:00']);
        self::assertSame(1, $rows(null, PlayerFixture::PLAYER_WITH_STRIPE));
        // On one's own the row is always there
        self::assertSame(1, $rows(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(1, $rows(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR));
    }

    public function testPagesWithoutATabStandUnderTheProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['activity-calendar', 'player-achievements', 'player-favorites'] as $page) {
            $crawler = $browser->request('GET', '/en/' . $page . '/' . PlayerFixture::PLAYER_WITH_STRIPE);
            self::assertResponseIsSuccessful($page);
            self::assertSame(['Profile', 'Results', 'Statistics', 'Insights', 'Library'], $this->tabs($crawler), $page);
            $current = $crawler->filter('.player-head-tabs .page-tab.active');
            self::assertSame(['Profile', 'true'], [trim($current->text()), $current->attr('aria-current')], $page);
            self::assertGreaterThan(0, $crawler->filter('.page-title, .part-title, h1.player-head-name')->count(), $page . ' says its name');
        }
    }

    public function testTheLineAboutTheMoveGoesByItself(): void
    {
        $new = static fn (string $now): bool => new NewPageBadgeTwigExtension(new MockClock($now))->haveResultsJustMoved();

        self::assertTrue($new('2027-01-10 23:59:59 UTC'));
        self::assertFalse($new('2027-01-11 00:00:00 UTC'));

        $averageTime = static fn (string $now): bool => new NewPageBadgeTwigExtension(new MockClock($now))->hasAverageTimeJustMoved();
        self::assertTrue($averageTime('2027-01-15 23:59:59 UTC'));
        self::assertFalse($averageTime('2027-01-16 00:00:00 UTC'));
    }

    /**
     * The regular player's latest solo result, without a time a relaxed one
     */
    private function solveAgain(null|int $seconds, string $puzzle = PuzzleFixture::PUZZLE_500_01): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_solving_time (id, seconds_to_solve, player_id, puzzle_id, tracked_at, finished_at, verified, first_attempt, unboxed, puzzling_type, puzzlers_count, suspicious)
             VALUES (:id, :seconds, :player, :puzzle, :now, :now, false, false, false, 'solo', 1, false)",
            ['id' => Uuid::uuid7()->toString(), 'seconds' => $seconds, 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $puzzle, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
        );
    }

    private function newPlayer(): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO player (id, code, user_id, registered_at, name) VALUES (:id, 'newhere1', 'auth0|newhere1', :now, 'New Here')",
            ['id' => $id, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
        );

        return $id;
    }

    /**
     * The times of the rows from the top, as 01:23:20
     *
     * @return list<string>
     */
    private function times(Crawler $page): array
    {
        $words = $page->filter('tr[id^="solved-"] .ps-time-value')->each(static fn (Crawler $time): string => trim($time->text()));

        return array_values(array_filter($words, static fn (string $time): bool => preg_match('/^\d+:\d\d:\d\d$/', $time) === 1));
    }

    /**
     * @return list<string>
     */
    private function tabs(Crawler $page): array
    {
        return $page->filter('.player-head-tabs .page-tab-words')->each(static fn (Crawler $tab): string => trim($tab->text()));
    }

    /**
     * @return list<null|string>
     */
    private function waysIn(Crawler $page): array
    {
        return $page->filter('[data-testid="profile-ways-in"] a')->each(static fn (Crawler $row): null|string => $row->attr('data-testid'));
    }
}
