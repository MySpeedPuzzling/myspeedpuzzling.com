<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SolvedPuzzles;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\ListWindow;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\AskedRows;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Solved puzzles" with a part of its rows (Services\SolvedWindow, docs/design-system/long-lists.md): who gets it, that the two answers
 * say what the page with every row says, and the list on paper. The script: FarRowsScriptTest; what a collection has besides:
 * CollectionWindowTest and CollectionListAnswersTest.
 */
final class SolvedWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    // A member
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string VISITOR = PlayerFixture::PLAYER_REGULAR;

    // Said for the other lists' filters and orders; this page has none of them and its cards say nothing of it
    private const array ONLY_IN_THE_DATA = ['name', 'brand', 'ean', 'solved', 'lent', 'comment'];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    #[TestWith([null, self::ADMIN], 'an admin, as the site is set up')]
    #[TestWith(['everybody', self::PLAYER], 'a player')]
    public function testABigListOfItsOwnerComesWithItsFirstRows(null|string $audience, string $owner): void
    {
        $this->switchTo($audience);
        $this->fill(ListWindow::FROM, $owner);
        TestingLogin::asPlayer($this->browser, $owner);
        $address = self::pageOf($owner);
        $page = $this->browser->request('GET', $address);

        self::assertResponseIsSuccessful();
        $first = self::rowsOf($page);
        self::assertCount(50, $first);
        self::assertSame('300 puzzles', $page->filter('#solved-count')->text());
        self::assertStringContainsString('300', $page->filter('[data-collection-filter-target="visibleCount"]')->text());
        self::assertCount(0, $page->filter('.rows-in-steps'));
        self::assertStringContainsString('"rows":300', (string) $page->filter('[data-remembers]')->attr('data-remembers'));

        $list = $page->filter('[data-controller~="collection-filter"]');
        self::assertSame(CollectionListAnswers::address($address) . '/data.json', $list->attr('data-collection-filter-data-url-value'));
        self::assertSame(CollectionListAnswers::address($address) . '/rows', $list->attr('data-collection-filter-rows-url-value'));

        foreach (['pieces', 'brand', 'artist'] as $filter) {
            self::assertCount(1, $page->filter('.filter-sheet [data-filter-part="' . $filter . '"]:not([hidden])'), $filter);
        }

        // Without the script: a plain link to the next part, which is no page of its own for a search engine
        $second = $this->browser->click($page->filter('[data-collection-filter-target="end"]:not([hidden]) a[data-show-more-target="button"]')->link());
        self::assertCount(50, self::rowsOf($second));
        self::assertSame([], array_intersect($first, self::rowsOf($second)));
        self::assertCount(0, $second->filter('.filter-place, [data-collection-filter-data-url-value]'));
        self::assertSame(['noindex, follow'], $second->filter('meta[name="robots"]')->extract(['content']));
        self::assertSame([$address, $address . '?part=3'], $second->filter('.page-numbers-arrow')->extract(['href']));

        // Back: the rows around the reader's place, for that one request
        $far = self::rowsOf($this->browser->request('GET', $address . '?part=4'));
        $kept = array_reverse(array_slice($far, 10, 30));
        $around = $this->browser->request('GET', $address, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode(json_encode([['of' => 'collection-place', 'ids' => implode('.', [...$kept, PuzzleFixture::PUZZLE_4000]), 'boxes' => '']], JSON_THROW_ON_ERROR))]);
        self::assertSame($kept, self::rowsOf($around));
        self::assertCount(1, $around->filter('[data-around-place]'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        // On paper on the web alone, printing inside the apps is unverified
        self::assertCount(1, $page->filter('form[data-action="submit->collection-filter#listToPrint"][target="_blank"][data-turbo="false"][action="/en/solved-puzzles-print"] button'));
        self::assertCount(1, $page->filter('.d-print-block'));
        $inTheApp = $this->browser->request('GET', $address, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)']);
        self::assertCount(50, self::rowsOf($inTheApp));
        self::assertCount(0, $inTheApp->filter('[data-testid="collection-print-link"], .d-print-block'));
    }

    #[TestWith([null, 300, self::PLAYER, self::PLAYER], 'a player who is no admin, as the site is set up')]
    #[TestWith(['everybody', 299, self::PLAYER, self::PLAYER], 'one puzzle too few')]
    #[TestWith(['nobody', 300, self::ADMIN, self::ADMIN], 'switched off')]
    #[TestWith(['everybody', 300, self::PLAYER, self::VISITOR], 'somebody else: a switch of their own (VisitorListsWindowTest)')]
    #[TestWith(['everybody', 300, self::PLAYER, null], 'a guest')]
    public function testEverybodyElseHasEveryRowInThePage(null|string $audience, int $puzzles, string $owner, null|string $viewer): void
    {
        $this->switchTo($audience);
        $this->fill($puzzles, $owner);
        $this->signIn($viewer);
        $page = $this->browser->request('GET', self::pageOf($owner));

        self::assertResponseIsSuccessful();
        self::assertCount($puzzles, self::rowsOf($page));
        self::assertCount(0, $page->filter('[data-collection-filter-data-url-value], [data-collection-filter-target="waits"], [data-testid="collection-print-link"], .d-print-block'));
        self::assertCount(1, $page->filter('.rows-in-steps'));
    }

    /**
     * The statement that tells how long the list is runs for its owner alone, and only while the list may be a big one
     */
    public function testNobodyElsePaysForIt(): void
    {
        $this->fill(10, self::PLAYER);
        $this->browser->disableReboot();
        $statements = [];

        foreach (['nobody', 'everybody'] as $audience) {
            foreach ([self::PLAYER, self::VISITOR, null] as $viewer) {
                self::ensureKernelShutdown();
                $this->switchTo($audience);
                $this->browser = self::createClient();
                $this->browser->disableReboot();
                $this->signIn($viewer);
                $this->browser->request('GET', self::pageOf(self::PLAYER));
                $this->startCountingQueries($this->browser);
                $this->browser->request('GET', self::pageOf(self::PLAYER));
                self::assertResponseIsSuccessful();
                $statements[$viewer ?? 'guest'][] = $this->queryCount($this->browser);
            }
        }

        self::assertSame([1, 0, 0], array_values(array_map(static fn (array $counts): int => $counts[1] - $counts[0], $statements)));
    }

    /**
     * The list has something of everything: its search finds the people, a loan and a tier stand on the rows
     */
    public function testTheAnswersSayWhatThePageSays(): void
    {
        $this->switchTo('nobody');
        $this->fill(5, self::PLAYER);
        $this->database->insert('lent_puzzle', [
            'id' => Uuid::uuid7()->toString(), 'current_holder_player_id' => self::PLAYER, 'owner_name' => 'Zoë Lender', 'puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'lent_at' => '2026-01-01 12:00:00',
        ]);
        $this->solve(PuzzleFixture::PUZZLE_500_04, self::PLAYER);
        $this->signIn(self::PLAYER);
        $url = self::pageOf(self::PLAYER);
        $page = $this->browser->request('GET', $url);
        $rows = $page->filter('#solved-list-container [data-puzzle-id]')->each(static fn (Crawler $card): array => CollectionListAnswers::sorted(array_diff_key(CollectionListAnswers::dataset($card), ['collectionFilterTarget' => true])));
        self::assertGreaterThan(5, count($rows));

        $this->browser->request('GET', CollectionListAnswers::address($url) . '/data.json');
        self::assertResponseIsSuccessful();
        CollectionListAnswers::assertNeverKept($this->browser);
        $data = CollectionListAnswers::unpacked((string) $this->browser->getResponse()->getContent());
        self::assertSame([], $data['boxes']);
        self::assertSame($rows, array_map(static fn (array $row): array => CollectionListAnswers::sorted(array_diff_key($row, array_flip(self::ONLY_IN_THE_DATA))), $data['rows']));
        self::assertSame("zoe lender\n", array_column($data['rows'], 'people', 'puzzleId')[PuzzleFixture::PUZZLE_500_04] ?? null);
        self::assertArrayHasKey('difficultyTier', $data['rows'][0]);

        // The other way round and not all of them, then one alone: a row leans on no other
        $ids = array_column($data['rows'], 'puzzleId');
        $onThePage = CollectionListAnswers::rowsOf(RowMenus::opened($page));

        foreach ([array_slice(array_reverse($ids), 1), [$ids[0]]] as $asked) {
            $answer = $this->browser->request('GET', CollectionListAnswers::address($url) . '/rows?ids=' . implode(',', $asked));
            self::assertResponseIsSuccessful();
            CollectionListAnswers::assertNeverKept($this->browser);
            $brought = CollectionListAnswers::rowsOf(RowMenus::opened($answer));
            self::assertSame($asked, array_keys($brought));

            foreach ($brought as $id => $row) {
                self::assertSame($onThePage[$id] ?? null, $row, $id);
            }
        }
    }

    public function testWhoeverMaySeeThePageIsAnswered(): void
    {
        $this->fill(3, self::PLAYER);
        $url = self::pageOf(self::PLAYER);
        $id = $this->idsOnTheList(self::PLAYER)[0];

        foreach (['public' => true, 'private' => false] as $visibility => $isAnswered) {
            $this->database->update('player', ['solved_puzzles_visibility' => $visibility], ['id' => self::PLAYER]);

            foreach ([self::VISITOR, self::ADMIN, null] as $viewer) {
                $this->signIn($viewer);
                self::assertSame($isAnswered, str_contains(CollectionListAnswers::everything($this->browser, $url, [$id]), $id), $visibility . ' for ' . ($viewer ?? 'a guest'));
            }
        }

        $this->signIn(self::PLAYER);
        self::assertStringContainsString($id, CollectionListAnswers::everything($this->browser, $url, [$id]));
        self::assertSame('', CollectionListAnswers::everything($this->browser, self::pageOf('what'), [$id]));

        // Not on the list, and no list of ids
        $address = CollectionListAnswers::address($url) . '/rows?ids=';
        self::assertCount(0, $this->browser->request('GET', $address . Uuid::uuid7()->toString())->filter('[data-puzzle-id]'));
        self::assertResponseIsSuccessful();
        $tooMany = implode(',', array_map(static fn (): string => Uuid::uuid7()->toString(), range(0, AskedRows::MOST_AT_ONCE)));

        foreach (['', 'abc', $id . ',', $tooMany] as $wrong) {
            $this->browser->request('GET', $address . $wrong);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('', $this->browser->getResponse()->getContent());
        }
    }

    public function testTheListOnPaper(): void
    {
        $this->fill(4, self::PLAYER);
        $this->signIn(self::PLAYER);
        $page = $this->browser->request('GET', '/en/solved-puzzles-print');
        self::assertResponseIsSuccessful();
        CollectionListAnswers::assertNeverKept($this->browser);
        self::assertSame('Solved Puzzles', $page->filter('h1')->text());
        self::assertSame(self::pageOf(self::PLAYER), $page->filter('.controls a')->attr('href'));

        $printed = static fn (Crawler $page): array => $page->filter('li[data-puzzle-id]')->extract(['data-puzzle-id']);
        $all = $printed($page);
        self::assertSame($this->idsOnTheList(self::PLAYER), $all);

        $chosen = [$all[3], $all[0]];
        self::assertSame($chosen, $printed($this->browser->request('POST', '/en/solved-puzzles-print', ['puzzles' => implode(',', [...$chosen, PuzzleFixture::PUZZLE_4000])])));
        self::assertSame([], $printed($this->browser->request('POST', '/en/solved-puzzles-print', ['puzzles' => 'none'])));

        $this->signIn(null);
        $this->browser->request('GET', '/en/solved-puzzles-print');
        self::assertResponseRedirects();
    }

    private function switchTo(null|string $audience): void
    {
        // null = as the site is set up: admins
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('SOLVED_WINDOW', $audience);
        }
    }

    private function signIn(null|string $playerId): void
    {
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    private static function pageOf(string $playerId): string
    {
        return '/en/solved-puzzles/' . $playerId;
    }

    /**
     * @return list<string>
     */
    private static function rowsOf(Crawler $page): array
    {
        return $page->filter('#solved-list-container [data-puzzle-id][data-collection-filter-target="item"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }

    /**
     * @return list<string>
     */
    private function idsOnTheList(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT puzzle.id FROM puzzle WHERE puzzle.id IN (SELECT puzzle_id FROM puzzle_solving_time WHERE player_id = :id) ORDER BY puzzle.name, puzzle.id', ['id' => $playerId]);

        return $ids;
    }

    /**
     * The player has solved exactly these many puzzles, all made up
     */
    private function fill(int $puzzles, string $owner): void
    {
        $this->database->executeStatement("UPDATE player SET solved_puzzles_visibility = 'public' WHERE id = :id", ['id' => $owner]);
        $this->database->executeStatement("DELETE FROM puzzle_solving_time WHERE player_id = :id OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:id AS UUID)))", ['id' => $owner]);
        $this->database->executeStatement(
            "WITH made_up AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null, 'name', 'Made up ' || (:count - number)))).* FROM puzzle p, generate_series(1, :count) number WHERE p.id = :source RETURNING id)
             INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) SELECT gen_uuid_v7(), :owner, made_up.id, 3600, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true FROM made_up',
            ['source' => PuzzleFixture::PUZZLE_500_01, 'count' => $puzzles, 'owner' => $owner],
        );
    }

    private function solve(string $puzzleId, string $owner): void
    {
        $this->database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (gen_uuid_v7(), :owner, :puzzle, 3600, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true)',
            ['owner' => $owner, 'puzzle' => $puzzleId],
        );
    }
}
