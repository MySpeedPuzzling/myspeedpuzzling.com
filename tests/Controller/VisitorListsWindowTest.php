<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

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
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Somebody else's big "Solved puzzles", "Unsolved puzzles" and wishlist with a part of their rows (Services\SolvedWindow, UnsolvedWindow,
 * WishlistWindow, docs/design-system/long-lists.md "Somebody else's solved and unsolved puzzles"). The owner's own: SolvedWindowTest,
 * UnsolvedWindowTest, WishlistWindowTest. What a visitor is told of the wishes: VisitorsWishlistTest.
 */
final class VisitorListsWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    // A member too: reads difficulty and their own estimates
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;

    // Said for the other lists' filters and orders; these pages have none of them and their cards say nothing of it
    private const array ONLY_IN_THE_DATA = ['name', 'brand', 'ean', 'comment'];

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

    #[TestWith(['solved', null, self::ADMIN], 'solved: an admin, as the site is set up')]
    #[TestWith(['solved', 'everybody', null], 'solved: a guest')]
    #[TestWith(['unsolved', null, self::ADMIN], 'unsolved: an admin, as the site is set up')]
    #[TestWith(['unsolved', 'everybody', null], 'unsolved: a guest')]
    #[TestWith(['wishlist', null, self::ADMIN], 'wishlist: an admin, as the site is set up')]
    #[TestWith(['wishlist', 'everybody', null], 'wishlist: a guest')]
    public function testABigListComesWithItsFirstRows(string $list, null|string $audience, null|string $viewer): void
    {
        $this->switchTo($audience);
        $this->fill($list, ListWindow::FROM);
        $this->signIn($viewer);
        $address = self::pageOf($list);
        $page = $this->browser->request('GET', $address);

        self::assertResponseIsSuccessful();
        self::assertCount(50, self::rowsOf($page));
        self::assertSame('300 puzzles', $page->filter("#{$list}-count")->text());
        $listed = $page->filter('[data-controller~="collection-filter"]');
        self::assertSame(CollectionListAnswers::address($address) . '/data.json', $listed->attr('data-collection-filter-data-url-value'));
        self::assertSame(CollectionListAnswers::address($address) . '/rows', $listed->attr('data-collection-filter-rows-url-value'));
        self::assertSame(['index, follow'], $page->filter('meta[name="robots"]')->extract(['content']));
        self::assertCount(0, $page->filter('[data-remembers], [data-collection-selection-target]'), "The owner's own tools");

        // Without the script, and for a search engine: links it may follow lead through all rows
        $more = $page->filter('[data-collection-filter-target="end"]:not([hidden]) a[data-show-more-target="button"]');
        self::assertSame([[$address . '?part=2', '']], $more->extract(['href', 'rel']));
        $seen = [self::rowsOf($page)];

        for ($part = 2; $part <= 6; $part++) {
            $next = $this->browser->request('GET', $address . '?part=' . $part);
            $seen[] = self::rowsOf($next);
            self::assertCount(0, $next->filter('.page-numbers-arrow[rel~="nofollow"], .filter-place, [data-collection-filter-data-url-value]'));
            self::assertSame(['noindex, follow'], $next->filter('meta[name="robots"]')->extract(['content']));
        }

        self::assertCount(300, array_unique(array_merge(...$seen)));

        // "Print the list" behind a ⋯ that has nothing else - on the web alone
        self::assertCount(1, $page->filter('.page-head-buttons .dropdown-menu > li'));
        self::assertCount(1, $page->filter('.page-head.page-head--dots-beside'), "In the title's own line on a phone");
        $print = $page->filter('.page-head-buttons .dropdown-menu form')->form();
        self::assertSame(CollectionListAnswers::printAddress($address), (string) parse_url($print->getUri(), PHP_URL_PATH));
        $paper = $this->browser->submit($print);
        self::assertResponseIsSuccessful();
        CollectionListAnswers::assertNeverKept($this->browser);
        self::assertCount(300, $paper->filter('li[data-puzzle-id]'));
        self::assertSame($address, $paper->filter('.controls a')->attr('href'));
        self::assertCount(0, $this->browser->request('GET', $address, server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)'])->filter('[data-testid="collection-print-link"], .d-print-block'));
    }

    /**
     * The owner's switches do not speak for others, and the visitors' one does not speak for the owner
     */
    #[TestWith([null, 300, self::PLAYER], 'as the site is set up: a player')]
    #[TestWith([null, 300, null], 'as the site is set up: a guest')]
    #[TestWith(['nobody', 300, self::ADMIN], 'switched off')]
    #[TestWith(['a word nobody knows', 300, self::ADMIN], 'a mistake in the setting')]
    #[TestWith(['everybody', 299, null], 'one puzzle too few')]
    #[TestWith(['everybody', 300, self::OWNER], 'the owner')]
    public function testEverybodyElseHasEveryRowInThePage(null|string $audience, int $puzzles, null|string $viewer): void
    {
        foreach (['SOLVED_WINDOW', 'UNSOLVED_WINDOW', 'WISHLIST_WINDOW'] as $own) {
            $this->overrideFeatureFlagEnvValue($own, $viewer === self::OWNER ? 'nobody' : 'everybody');
        }

        $this->switchTo($audience);
        $this->signIn($viewer);

        foreach (['solved', 'unsolved', 'wishlist'] as $list) {
            $this->fill($list, $puzzles);
            // An address with a part is the whole page to them, and still no page of its own for a search engine
            $page = $this->browser->request('GET', self::pageOf($list) . '?part=2');

            self::assertResponseIsSuccessful();
            self::assertCount($puzzles, self::rowsOf($page), $list);
            self::assertCount(0, $page->filter('[data-collection-filter-data-url-value], [data-collection-filter-target="waits"], [data-testid="collection-print-link"], .d-print-block'), $list);
            self::assertCount(1, $page->filter('.rows-in-steps'), $list);
            self::assertSame(['noindex, follow'], $page->filter('meta[name="robots"]')->extract(['content']));
        }
    }

    /**
     * A guest's page may be kept for others: it is the same whoever looked before, and nothing of a signed-in viewer - or of one
     * reader's place on it - may ever be kept
     */
    #[TestWith(['solved'])]
    #[TestWith(['unsolved'])]
    #[TestWith(['wishlist'])]
    public function testNothingOfAViewerIsKeptForTheNext(string $list): void
    {
        $this->switchTo('everybody');
        $this->fill($list, ListWindow::FROM);
        $page = self::pageOf($list);
        $first = self::rowsOf($this->browser->request('GET', $page))[0];

        // The two have something of their own to say about the first row
        foreach ([[self::PLAYER, 7201], [self::ADMIN, 7202]] as [$player, $seconds]) {
            $this->solve($first, $player, $seconds);
        }

        $answers = CollectionListAnswers::address($page);
        $rows = $answers . '/rows?ids=' . $first;
        $addresses = [$page, $page . '?part=2', $answers . '/data.json', $rows, (string) CollectionListAnswers::printAddress($page)];
        $guest = $this->said($addresses, null);
        self::assertSame([$page, $page . '?part=2'], self::keptForOthers($guest), 'The pages of a guest alone may be kept.');
        $player = $this->said($addresses, self::PLAYER);
        $admin = $this->said($addresses, self::ADMIN);

        foreach ([$player, $admin] as $viewers) {
            self::assertSame([], self::keptForOthers($viewers));
        }

        // The control: each of them reads their own time there
        foreach ([$page, $rows] as $address) {
            self::assertStringContainsString('2:00:01', $player[$address][0]);
            self::assertStringContainsString('2:00:02', $admin[$address][0]);
            self::assertStringNotContainsString('2:00:0', $guest[$address][0]);
        }

        // Back with a guest: the rows around their place, for them alone
        $this->signIn(null);
        $far = self::rowsOf($this->browser->request('GET', $page . '?part=4'));
        $back = $this->browser->request('GET', $page, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode(json_encode([['of' => 'collection-place', 'ids' => $far[3], 'boxes' => '']], JSON_THROW_ON_ERROR))]);
        self::assertSame([$far[3]], self::rowsOf($back));
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($this->browser->getResponse()->headers->hasCacheControlDirective('public'));

        self::assertSame($guest, $this->said($addresses, null), 'What a guest gets hangs on nobody who looked before.');
    }

    /**
     * Lent, borrowed and tiers: data and rows say to each viewer what the page with every row says to the same one, and the data names
     * nobody - also while the lending list is open and the rows do
     */
    #[TestWith(['solved', null], 'solved: a guest')]
    #[TestWith(['solved', self::PLAYER], 'solved: a player')]
    #[TestWith(['solved', self::ADMIN], 'solved: a member')]
    #[TestWith(['unsolved', null], 'unsolved: a guest')]
    #[TestWith(['unsolved', self::PLAYER], 'unsolved: a player')]
    #[TestWith(['unsolved', self::ADMIN], 'unsolved: a member')]
    public function testTheAnswersSayWhatThePageSaysToTheSameViewer(string $list, null|string $viewer): void
    {
        $this->switchTo('nobody');
        $this->fill($list, 5);
        $url = self::pageOf($list);
        $this->signIn(null);
        [$lent, $borrowed] = self::rowsOf($this->browser->request('GET', $url));
        $this->database->executeStatement('DELETE FROM lent_puzzle WHERE current_holder_player_id = :id OR owner_player_id = :id', ['id' => self::OWNER]);
        $this->lend($lent, ['owner_player_id' => self::OWNER, 'current_holder_player_id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $this->lend($borrowed, ['current_holder_player_id' => self::OWNER, 'owner_player_id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $this->solve($lent, self::PLAYER, 7201);
        $name = $this->database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($name);
        $this->signIn($viewer);

        foreach (['private' => 0, 'public' => 2] as $visibility => $named) {
            $this->database->update('player', ['lend_borrow_list_visibility' => $visibility], ['id' => self::OWNER]);
            $page = $this->browser->request('GET', $url);
            $rows = $page->filter("#{$list}-list-container [data-puzzle-id]")->each(static fn (Crawler $card): array => CollectionListAnswers::sorted(array_diff_key(CollectionListAnswers::dataset($card), ['collectionFilterTarget' => true])));
            $labels = array_filter($page->filter("#{$list}-list-container .label-pill")->each(static fn (Crawler $label): string => $label->text()), static fn (string $label): bool => str_contains($label, $name));
            self::assertCount($named, array_unique($labels), $visibility);

            $this->browser->request('GET', CollectionListAnswers::address($url) . '/data.json');
            self::assertResponseIsSuccessful();
            CollectionListAnswers::assertNeverKept($this->browser);
            $json = (string) $this->browser->getResponse()->getContent();
            $data = CollectionListAnswers::unpacked($json);
            self::assertSame($rows, array_map(static fn (array $row): array => CollectionListAnswers::sorted(array_diff_key($row, array_flip(self::ONLY_IN_THE_DATA))), $data['rows']));
            // Whom the rows name to this viewer the search finds, and nobody else
            self::assertSame(count($labels), substr_count(mb_strtolower($json), mb_strtolower($name)), $visibility);
            self::assertSame($labels !== [], str_contains($json, '"people":'), $visibility);

            foreach (['solved', 'lent', 'ownerSolved'] as $column) {
                self::assertStringNotContainsString("\"{$column}\":", $json, 'A row of somebody else says nothing of it to the search.');
            }

            self::assertSame($viewer === self::ADMIN, str_contains($json, '"tiers":'));

            $ids = array_map(static fn (array $row): string => $row['rowKey'] ?? $row['puzzleId'], $data['rows']);
            $onThePage = CollectionListAnswers::rowsOf($page);

            // The other way round and not all of them, then one alone: a row leans on no other
            foreach ([array_slice(array_reverse($ids), 1), [$ids[0]]] as $asked) {
                $answer = $this->browser->request('GET', CollectionListAnswers::address($url) . '/rows?ids=' . implode(',', $asked));
                self::assertResponseIsSuccessful();
                CollectionListAnswers::assertNeverKept($this->browser);
                $brought = CollectionListAnswers::rowsOf($answer);
                self::assertSame($asked, array_keys($brought));

                foreach ($brought as $id => $row) {
                    self::assertSame($onThePage[$id] ?? null, $row, $id);
                }
            }
        }
    }

    /**
     * A visitor's page pays one statement for it, the one that tells how long the list is, and only while the switch is open to them
     */
    public function testOnlyWhoTheSwitchIsOpenForPaysForIt(): void
    {
        foreach (['solved', 'unsolved', 'wishlist'] as $list) {
            $this->fill($list, 10);
        }

        $statements = [];

        foreach (['nobody', 'everybody'] as $audience) {
            self::ensureKernelShutdown();
            $this->switchTo($audience);
            $this->browser = self::createClient();
            $this->browser->disableReboot();

            foreach (['solved', 'unsolved', 'wishlist'] as $list) {
                foreach ([self::OWNER, self::PLAYER, null] as $viewer) {
                    $this->signIn($viewer);
                    $this->browser->request('GET', self::pageOf($list));
                    $this->startCountingQueries($this->browser);
                    $this->browser->request('GET', self::pageOf($list));
                    self::assertResponseIsSuccessful();
                    $statements[$list . ($viewer ?? 'guest')][] = $this->queryCount($this->browser);
                }
            }
        }

        self::assertSame([0, 1, 1, 0, 1, 1, 0, 1, 1], array_values(array_map(static fn (array $counts): int => $counts[1] - $counts[0], $statements)));
    }

    /**
     * @param list<string> $addresses
     * @return array<string, array{string, bool}> what the viewer reads there, and whether it may be kept for somebody else
     */
    private function said(array $addresses, null|string $viewer): array
    {
        $this->signIn($viewer);
        $said = [];

        foreach ($addresses as $address) {
            $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful($address);
            $response = $this->browser->getResponse();
            // All but the second it was drawn in
            $said[$address] = [(string) preg_replace('~(name="msp-rendered-at" content=")\d+~', '$1', (string) $response->getContent()), $response->headers->hasCacheControlDirective('public') || $response->headers->hasCacheControlDirective('s-maxage')];
        }

        return $said;
    }

    /**
     * @param array<string, array{string, bool}> $said
     * @return list<string>
     */
    private static function keptForOthers(array $said): array
    {
        return array_keys(array_filter($said, static fn (array $answer): bool => $answer[1]));
    }

    private function switchTo(null|string $audience): void
    {
        // null = as the site is set up: admins
        if ($audience !== null) {
            $this->overrideFeatureFlagEnvValue('VISITOR_LISTS_WINDOW', $audience);
        }
    }

    private function signIn(null|string $playerId): void
    {
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    private static function pageOf(string $list): string
    {
        return ($list === 'wishlist' ? '/en/wish-list/' : "/en/{$list}-puzzles/") . self::OWNER;
    }

    /**
     * @return list<string>
     */
    private static function rowsOf(Crawler $page): array
    {
        return $page->filter('[data-puzzle-id][data-collection-filter-target="item"]')->each(static fn (Crawler $row): string => $row->attr('data-row-key') ?? (string) $row->attr('data-puzzle-id'));
    }

    /**
     * The owner's public list has exactly these many puzzles, all made up
     */
    private function fill(string $list, int $puzzles): void
    {
        $this->database->update('player', [($list === 'wishlist' ? 'wish_list' : $list . '_puzzles') . '_visibility' => 'public'], ['id' => self::OWNER]);

        if ($list === 'solved') {
            $this->database->executeStatement("DELETE FROM puzzle_solving_time WHERE player_id = :id OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:id AS UUID)))", ['id' => self::OWNER]);
        } elseif ($list === 'wishlist') {
            $this->database->delete('wish_list_item', ['player_id' => self::OWNER]);
        } else {
            $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :id', ['id' => self::OWNER]);
            $this->database->executeStatement('DELETE FROM lent_puzzle WHERE current_holder_player_id = :id OR owner_player_id = :id', ['id' => self::OWNER]);
        }

        $rows = match ($list) {
            'solved' => 'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) SELECT gen_uuid_v7(), :owner, made_up.id, 3600, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true FROM made_up',
            'wishlist' => 'INSERT INTO wish_list_item (id, player_id, puzzle_id, added_at) SELECT gen_uuid_v7(), :owner, made_up.id, ' . TestClock::SQL_NOW . ' FROM made_up',
            default => 'INSERT INTO collection_item (id, player_id, puzzle_id, collection_id, added_at) SELECT gen_uuid_v7(), :owner, made_up.id, NULL, ' . TestClock::SQL_NOW . ' FROM made_up',
        };
        $this->database->executeStatement(
            "WITH made_up AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null, 'name', 'Made up ' || (:count - number)))).* FROM puzzle p, generate_series(1, :count) number WHERE p.id = :source RETURNING id) {$rows}",
            ['source' => PuzzleFixture::PUZZLE_500_01, 'count' => $puzzles, 'owner' => self::OWNER],
        );
    }

    private function solve(string $puzzleId, string $player, int $seconds): void
    {
        $this->database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (gen_uuid_v7(), :player, :puzzle, :seconds, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true)',
            ['player' => $player, 'puzzle' => $puzzleId, 'seconds' => $seconds],
        );
    }

    /**
     * @param array<string, string> $between
     */
    private function lend(string $puzzleId, array $between): void
    {
        $this->database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'puzzle_id' => $puzzleId, 'lent_at' => '2026-01-01 12:00:00', ...$between]);
    }
}
