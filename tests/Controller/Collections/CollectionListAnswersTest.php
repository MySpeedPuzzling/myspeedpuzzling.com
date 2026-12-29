<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\CollectionListRowsController;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What a collection's page fetches (docs/design-system/long-lists.md) says exactly what the page says, to every kind of viewer:
 * the data, unpacked as the browser does it, is the data attributes of the page's cards - value for value, nothing more - and a
 * row asked for later is the page's row, with its box and the list behind its ⋯.
 *
 * Cast: OWNER (a member) has a list of everything there is to say; MEMBER and VISITOR (no membership) look at it.
 */
final class CollectionListAnswersTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string VISITOR = PlayerFixture::PLAYER_REGULAR;
    private const string LIST = CollectionFixture::COLLECTION_PUBLIC;
    private const string PAGE = '/en/collection/' . self::LIST;
    private const string MAIN_PAGE = '/en/puzzle-collection/' . self::OWNER;
    // Said on the card for other scripts, read by no filter, search or order
    private const array NOT_IN_THE_DATA = ['collectionFilterTarget', 'added', 'copies', 'myFastestSeconds', 'predictedSeconds'];

    private KernelBrowser $browser;
    private Connection $database;
    private null|string $viewer = null;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->seed();
    }

    public function testEverybodyGetsWhatTheirPageSays(): void
    {
        $said = [];

        foreach (['owner' => self::OWNER, 'member' => self::MEMBER, 'visitor' => self::VISITOR, 'guest' => null] as $who => $viewer) {
            $this->signIn($viewer);

            foreach ([self::PAGE, self::MAIN_PAGE] as $url) {
                $said[$who] = $this->assertSaysWhatThePageSays($url, $who);
            }
        }

        foreach ($said as $who => $names) {
            self::assertSame($who === 'owner' ? ['comment', 'people'] : [], array_values(array_intersect(['comment', 'people'], $names)), $who);
        }

        // The controls: the list has something of everything, and says it only to whom it is meant for
        self::assertSame(['solved', 'lent', 'difficultyTier', 'difficultyScore'], array_values(array_intersect(['solved', 'lent', 'ownerSolved', 'difficultyTier', 'difficultyScore'], $said['owner'])));
        self::assertSame(['solved', 'ownerSolved'], array_values(array_intersect(['solved', 'lent', 'ownerSolved', 'difficultyTier'], $said['visitor'])));
        self::assertSame(['ownerSolved'], array_values(array_intersect(['solved', 'lent', 'ownerSolved', 'difficultyTier'], $said['guest'])));
    }

    public function testTheOwnersSearchFindsTheirCommentsAndWhoHasAPuzzle(): void
    {
        $this->database->executeStatement("DELETE FROM lent_puzzle WHERE owner_player_id = :owner AND current_holder_name IS DISTINCT FROM 'Somebody'", ['owner' => self::OWNER]);
        $this->database->insert('lent_puzzle', [
            'id' => Uuid::uuid7()->toString(), 'current_holder_player_id' => self::OWNER, 'owner_name' => 'Zoë Lender', 'puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'lent_at' => '2026-01-01 12:00:00',
        ]);
        $this->database->executeStatement("UPDATE collection_item SET comment = E'Přední polička\\nin Ødense' WHERE collection_id = :list AND puzzle_id = :puzzle", ['list' => self::LIST, 'puzzle' => PuzzleFixture::PUZZLE_500_03]);

        $said = function (string $viewer): array {
            $this->signIn($viewer);
            $this->assertSaysWhatThePageSays(self::PAGE, $viewer);
            $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . '/data.json');

            return array_map(static fn (array $row): string => ($row['comment'] ?? '-') . '|' . ($row['people'] ?? '-'), array_column($this->unpacked((string) $this->browser->getResponse()->getContent())['rows'], null, 'puzzleId'));
        };

        $owners = $said(self::OWNER);
        self::assertSame("predni policka in odense\n|", $owners[PuzzleFixture::PUZZLE_500_03] ?? null, 'Folded like what somebody types, one line.');
        self::assertSame("|zoe lender\n", $owners[PuzzleFixture::PUZZLE_500_04] ?? null);
        self::assertStringEndsWith("|somebody\n", $owners[PuzzleFixture::PUZZLE_500_05] ?? '');
        self::assertSame(['-|-'], array_values(array_unique($said(self::VISITOR))));

        // Only the rows that have one say it
        $this->signIn(self::OWNER);
        $this->browser->request('GET', CollectionListAnswers::address(self::PAGE) . '/data.json');
        /** @var array{ids: list<string>, comments: array<string>, people: array<string>} $data */
        $data = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(9, $data['ids']);
        self::assertCount(5, $data['comments']);
        self::assertCount(2, $data['people']);
    }

    public function testAChosenViewerWithTheirOwnTimesOnTheRows(): void
    {
        $this->database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::LIST]);
        $this->database->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at, level) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ", 'manage')",
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => self::LIST, 'viewer' => self::MEMBER],
        );
        $this->database->executeStatement('UPDATE collection_item SET added_by_someone_else = true WHERE collection_id = :id', ['id' => self::LIST]);
        $this->database->executeStatement("UPDATE player SET collection_display_mode = 'times_predictions' WHERE id = :id", ['id' => self::MEMBER]);
        $this->signIn(self::MEMBER);

        $this->assertSaysWhatThePageSays(self::PAGE, 'chosen viewer');
        $page = $this->browser->request('GET', self::PAGE);
        self::assertGreaterThan(0, $page->filter('.collection-my-times-solved')->count(), 'No control: no time of their own on the rows');
        self::assertGreaterThan(0, $page->filter('[data-testid="shared-collection-remove"]')->count());

        foreach ([self::VISITOR, null] as $viewer) {
            $this->signIn($viewer);
            self::assertSame('', CollectionListAnswers::everything($this->browser, self::PAGE, [PuzzleFixture::PUZZLE_500_01]));
        }
    }

    #[DataProvider('provideTypes')]
    public function testAListOfEveryType(CollectionType $type): void
    {
        $this->database->executeStatement('UPDATE collection SET type = :type WHERE id = :id', ['type' => $type->value, 'id' => self::LIST]);
        $this->signIn(self::OWNER);

        $said = $this->assertSaysWhatThePageSays(self::PAGE, $type->value);
        self::assertSame($type === CollectionType::Wishlist, in_array('offers', $said, true));

        $this->signIn(self::VISITOR);
        self::assertNotContains('offers', $this->assertSaysWhatThePageSays(self::PAGE, $type->value . ', visitor'));
    }

    /**
     * @return iterable<string, array{CollectionType}>
     */
    public static function provideTypes(): iterable
    {
        foreach (CollectionType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    public function testAClubsCollectionForItsTeamALibrarianAMemberAndAGuest(): void
    {
        $this->database->executeStatement('UPDATE collection SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::LIST]);
        $this->database->executeStatement(
            "INSERT INTO lent_puzzle (id, lent_at, puzzle_id, organization_id, current_holder_name, notes) VALUES (:id, TIMESTAMP '2019-03-07 12:00', :puzzle, :org, 'Wombat Borrower', 'Zebra-striped note')",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'org' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );
        $this->database->executeStatement(
            'INSERT INTO collection_librarian (id, collection_id, player_id, added_at) VALUES (:id, :collection, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'collection' => self::LIST, 'player' => self::VISITOR],
        );

        // MEMBER is a maintainer of the club, VISITOR looks after this one collection
        foreach (['holder' => self::OWNER, 'team' => self::MEMBER, 'librarian' => self::VISITOR, 'asks' => PlayerFixture::PLAYER_ADMIN, 'guest' => null] as $who => $viewer) {
            $this->signIn($viewer);
            $said = $this->assertSaysWhatThePageSays(self::PAGE, $who);
            self::assertSame($viewer !== null, in_array('lent', $said, true), $who);
            self::assertNotContains('ownerSolved', $said, 'It would name the holder');
            self::assertSame([], array_intersect(['comment', 'people'], $said), "{$who}: a club's collection is nobody's own.");
        }
    }

    public function testAListNobodyEverSolvedAnythingOf(): void
    {
        $this->database->executeStatement('DELETE FROM collection_item WHERE collection_id = :list AND puzzle_id IN (SELECT puzzle_id FROM puzzle_solving_time)', ['list' => self::LIST]);
        $this->database->executeStatement("UPDATE collection SET type = 'practice' WHERE id = :id", ['id' => self::LIST]);

        foreach ([self::OWNER, self::VISITOR, null] as $viewer) {
            $this->signIn($viewer);
            $this->assertSaysWhatThePageSays(self::PAGE, $viewer ?? 'guest', atLeast: 1);
        }
    }

    public function testOnlyWhatIsOnTheListAndNotTooMuchAtOnce(): void
    {
        $this->signIn(self::OWNER);
        $address = CollectionListAnswers::address(self::PAGE) . '/rows?ids=';
        $rowsOf = fn (string $ids): array => $this->browser->request('GET', $address . $ids)->filter('[data-puzzle-id]')->each(static fn (Crawler $row): null|string => $row->attr('data-puzzle-id'));
        $this->database->executeStatement('DELETE FROM collection_item WHERE collection_id = :list AND puzzle_id = :puzzle', ['list' => self::LIST, 'puzzle' => PuzzleFixture::PUZZLE_500_03]);

        // In the order asked, each once, whatever its writing; one of another list and one of nobody left out
        self::assertSame(
            [PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01],
            $rowsOf(implode(',', [strtoupper(PuzzleFixture::PUZZLE_500_02), PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, Uuid::uuid7()->toString()])),
        );
        self::assertResponseIsSuccessful();
        self::assertSame([], $rowsOf(PuzzleFixture::PUZZLE_500_03));
        self::assertResponseIsSuccessful();

        $many = static fn (int $count): string => implode(',', array_map(static fn (): string => Uuid::uuid7()->toString(), range(1, $count)));
        $rowsOf($many(CollectionListRowsController::MOST_AT_ONCE));
        self::assertResponseIsSuccessful();

        foreach (['', 'abc', PuzzleFixture::PUZZLE_500_01 . ',', $many(CollectionListRowsController::MOST_AT_ONCE + 1), PuzzleFixture::PUZZLE_500_01 . '&boxes=1', PuzzleFixture::PUZZLE_500_01 . '&boxes[]=1'] as $wrong) {
            $rowsOf($wrong);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('', $this->browser->getResponse()->getContent());
            CollectionListAnswers::assertNeverKept($this->browser);
        }
    }

    public function testEveryRefusalIsTheSameNothing(): void
    {
        $this->signIn(self::VISITOR);
        $this->database->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::LIST]);
        $nobodys = Uuid::uuid7()->toString();

        foreach ([self::PAGE, '/en/collection/' . $nobodys, '/en/collection/what', '/en/puzzle-collection/' . $nobodys, '/en/puzzle-collection/what'] as $url) {
            self::assertSame('', CollectionListAnswers::everything($this->browser, $url, [PuzzleFixture::PUZZLE_500_01]), $url);
        }

        // Nothing waits for the next page either
        self::assertCount(0, $this->browser->request('GET', self::MAIN_PAGE)->filter('.alert-warning'));
    }

    /**
     * @return list<string> what the data says of each row
     */
    private function assertSaysWhatThePageSays(string $url, string $who, int $atLeast = 6): array
    {
        $page = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful("{$who}: {$url}");
        $cards = $page->filter('#collection-list-container [data-puzzle-id]');
        self::assertGreaterThanOrEqual($atLeast, $cards->count(), "No control: {$who} sees no list at {$url}");
        $boxes = $page->filter('.collection-box');

        $this->browser->request('GET', CollectionListAnswers::address($url) . '/data.json');
        self::assertResponseIsSuccessful("{$who}: {$url}");
        CollectionListAnswers::assertNeverKept($this->browser);
        $json = (string) $this->browser->getResponse()->getContent();
        $data = $this->unpacked($json);

        $rows = $cards->each(static fn (Crawler $card): array => self::sorted(array_diff_key(self::dataset($card), array_flip(self::NOT_IN_THE_DATA))));

        // The comments, and who has a puzzle: for the owner's own search, for nobody else's - also where their rows show them
        foreach ($this->viewer === self::OWNER ? [] : ['shelf', 'Somebody', 'Wombat', 'Lender'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $json, $who);
            self::assertStringNotContainsStringIgnoringCase($word, json_encode($rows, JSON_THROW_ON_ERROR), $who);
        }

        self::assertStringNotContainsString(self::OWNER, $json, $who);
        self::assertSame($rows, array_map(self::sorted(...), $data['rows']), "{$who}: {$url}");
        self::assertSame($boxes->each(static fn (Crawler $box): array => [$box->attr('data-name'), $box->attr('data-search'), $box->attr('data-box-puzzles')]), array_map(
            static fn (array $box): array => [$box['name'], $box['search'], json_encode($box['puzzles'], JSON_THROW_ON_ERROR)],
            $data['boxes'],
        ));

        $this->assertRowsAreThePages($page, $url, array_column($data['rows'], 'puzzleId'), array_column($data['boxes'], 'id'), $who);

        return array_keys($rows[0]);
    }

    /**
     * @param list<string> $ids
     * @param list<string> $boxIds
     */
    private function assertRowsAreThePages(Crawler $page, string $url, array $ids, array $boxIds, string $who): void
    {
        // The other way round and not all of them, then one alone: a row leans neither on the one before it nor on what others have
        if (count($ids) > 1) {
            $this->assertTheseRowsAreThePages($page, $url, array_slice(array_reverse($ids), 1), $boxIds, $who);
        }

        foreach (array_unique([array_first($ids), array_last($ids)]) as $alone) {
            $this->assertTheseRowsAreThePages($page, $url, [(string) $alone], [], $who);
        }
    }

    /**
     * @param list<string> $asked
     * @param list<string> $boxIds
     */
    private function assertTheseRowsAreThePages(Crawler $page, string $url, array $asked, array $boxIds, string $who): void
    {
        $answer = $this->browser->request('GET', CollectionListAnswers::address($url) . '/rows?ids=' . implode(',', $asked) . '&boxes=' . implode(',', $boxIds));
        self::assertResponseIsSuccessful("{$who}: {$url}");
        CollectionListAnswers::assertNeverKept($this->browser);
        self::assertSame($asked, $answer->filter('[data-puzzle-id]')->each(static fn (Crawler $row): null|string => $row->attr('data-puzzle-id')));

        $onThePage = self::rowsOf($page->filter('ul[data-lines]')->count() > 0 ? RowMenus::opened($page) : $page);
        $brought = self::rowsOf($answer->filter('ul[data-lines]')->count() > 0 ? RowMenus::opened($answer) : $answer);

        self::assertCount(count($asked) + count($boxIds), $brought);

        foreach ($brought as $id => $row) {
            self::assertSame($onThePage[$id] ?? null, $row, "{$who}: {$url}, {$id}");
        }
    }

    /**
     * @return array<string, string> by the row's id
     */
    private static function rowsOf(Crawler $page): array
    {
        $rows = [];

        $page->filter('[data-puzzle-id][data-collection-filter-target], .collection-box')->each(static function (Crawler $row) use (&$rows): void {
            // The numbers count the lines of their own answer; opened they are the same lines. A form's token is written anew each time
            $rows[$row->attr('data-puzzle-id') ?? (string) $row->attr('data-box-puzzles')] = (string) preg_replace(['~ data-lines="[^"]*"~', '~(name="_token" value=")[^"]*~'], ['', '$1'], $row->outerHtml());
        });

        return $rows;
    }

    /**
     * As `element.dataset` gives them
     *
     * @return array<string, string>
     */
    private static function dataset(Crawler $element): array
    {
        $dataset = [];

        foreach ($element->getNode(0)->attributes ?? [] as $attribute) {
            if (str_starts_with($attribute->nodeName, 'data-')) {
                $dataset[lcfirst(str_replace('-', '', ucwords(substr($attribute->nodeName, 5), '-')))] = (string) $attribute->nodeValue;
            }
        }

        return $dataset;
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    private static function sorted(array $row): array
    {
        self::assertIsString($row['artists']);
        // JSON of two languages: the same list, other escapes
        $row['artists'] = json_decode($row['artists'], true, flags: JSON_THROW_ON_ERROR);
        ksort($row);

        return $row;
    }

    /**
     * @return array{rows: list<array<string, string>>, boxes: list<array{id: string, name: string, search: string, puzzles: list<string>}>}
     */
    private function unpacked(string $json): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../../list-rows-data-harness.mjs']);
        $process->setInput('[' . $json . ']');
        $process->mustRun();

        /** @var array{0: array{rows: list<array<string, string>>, boxes: list<array{id: string, name: string, search: string, puzzles: list<string>}>}} $unpacked */
        $unpacked = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $unpacked[0];
    }

    private function signIn(null|string $playerId): void
    {
        $this->viewer = $playerId;
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    private function seed(): void
    {
        $database = $this->database;
        $database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public', solved_puzzles_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
        $database->executeStatement('DELETE FROM collection_item WHERE player_id = :id', ['id' => self::OWNER]);

        $puzzles = [
            PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05,
            PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_300,
        ];

        foreach ($puzzles as $number => $puzzle) {
            foreach ([self::LIST, null] as $collection) {
                $database->insert('collection_item', [
                    'id' => Uuid::uuid7()->toString(), 'player_id' => self::OWNER, 'collection_id' => $collection, 'puzzle_id' => $puzzle,
                    // Three at the same moment: the order then hangs on the item
                    'added_at' => '2026-01-0' . (1 + intdiv($number, 3)) . ' 12:00:00', 'copies' => 1 + $number % 2,
                    'comment' => $number % 2 === 0 ? 'On the "blue" shelf <' . $number . '>' : null,
                ]);
            }
        }

        // Names and codes that are hard to carry: quotes, letters of other alphabets, a brand with an &, none at all
        $database->executeStatement(
            "UPDATE puzzle SET name = :name, alternative_names = :others, search_names = :names, ean = '4005556123456,8590878212345', search_codes = E'c:4005556123456\nc:8590878212345\n' WHERE id = :id",
            ['id' => $puzzles[0], 'name' => 'Příběh "Žluťoučký" <b>&amp;</b> \\ パズル', 'others' => '[]', 'names' => "pribeh \"zlutoucky\" <b>&amp;</b> \\ ハスル\nanother name\n"],
        );
        $database->executeStatement('UPDATE puzzle SET manufacturer_id = NULL, search_names = NULL, search_codes = NULL, ean = NULL WHERE id = :id', ['id' => $puzzles[1]]);
        $database->executeStatement('UPDATE manufacturer SET name = :name WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)', ['name' => 'Bits & "Pièces"', 'id' => $puzzles[2]]);

        $database->insert('puzzle_artist', ['puzzle_id' => $puzzles[0], 'artist_id' => ArtistFixture::ARTIST_ONDREJ, 'position' => 0]);
        $database->insert('puzzle_artist', ['puzzle_id' => $puzzles[0], 'artist_id' => ArtistFixture::ARTIST_MILO, 'position' => 1]);
        $database->insert('puzzle_artist', ['puzzle_id' => $puzzles[3], 'artist_id' => ArtistFixture::ARTIST_MILO, 'position' => 0]);

        $database->insert('lent_puzzle', ['id' => Uuid::uuid7()->toString(), 'owner_player_id' => self::OWNER, 'current_holder_name' => 'Somebody', 'puzzle_id' => $puzzles[4], 'lent_at' => '2026-01-01 12:00:00']);

        foreach ([[self::OWNER, 0], [self::OWNER, 5], [self::VISITOR, 1], [self::MEMBER, 2]] as [$player, $number]) {
            $database->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified) VALUES (:id, :player, :puzzle, 7200, '2026-01-01 12:00:00', '2026-01-01 12:00:00', true)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $player, 'puzzle' => $puzzles[$number]],
            );
        }

        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [$puzzles[6], $puzzles[7]], 'Happy "Days" & Nights');
    }
}
