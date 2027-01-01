<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TimesBoardOnScreen;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\KeptRows;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Back asks for a page with as many rows as were shown (assets/kept_rows.js, RequestedKeptRows): the answer holds the very
 * rows the taps on "Show more" brought one after another - same list, same order, nobody else - and the same buttons.
 */
final class KeptRowsTest extends WebTestCase
{
    use LeaderboardSeeding;
    use LiveComponentBrowserRequests;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testThePageAskedWithANumberHoldsTheRowsOfTheTaps(): void
    {
        $this->seedLists();
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        $lists = [
            // The viewer stands far down: rows from the top, above their own and (times) the whole gap
            'MspRatingLadder' => ['/en/msp-rating', ['revealGap', 'revealGapAbove'], 'tbody tr, .lb-show-more'],
            'PuzzleTimes' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04, ['showMore'], 'tr.lb-row, .show-more'],
            'PlayerSolvedPuzzles' => ['/en/player-results/' . PlayerFixture::PLAYER_REGULAR, ['showMore', 'showMore'], '[data-controller="row-link"], .show-more'],
            'Comparison' => ['/en/compare?kind=solo', ['showMore', 'showMore'], '[data-testid="comparison-row"], .show-more'],
        ];

        foreach ($lists as $name => [$url, $taps, $rows]) {
            $first = $this->listOf($name, $this->client->request('GET', $url));
            self::assertNull(self::keptOf($first), $name . ': nothing was opened yet');
            $opened = $first;

            foreach ($taps as $tap) {
                $opened = $this->listOf($name, $this->browserLiveRequest($this->client, $opened, $tap));
            }

            $kept = (string) self::keptOf($opened);
            $back = $this->listOf($name, $this->back($url, $kept));

            self::assertGreaterThan(count($this->rows($first, $rows)) + 20, count($this->rows($opened, $rows)), $name . ': the taps bring rows');
            self::assertSame($this->rows($opened, $rows), $this->rows($back, $rows), $name);
            self::assertSame($kept, self::keptOf($back), $name . ': Back a second time');
        }
    }

    /**
     * The boards that fetch their further rows from an address: Times (streams), Level, the holders of an achievement (frames)
     */
    public function testTheBoardsWithAnAddressForMoreRowsHoldThemToo(): void
    {
        $this->seedLists();
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        // Times: the last answer has the rows of that tap only, so the whole board as the browser holds it
        $board = $this->client->request('GET', '/en/ladder/solo/1000-pieces');
        self::assertCount(0, $board->filter('[data-kept-rows]'));
        $onScreen = new TimesBoardOnScreen($this->listOf('LadderTable', $board));
        $onScreen->tap($this->client, 'down');
        $onScreen->tap($this->client, 'up');
        $kept = $this->keptIn((string) $this->client->getResponse()->getContent());
        $back = $this->back('/en/ladder/solo/1000-pieces', $kept);
        $backOnScreen = new TimesBoardOnScreen($this->listOf('LadderTable', $back));
        self::assertGreaterThan(125, count($onScreen->ranks()));
        self::assertSame($onScreen->ranks(), $backOnScreen->ranks());
        self::assertSame($this->rows($onScreen->table(), 'tr'), $this->rows($backOnScreen->table(), 'tr'));
        self::assertSame([$kept], $back->filter('[data-kept-rows]')->extract(['data-kept-rows']));
        self::assertCount(0, $this->back('/en/ladder/solo/500-pieces', $kept)->filter('[data-kept-rows]'), 'Another board');

        $framed = [
            ['/en/ladder/level', '#progress-board', '.lb-gap-row form, .lb-show-more form', 'tbody tr, .lb-show-more', 2, '/en/ladder/level?country=cz'],
            ['/en/achievements/zen_puzzler', '#holders-tier-1', '.show-more-button', '.holder-row, .show-more', 1, '/en/achievements/zen_puzzler?country=cz'],
        ];

        foreach ($framed as [$url, $frame, $tapped, $rows, $taps, $another]) {
            $first = $this->client->request('GET', $url)->filter($frame);
            self::assertCount(0, $first->filter('[data-kept-rows]'));
            $opened = $first;

            for ($tap = 0; $tap < $taps; $tap++) {
                $button = $opened->filter($tapped)->first();
                $address = $button->attr('href') ?? $button->attr('action') . '?' . implode('&', $button->filter('input')->each(static fn (Crawler $input): string => $input->attr('name') . '=' . rawurlencode((string) $input->attr('value'))));
                $opened = $this->client->request('GET', $address, server: ['HTTP_TURBO_FRAME' => ltrim($frame, '#')])->filter($frame);
            }

            $kept = (string) $opened->filter('[data-kept-rows]')->attr('data-kept-rows');
            $back = $this->back($url, $kept);
            self::assertGreaterThan(count($this->rows($first, $rows)) + 90, count($this->rows($opened, $rows)), $url);
            self::assertSame($this->rows($opened, $rows), $this->rows($back->filter($frame), $rows), $url);
            self::assertSame([$kept], $back->filter('[data-kept-rows]')->extract(['data-kept-rows']), $url);
            self::assertCount(0, $back->filter('[data-controller="leaderboard-window"]'), $url . ': nothing new to announce');
            self::assertCount(0, $this->back($another, $kept)->filter('[data-kept-rows]'), $another);
        }
    }

    private function keptIn(string $answer): string
    {
        self::assertSame(1, preg_match('/ data-kept-rows="([^"]+)"/', $answer, $found));

        return html_entity_decode($found[1]);
    }

    /**
     * Never another list's rows, never more than KeptRows::UP_TO, and nonsense changes nothing
     */
    public function testAnotherListAndNonsenseStartFromTheTop(): void
    {
        $this->seedLists();
        $url = '/en/player-results/' . PlayerFixture::PLAYER_REGULAR;
        $rows = fn (string $url, string $kept): int => count($this->rows($this->listOf('PlayerSolvedPuzzles', $this->back($url, $kept)), '[data-controller="row-link"]'));

        $opened = $this->listOf('PlayerSolvedPuzzles', $this->client->request('GET', $url));
        $opened = $this->listOf('PlayerSolvedPuzzles', $this->browserLiveRequest($this->client, $opened, 'showMore'));
        $kept = (string) self::keptOf($opened);

        self::assertSame(100, $rows($url, $kept));

        foreach ([$url . '?sort=newest' => $kept, $url => str_replace('"of":"results"', '"of":"rating"', $kept)] as $address => $header) {
            self::assertSame(50, $rows($address, $header));
        }

        foreach (['', '{', '7', '{"of":"results","list":"x"}', '{"of":"results","list":7,"rows":"100"}'] as $nonsense) {
            self::assertSame(50, $rows($url, $nonsense));
        }

        self::assertEquals(new KeptRows('x', KeptRows::UP_TO), KeptRows::capped('x', 90_000, 90_000, 90_000));
        self::assertEquals(new KeptRows('x', 100, 40, 60), KeptRows::capped('x', 100, 900, 60));
        self::assertEquals(new KeptRows('x', 0), KeptRows::capped('x', -5, -5, -5));
    }

    /**
     * Until January 2027 the results opened newest first, and the address of such a page names no order: its list does
     */
    public function testBackToResultsLeftNewestFirstKeepsTheirOrder(): void
    {
        $this->seedLists();
        $url = '/en/player-results/' . PlayerFixture::PLAYER_REGULAR;
        $rows = fn (Crawler $page): array => $this->rows($this->listOf('PlayerSolvedPuzzles', $page), '[data-controller="row-link"]');

        $opened = $this->browserLiveRequest($this->client, $this->listOf('PlayerSolvedPuzzles', $this->client->request('GET', $url . '?sort=newest')), 'showMore');
        $kept = (string) self::keptOf($this->listOf('PlayerSolvedPuzzles', $opened));
        $newest = $rows($this->back($url . '?sort=newest', $kept));

        self::assertCount(100, $newest);
        self::assertNotSame($newest, $rows($this->back($url . '?sort=oldest', $kept)));
        self::assertSame($newest, $rows($this->back($url, $kept)));
        self::assertSame($rows($this->client->request('GET', $url)), $rows($this->back($url, str_replace('|newest|', '|cheapest|', $kept))), 'No order of the list');
    }

    /**
     * The owner's collection and own fields are private, so not in the address: Back's request says them. The list is made anew,
     * a puzzle put into a collection meanwhile is gone from "Not in any collection". A fresh visit starts without them, and
     * nobody but the owner gets anything of them
     */
    public function testBackBringsThePrivateFiltersToTheOwnerAlone(): void
    {
        $url = '/en/player-results/' . PlayerFixture::PLAYER_WITH_STRIPE;
        $puzzles = static fn (Crawler $list): array => $list->filter('tr[id^="solved-solo-"]')->each(static fn (Crawler $row): string => substr((string) $row->attr('id'), strlen('solved-solo-')));
        $scenario = new CustomFieldsScenario(self::getContainer());
        $acquired = $scenario->field(PlayerFixture::PLAYER_WITH_STRIPE, 'Acquired', CustomFieldType::Choice, ['Bought']);
        $scenario->setValues($scenario->result(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID), PlayerFixture::PLAYER_WITH_STRIPE, [$acquired => 'Bought']);
        $scenario->forgetLoadedEntities();
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_WITH_STRIPE);

        $all = $this->listOf('PlayerSolvedPuzzles', $this->client->request('GET', $url));
        self::assertNull(self::keptOf($all));

        // The browser says its address and gets the new one
        $this->client->setServerParameter('HTTP_X_LIVE_URL', $url);
        $filtered = $this->listOf('PlayerSolvedPuzzles', $this->browserLiveRequest($this->client, $all, updated: ['collection' => PlayerSolvedPuzzles::COLLECTION_NONE]));
        $address = (string) $this->client->getResponse()->headers->get('X-Live-Url');
        $kept = (string) self::keptOf($filtered);
        $uncollected = $puzzles($filtered);
        self::assertGreaterThan(0, count($uncollected));
        self::assertLessThan(count($puzzles($all)), count($uncollected));
        self::assertStringContainsString('sort=fastest', $address, 'The other filters are in it');
        self::assertStringNotContainsString('none', $address, 'Not in the address');

        $back = $this->listOf('PlayerSolvedPuzzles', $this->back($url, $kept));
        self::assertSame($uncollected, $puzzles($back));
        self::assertSame($kept, self::keptOf($back), 'Back a second time');
        self::assertCount(1, $back->filter('.filter-pill--chosen'));

        // Added on the puzzle's page
        $this->collect(array_shift($uncollected));
        self::assertSame($uncollected, $puzzles($this->listOf('PlayerSolvedPuzzles', $this->back($url, $kept))));

        // The last one too: nothing is left, and the filter can be taken off
        array_walk($uncollected, $this->collect(...));
        $empty = $this->listOf('PlayerSolvedPuzzles', $this->back($url, $kept));
        self::assertSame([], $puzzles($empty));
        self::assertCount(1, $empty->filter('.filter-pill--chosen .filter-pill-remove'));

        // A collection for members, and an own field
        $trefl = $this->listOf('PlayerSolvedPuzzles', $this->browserLiveRequest($this->client, $all, updated: ['collection' => CollectionFixture::COLLECTION_STRIPE_TREFL]));
        $keptTrefl = (string) self::keptOf($trefl);
        self::assertSame($puzzles($trefl), $puzzles($this->listOf('PlayerSolvedPuzzles', $this->back($url, $keptTrefl))));

        $chip = $this->browserLiveRequest($this->client, $all, 'openOwnFields')->filter('[data-testid="profile-own-field"][data-field="' . $acquired . '"] [data-testid="profile-own-chip"]')->first();
        self::assertSame('Bought', trim($chip->text()));
        $own = $this->listOf('PlayerSolvedPuzzles', $this->browserLiveRequest($this->client, $all, 'toggleOwn', args: ['field' => $acquired, 'token' => (string) $chip->attr('data-live-token-param')]));
        $address = (string) $this->client->getResponse()->headers->get('X-Live-Url');
        self::assertStringContainsString('sort=fastest', $address);
        self::assertStringNotContainsString($acquired, $address, 'Not in the address');
        $keptOwn = (string) self::keptOf($own);
        self::assertCount(1, $puzzles($own));
        self::assertSame($puzzles($own), $puzzles($this->listOf('PlayerSolvedPuzzles', $this->back($url, $keptOwn))));

        // A fresh visit, and a collection that is not the owner's
        self::assertSame($puzzles($all), $puzzles($this->listOf('PlayerSolvedPuzzles', $this->client->request('GET', $url))));
        self::assertSame($puzzles($all), $puzzles($this->listOf('PlayerSolvedPuzzles', $this->back($url, str_replace(CollectionFixture::COLLECTION_STRIPE_TREFL, CollectionFixture::COLLECTION_FAVORITES, $keptTrefl)))));

        // The membership ended: the main collection only, as with a tap
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM membership WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $lapsed = $this->listOf('PlayerSolvedPuzzles', $this->back($url, $keptTrefl));
        self::assertSame($puzzles($all), $puzzles($lapsed));
        self::assertNull(self::keptOf($lapsed));

        // Another account in the same tab, and nobody
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
        $this->assertNothingPrivate($url, [$kept, $keptTrefl, $keptOwn], $puzzles($all), $puzzles);
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->assertNothingPrivate($url, [$kept, $keptTrefl, $keptOwn], $puzzles($all), $puzzles);
    }

    /**
     * @param list<string> $keptByTheOwner
     * @param array<string> $all
     * @param \Closure(Crawler): array<string> $puzzles
     */
    private function assertNothingPrivate(string $url, array $keptByTheOwner, array $all, \Closure $puzzles): void
    {
        foreach ($keptByTheOwner as $kept) {
            $list = $this->listOf('PlayerSolvedPuzzles', $this->back($url, $kept));
            self::assertSame($all, $puzzles($list));
            self::assertNull(self::keptOf($list));

            // Nor do the rows alone, which take the same header
            $this->back(str_replace('/player-results/', '/player-result-rows/', $url) . '?offset=0', $kept);
            self::assertInstanceOf(JsonResponse::class, $this->client->getResponse());
            $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsString($answer['html']);
            self::assertSame($all, $puzzles(new Crawler('<table>' . $answer['html'] . '</table>')));
            self::assertIsString($answer['keptRows']);
            self::assertStringNotContainsString('"collection"', $answer['keptRows']);
            self::assertStringNotContainsString('"own"', $answer['keptRows']);
        }
    }

    private function collect(string $puzzleId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO collection_item (id, added_at, collection_id, player_id, puzzle_id) VALUES (gen_random_uuid(), ' . TestClock::SQL_NOW . ', NULL, :player, :puzzle)',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => $puzzleId],
        );
    }

    /**
     * A guest's page is kept for everybody for a minute - not the one asked with a number
     */
    public function testTheAnswerIsNotKeptForOtherVisitors(): void
    {
        $this->client->request('GET', '/en/msp-rating');
        self::assertStringContainsString('s-maxage', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->back('/en/msp-rating', new KeptRows('||', 75)->attribute('rating'));
        self::assertStringNotContainsString('s-maxage', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    // As kept_rows.js sends it
    private function back(string $url, string $kept): Crawler
    {
        $crawler = $this->client->request('GET', $url, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode('[' . $kept . ']')]);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * On the list's root, or in the box a script says it anew in
     */
    private static function keptOf(Crawler $list): null|string
    {
        $inside = $list->filter('[data-kept-rows]');

        return $list->attr('data-kept-rows') ?? ($inside->count() > 0 ? $inside->attr('data-kept-rows') : null);
    }

    private function listOf(string $component, Crawler $page): Crawler
    {
        $list = $page->filter('[data-live-name-value="' . $component . '"]');
        self::assertCount(1, $list, $component);

        return $list;
    }

    /**
     * @return list<string>
     */
    private function rows(Crawler $list, string $selector): array
    {
        return $list->filter($selector)->each(static fn (Crawler $row): string => $row->attr('id') . ' ' . $row->text());
    }

    /**
     * 250 solvers of one puzzle, all rated above the viewer; 160 puzzles the viewer and another player both solved; 70 offers
     */
    private function seedLists(): void
    {
        $solvers = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 250, firstSeconds: 100);
        $database = self::getContainer()->get(Connection::class);
        $now = TestClock::SQL_NOW;

        $database->executeStatement(
            "INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at)
             SELECT gen_random_uuid(), CAST(id AS UUID), 500, 3 - n * 0.001, {$now}
             FROM unnest(CAST(:players AS TEXT[])) WITH ORDINALITY AS rated (id, n)
             ON CONFLICT (player_id, pieces_count) DO UPDATE SET elo_rating = EXCLUDED.elo_rating",
            ['players' => '{' . implode(',', [...$solvers, PlayerFixture::PLAYER_REGULAR]) . '}'],
        );
        $players = ['players' => '{' . implode(',', $solvers) . '}'];
        $database->executeStatement(
            "UPDATE player SET country = CASE WHEN n % 100 = 0 THEN 'cz' END, xp_total = 90000 - n
             FROM unnest(CAST(:players AS TEXT[])) WITH ORDINALITY AS seeded (seeded_id, n) WHERE player.id = CAST(seeded_id AS UUID)",
            $players,
        );
        $database->executeStatement("INSERT INTO membership (id, player_id, created_at, granted_until) SELECT gen_random_uuid(), CAST(id AS UUID), {$now}, {$now} + INTERVAL '30 days' FROM unnest(CAST(:players AS TEXT[])) AS id", $players);
        $database->executeStatement("INSERT INTO badge (id, player_id, type, earned_at, tier, revealed_at) SELECT gen_random_uuid(), CAST(id AS UUID), 'zen_puzzler', {$now} - n * INTERVAL '1 hour', 1, {$now} FROM unnest(CAST(:players AS TEXT[])) WITH ORDINALITY AS seeded (id, n)", $players);
        $database->executeStatement(
            "WITH puzzles AS (
                INSERT INTO puzzle (id, pieces_count, name, approved, is_available, manufacturer_id)
                SELECT gen_random_uuid(), 500 + g, 'Shared ' || g, true, true, (SELECT id FROM manufacturer ORDER BY id LIMIT 1) FROM generate_series(1, 160) AS g
                RETURNING id
             ),
             solvers (player_id, seconds) AS (VALUES (CAST(:a AS UUID), 1800), (CAST(:b AS UUID), 1900))
             INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, suspicious, puzzling_type, puzzlers_count)
             SELECT gen_random_uuid(), solvers.player_id, puzzles.id, solvers.seconds, {$now} - INTERVAL '1 day', {$now} - INTERVAL '1 day', true, true, false, 'solo', 1
             FROM puzzles CROSS JOIN solvers",
            ['a' => PlayerFixture::PLAYER_REGULAR, 'b' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
    }
}
