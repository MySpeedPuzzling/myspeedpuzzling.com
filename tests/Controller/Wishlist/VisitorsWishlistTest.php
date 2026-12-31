<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Wishlist;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\ListWindow;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What somebody else's wishlist tells whoever opens it: page, data, rows and paper the same, and nothing that is its owner's business
 * (docs/design-system/long-lists.md "Somebody else's wishlist"). Who gets a part of the rows: VisitorListsWindowTest.
 */
final class VisitorsWishlistTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use BorrowSeeding;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    // A member too: reads difficulty and their own estimates
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string PAGE = '/en/wish-list/' . self::OWNER;

    // Said for the other lists' filters and orders; this page has none of them and its cards say nothing of it. The organizations are not
    // even in the data: the script makes a 0 of it
    private const array ONLY_IN_THE_DATA = ['name', 'brand', 'ean', 'comment', 'organizations'];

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

    #[TestWith([null], 'a guest')]
    #[TestWith([self::PLAYER], 'a player')]
    #[TestWith([self::ADMIN], 'a member')]
    public function testTheAnswersSayWhatThePageSaysToTheSameViewer(null|string $viewer): void
    {
        $this->overrideFeatureFlagEnvValue('VISITOR_LISTS_WINDOW', 'nobody');
        [$offered, $solved] = $this->fill(5);
        $this->database->update('player', ['country' => 'cz'], ['id' => self::PLAYER]);
        $this->database->update('player', ['country' => 'us'], ['id' => self::ADMIN]);
        $this->seedListing($this->seedPlayer('Zoë Seller'), $offered, shipsTo: ['cz']);
        $this->seedListing($this->seedPlayer('Ota Seller'), $offered, shipsTo: ['de']);
        $this->database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (gen_uuid_v7(), :player, :puzzle, 7201, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', true)',
            ['player' => self::PLAYER, 'puzzle' => $solved],
        );
        $this->signIn($viewer);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $rows = $page->filter('#wishlist-list-container [data-puzzle-id]')->each(static fn (Crawler $card): array => CollectionListAnswers::sorted(array_diff_key(CollectionListAnswers::dataset($card), ['collectionFilterTarget' => true])));
        self::assertCount(5, $rows);

        $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . '/data.json');
        self::assertResponseIsSuccessful();
        CollectionListAnswers::assertNeverKept($this->browser);
        $json = (string) $this->browser->getResponse()->getContent();
        $data = CollectionListAnswers::unpacked($json);
        self::assertSame($rows, array_map(static fn (array $row): array => CollectionListAnswers::sorted(array_diff_key($row, array_flip(self::ONLY_IN_THE_DATA))), $data['rows']));
        $rowOf = array_column($data['rows'], null, 'puzzleId');
        self::assertSame(['2', $viewer === self::PLAYER ? '1' : '0'], [$rowOf[$offered]['offers'] ?? null, $rowOf[$offered]['shipsToMe'] ?? null]);
        self::assertSame($viewer === self::ADMIN, str_contains($json, '"tiers":'));

        // The other way round and not all of them, then one alone: a row leans on no other
        $ids = array_column($data['rows'], 'puzzleId');
        $onThePage = CollectionListAnswers::rowsOf($page);

        foreach ([array_slice(array_reverse($ids), 1), [$ids[0]]] as $asked) {
            $answer = $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . '/rows?ids=' . implode(',', $asked));
            self::assertResponseIsSuccessful();
            CollectionListAnswers::assertNeverKept($this->browser);
            $brought = CollectionListAnswers::rowsOf($answer);
            self::assertSame($asked, array_keys($brought));

            foreach ($brought as $id => $row) {
                self::assertSame($onThePage[$id] ?? null, $row, $id);
            }
        }

        $paper = $this->browser->request('GET', (string) CollectionListAnswers::printAddress(self::PAGE));
        self::assertSame($ids, $paper->filter('li[data-puzzle-id]')->extract(['data-puzzle-id']));
        self::assertSame(self::PAGE, $paper->filter('.controls a')->attr('href'));
        $chosen = [$ids[3], $ids[0]];
        self::assertSame($chosen, $this->browser->request('POST', (string) CollectionListAnswers::printAddress(self::PAGE), ['puzzles' => implode(',', [...$chosen, PuzzleFixture::PUZZLE_4000])])->filter('li[data-puzzle-id]')->extract(['data-puzzle-id']), 'Only what is on the list');
    }

    /**
     * Who could lend a wish and who was asked for it, whom the owner lent to, borrowed from or reserved an offer for, their note and their
     * own field on the same puzzle: there for the owner, for nobody else - also with every list of the owner's open to all
     */
    public function testNothingOfTheOwnersBusinessIsTold(): void
    {
        [$atHome, $atTheClub, $asked, $lent, $borrowed] = $this->fill(5);
        $this->database->update('player', ['lend_borrow_list_visibility' => 'public', 'puzzle_collection_visibility' => 'public'], ['id' => self::OWNER]);
        $now = TestClock::sqlParameter();

        $lender = $this->seedPlayer('Quilla Couldlend');
        $askedPerson = $this->seedPlayer('Quentin Wasasked');

        foreach ([[$lender, $atHome], [$askedPerson, $asked]] as [$favorite, $puzzle]) {
            $this->seedFavorite(self::OWNER, $favorite);
            $this->seedCollectionVisibility($favorite, true);
            $this->seedOwned($favorite, $puzzle);
        }

        $request = Uuid::uuid7()->toString();
        $this->database->insert('borrow_request', ['id' => $request, 'send_id' => Uuid::uuid7()->toString(), 'asker_id' => self::OWNER, 'owner_id' => $askedPerson, 'created_at' => $now, 'expires_at' => TestClock::now()->modify('+30 days')->format('Y-m-d H:i:s')]);
        $this->database->insert('borrow_request_item', ['id' => Uuid::uuid7()->toString(), 'request_id' => $request, 'asker_id' => self::OWNER, 'owner_id' => $askedPerson, 'puzzle_id' => $asked, 'status' => 'waiting']);
        $this->seedOwned($lender, $atTheClub, $this->seedOrganizationShelf(OrganizationFixture::ORGANIZATION_RIVERBEND, $lender, 'public', true));
        // Its team has nothing to ask for: somebody else has made it
        $this->database->update('organization', ['added_by_player_id' => $lender], ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $this->seedFollowed(self::OWNER, OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'owner_player_id' => self::OWNER, 'current_holder_player_id' => $this->seedPlayer('Quincy Hasit'), 'puzzle_id' => $lent, 'lent_at' => $now, 'notes' => 'Quokka loan']);
        $this->database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'current_holder_player_id' => self::OWNER, 'owner_player_id' => $this->seedPlayer('Quade Lentit'), 'puzzle_id' => $borrowed, 'lent_at' => $now]);

        $item = Uuid::uuid7()->toString();
        $this->database->insert('collection_item', ['id' => $item, 'player_id' => self::OWNER, 'puzzle_id' => $lent, 'added_at' => $now, 'comment' => 'Quagga note']);
        $fields = new CustomFieldsScenario(self::getContainer());
        $fields->setItemValues($item, self::OWNER, [$fields->field(self::OWNER, 'Quail shelf', forResults: false, forCollectionItems: true) => 'Quetzal value']);
        $this->database->update('sell_swap_list_item', ['reserved_for_name' => 'Quinn Reserved'], ['id' => $this->seedListing(self::OWNER, $borrowed, reserved: true)]);

        $secrets = ['Quilla', 'Quentin', 'Riverbend', 'Quincy', 'Quade', 'Quokka', 'Quagga', 'Quail', 'Quetzal', 'Quinn', $lender, $askedPerson, $request];
        $ids = [$atHome, $atTheClub, $asked, $lent, $borrowed];
        $this->signIn(self::OWNER);
        $this->browser->request('GET', self::PAGE);
        $own = $this->browser->getResponse()->getContent() . CollectionListAnswers::everything($this->browser, self::PAGE, $ids);

        foreach (['Quilla', 'Quentin', 'Riverbend', 'Quincy', 'Quade'] as $name) {
            self::assertStringContainsStringIgnoringCase($name, $own, 'No canary: its owner does not read it either.');
        }

        foreach ([null, self::PLAYER, self::ADMIN] as $viewer) {
            $this->signIn($viewer);
            $page = $this->browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            $list = $page->filter('[data-controller~="collection-filter"]')->outerHtml();
            $answers = CollectionListAnswers::everything($this->browser, self::PAGE, $ids);
            self::assertSame(5, substr_count($answers, '<li data-puzzle-id='), 'No canary: the wishes are not there.');

            foreach ($secrets as $secret) {
                self::assertStringNotContainsStringIgnoringCase($secret, $list . $answers, "{$secret} for " . ($viewer ?? 'a guest'));
            }

            // Not as a number, and not by saying that there is such a thing
            $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . '/data.json');
            /** @var array<string, mixed> $data */
            $data = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(array_fill(0, 5, [0, 0, 0]), $data['wishes']);
            self::assertSame([], array_intersect(['people', 'lent', 'solved', 'ownerSolved', 'comments'], array_keys(array_filter($data, static fn (mixed $column): bool => $column !== []))));
            self::assertCount(0, $page->filter('[data-people], [data-organizations], [data-filter-part="favorites"], [data-filter-part="organizations"], [data-testid="ask-to-borrow"], [data-collection-selection-target]'));
        }
    }

    /**
     * A wish still hidden is left out before anything is counted: the number above the list, those beside the filters, and whether the
     * list is a big one at all
     */
    public function testAHiddenWishIsInNoNumber(): void
    {
        foreach (['VISITOR_LISTS_WINDOW', 'WISHLIST_WINDOW'] as $switch) {
            $this->overrideFeatureFlagEnvValue($switch, 'everybody');
        }

        $ids = $this->fill(ListWindow::FROM + 1);
        [$secret, $shown] = $ids;
        $seller = $this->seedPlayer('Zoë Seller');
        $this->seedListing($seller, $secret);
        $this->seedListing($seller, $shown);
        $this->database->update('puzzle', ['hide_until' => '2099-01-01 00:00:00', 'name' => 'Numbat Lighthouse'], ['id' => $secret]);
        $offers = '.filter-bar > [data-filter-pill="offers"] .filter-pill-n';

        foreach ([null, self::PLAYER] as $viewer) {
            $this->signIn($viewer);
            $page = $this->browser->request('GET', self::PAGE);
            self::assertCount(50, self::rowsOf($page));
            self::assertSame('300 puzzles', $page->filter('#wishlist-count')->text());
            self::assertStringContainsString('300', $page->filter('[data-collection-filter-target="visibleCount"]')->text());
            self::assertSame('1', $page->filter($offers)->first()->text());
            $told = $this->browser->getResponse()->getContent() . CollectionListAnswers::everything($this->browser, self::PAGE, [$secret, $shown]);

            foreach (['Numbat', $secret, '301 puzzles', '>301<', '"rows":301'] as $word) {
                self::assertFalse(stripos($told, $word), $word);
            }

            // Asked for by its id it answers as a puzzle that is not on the list
            $answered = [];

            foreach ([$secret, PuzzleFixture::PUZZLE_4000] as $asked) {
                $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . "/rows?ids={$asked}");
                $response = $this->browser->getResponse();
                $answered[] = [$response->getStatusCode(), $response->headers->get('Cache-Control'), $response->headers->get('X-Robots-Tag'), $response->getContent()];
            }

            self::assertSame($answered[1], $answered[0]);

            $print = (string) CollectionListAnswers::printAddress(self::PAGE);
            $paper = $this->browser->request('POST', $print, ['puzzles' => "{$secret},{$shown}"]);
            self::assertSame([$shown], $paper->filter('li[data-puzzle-id]')->extract(['data-puzzle-id']));
            self::assertStringNotContainsString('301', $paper->filter('[data-testid="collection-print-count"]')->text());
        }

        $this->signIn(self::OWNER);
        self::assertSame('301 puzzles', $this->browser->request('GET', self::PAGE)->filter('#wishlist-count')->text(), 'No canary: its owner has them all.');

        // One less, and 299 of 300 may be seen: every row is in the page
        $this->database->delete('wish_list_item', ['player_id' => self::OWNER, 'puzzle_id' => $ids[300]]);
        $this->signIn(null);
        self::assertCount(299, self::rowsOf($this->browser->request('GET', self::PAGE)));
        $this->signIn(self::OWNER);
        self::assertCount(50, self::rowsOf($this->browser->request('GET', self::PAGE)));
    }

    /**
     * The page, its data, its rows and its paper agree on who may open the list, and none of them tells more than the page: a list that is
     * private and a player who is not there get the same empty answer
     */
    public function testAClosedListIsClosedEverywhere(): void
    {
        $ids = $this->fill(3);
        $nobody = '/en/wish-list/' . Uuid::uuid7()->toString();

        foreach (['private list' => true, 'private list of a private player' => true, 'a private player with a public list' => false] as $what => $closed) {
            $this->database->executeStatement(
                'UPDATE player SET wish_list_visibility = :visibility, is_private = :private WHERE id = :id',
                ['visibility' => $closed ? 'private' : 'public', 'private' => $what === 'private list' ? 'false' : 'true', 'id' => self::OWNER],
            );
            $name = $this->database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => self::OWNER]);
            self::assertIsString($name);

            foreach ([null, self::PLAYER, self::ADMIN] as $viewer) {
                $this->signIn($viewer);
                $page = $this->browser->request('GET', self::PAGE);
                self::assertResponseIsSuccessful();
                self::assertCount($closed ? 1 : 0, $page->filter('[data-testid="private-list"]'), $what);
                self::assertCount($closed ? 0 : 3, self::rowsOf($page), $what);
                $answers = CollectionListAnswers::everything($this->browser, self::PAGE, $ids);
                self::assertSame($closed, $answers === '', $what);
                self::assertStringNotContainsString($name, $answers);

                if ($closed) {
                    self::assertSame($this->refusals($nobody, $ids), $this->refusals(self::PAGE, $ids), $what);
                }
            }

            $this->signIn(self::OWNER);
            self::assertStringContainsString($ids[0], CollectionListAnswers::everything($this->browser, self::PAGE, $ids), 'Its owner opens it always.');
        }
    }

    /**
     * Whom the viewer blocked is not there for them, as a player who does not exist. Who is blocked by the owner reads what anybody reads:
     * nothing may tell them
     */
    public function testABlockIsToldToNobody(): void
    {
        $ids = $this->fill(3);
        $nobody = '/en/wish-list/' . Uuid::uuid7()->toString();
        $said = [];

        foreach (['before', 'after'] as $when) {
            $this->signIn(self::PLAYER);
            $this->browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();
            $said[$when] = $this->browser->getCrawler()->filter('#wishlist-list-container')->outerHtml() . CollectionListAnswers::everything($this->browser, self::PAGE, $ids);
            self::assertStringContainsString($ids[0], $said[$when]);

            if ($when === 'before') {
                $this->seedBlock(self::OWNER, self::PLAYER);
            }
        }

        self::assertSame(self::withoutTokens($said['before']), self::withoutTokens($said['after']), 'The blocked player reads what they read before.');

        $this->seedBlock(self::ADMIN, self::OWNER);

        foreach (['public', 'private'] as $visibility) {
            $this->database->update('player', ['wish_list_visibility' => $visibility], ['id' => self::OWNER]);
            $this->signIn(self::ADMIN);
            $answers = [];

            foreach ([$nobody, self::PAGE] as $page) {
                $this->browser->request('GET', $page);
                $answers[] = [$this->browser->getResponse()->getStatusCode(), $this->browser->getResponse()->headers->get('Location'), $this->refusals($page, $ids)];
            }

            self::assertSame($answers[0], $answers[1], $visibility);
            self::assertSame(302, $answers[0][0]);
        }
    }

    /**
     * @param list<string> $ids
     * @return list<array{int, string}> of data, rows and paper; the paper's refusal is the site's own page, so only what kind it is
     */
    private function refusals(string $page, array $ids): array
    {
        self::assertSame('', CollectionListAnswers::everything($this->browser, $page, $ids));
        $refusals = [];

        // Also with a question that is wrong: nobody learns from the answer that there is a list to ask
        foreach (['/data.json', '/rows?ids=' . $ids[0], '/rows?ids=abc'] as $answer) {
            $this->browser->request('GET', CollectionListAnswers::address($page) . $answer);
            $refusals[] = [$this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent()];
        }

        $this->browser->request('POST', (string) CollectionListAnswers::printAddress($page), ['puzzles' => $ids[0]]);
        $refusals[] = [$this->browser->getResponse()->getStatusCode(), $this->browser->getCrawler()->filter('h1')->text('')];
        self::assertSame([404, 404, 404, 404], array_column($refusals, 0));

        return $refusals;
    }

    private static function withoutTokens(string $html): string
    {
        return (string) preg_replace('~name="_token" value="[^"]*"~', '', $html);
    }

    private function signIn(null|string $playerId): void
    {
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    /**
     * @return list<string>
     */
    private static function rowsOf(Crawler $page): array
    {
        return $page->filter('#wishlist-list-container [data-puzzle-id][data-collection-filter-target="item"]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }

    /**
     * The owner's public wishlist has exactly these many puzzles, all made up
     *
     * @return list<string> their ids, in the order of the list
     */
    private function fill(int $puzzles): array
    {
        $this->database->update('player', ['wish_list_visibility' => 'public'], ['id' => self::OWNER]);
        $this->database->delete('wish_list_item', ['player_id' => self::OWNER]);
        $this->database->executeStatement(
            "WITH made_up AS (INSERT INTO puzzle SELECT (json_populate_record(p, json_build_object('id', gen_uuid_v7(), 'ean', null, 'identification_number', null, 'name', 'Made up ' || (:count - number)))).* FROM puzzle p, generate_series(1, :count) number WHERE p.id = :source RETURNING id)
             INSERT INTO wish_list_item (id, player_id, puzzle_id, added_at) SELECT gen_uuid_v7(), :owner, made_up.id, " . TestClock::SQL_NOW . ' FROM made_up',
            ['source' => PuzzleFixture::PUZZLE_500_01, 'count' => $puzzles, 'owner' => self::OWNER],
        );
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT puzzle_id FROM wish_list_item WHERE player_id = :id ORDER BY added_at DESC, id DESC', ['id' => self::OWNER]);

        return $ids;
    }
}
