<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\LoansTogether;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\PuzzleRowMenus;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\ItemContents;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The lists behind ⋯ of a page of rows (Services\PuzzleRowMenus, assets/row_menu.js, docs/design-system/action-lists.md "In a long
 * list"): put together in the browser they are the very lists the server makes, in every state on every list - and a row costs
 * the page next to nothing, however different the rows are.
 */
final class PuzzleRowMenusTest extends KernelTestCase
{
    private const string PUZZLE = '018d0002-0000-0000-0000-0000000000ff';
    private const string MAIN = '__system_collection__';
    private const string SHELF = '018d0005-0000-0000-0000-0000000000f1';
    private const string WISHES = '018d0005-0000-0000-0000-0000000000f2';
    private const string TO_DO = '018d0005-0000-0000-0000-0000000000f3';
    private const string CLUB = '018d0005-0000-0000-0000-0000000000f4';
    private const array NAMES = [
        self::MAIN => self::MAIN,
        self::SHELF => 'Attic <b>& "cellar"</b>',
        self::WISHES => 'Wishes',
        self::TO_DO => 'To do',
        self::CLUB => 'Club shelf',
    ];
    private const array TYPES = [
        self::SHELF => CollectionType::Owned,
        self::WISHES => CollectionType::Wishlist,
        self::TO_DO => CollectionType::ToDo,
        self::CLUB => CollectionType::Owned,
    ];
    private const array PAGES = ['collection', 'unsolved', 'solved', 'wishlist', 'lend-borrow-lent', 'lend-borrow-borrowed', 'sell-swap'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideViewers(): iterable
    {
        yield 'a member' => [PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'not a member' => [PlayerFixture::PLAYER_REGULAR];
    }

    #[DataProvider('provideViewers')]
    public function testTheBrowserMakesTheListsTheServerMakes(string $viewer): void
    {
        $twig = $this->signIn($viewer);
        $menus = new PuzzleRowMenus($twig);
        $rows = [];

        foreach (self::PAGES as $page) {
            foreach (self::states() as $state => $statuses) {
                // On the page of the collection the puzzle is in; a list of any other kind has none
                foreach ($page === 'collection' ? (array_keys($statuses->puzzleCollections[self::PUZZLE] ?? []) ?: [self::MAIN]) : [null] as $collection) {
                    $name = count($rows) % 2 === 0 ? '100% <b>"Camp & Sight"</b>' : 'A very long name of a puzzle that no question says to its end, 1000 pieces';
                    $row = [
                        'item' => self::item($name, $statuses),
                        'page_context' => $page,
                        'puzzle_statuses' => $statuses,
                        'isOwnProfile' => true,
                        'source_collection_id' => $collection,
                        'currentCollectionId' => $collection,
                        'puzzle_insights' => [],
                    ];
                    $rows[] = [
                        'state' => "{$page} {$collection}, {$state}",
                        'server' => $twig->render('_puzzle_library_item.html.twig', $row),
                        'numbers' => $twig->render('_puzzle_library_item.html.twig', [...$row, 'menus' => $menus]),
                    ];
                }
            }
        }

        self::assertGreaterThan(200, count($rows));
        self::assertLessThan(6_000, max(array_map(static fn (array $row): int => strlen($row['numbers']), $rows)), 'What one row costs a long page');
        self::assertSame([], $this->differences($twig->render('puzzle/_row_menus.html.twig', ['menus' => $menus]), $rows));

        if ($viewer === PlayerFixture::PLAYER_WITH_STRIPE) {
            $this->assertEveryLineWasThere(implode('', array_column($rows, 'server')));
        }
    }

    /**
     * 1,600 puzzles on 40 shelves, each with something else in it: the numbers stay numbers
     */
    public function testManyShelvesNotesAndLoansDoNotBringTheListsBack(): void
    {
        $twig = $this->signIn(PlayerFixture::PLAYER_WITH_STRIPE);
        $menus = new PuzzleRowMenus($twig);
        $shelves = array_map(static fn (int $shelf): string => sprintf('018d0005-0000-0000-0000-%012d', $shelf), range(1, 40));
        $puzzles = array_map(static fn (int $puzzle): string => sprintf('018d0002-0000-0000-0001-%012d', $puzzle), range(0, 1599));
        $on = static fn (callable $which): array => array_values(array_filter($puzzles, static fn (string $id): bool => $which((int) substr($id, -4)) === true));
        $lent = $on(static fn (int $n): bool => $n % 7 === 0);
        $offered = $on(static fn (int $n): bool => $n % 9 === 0);
        $loans = array_combine($lent, array_map(static fn (string $id): string => str_replace('018d0002', '018d0008', $id), $lent));
        $collections = $contents = [];

        foreach ($puzzles as $n => $id) {
            $collections[$id] = [self::SHELF => 'All of them', $shelves[$n % 40] => 'Shelf ' . $n % 40];

            if ($n % 3 === 0) {
                $contents[$id][$shelves[$n % 40]] = new ItemContents(comment: true, copies: 1 + $n % 2, photos: $n % 5);
            }
        }

        $statuses = new UserPuzzleStatuses(
            solved: [],
            wishlist: $on(static fn (int $n): bool => $n % 11 === 0),
            unsolved: [],
            collection: $puzzles,
            borrowed: [],
            lent: $lent,
            sellSwap: $offered,
            lentPuzzleIds: $loans,
            puzzleCollections: $collections,
            sellSwapItemIds: array_combine($offered, array_map(static fn (string $id): string => str_replace('018d0002', '018d0006', $id), $offered)),
            sellSwapReserved: array_slice($offered, 0, 60),
            sellSwapReservedNames: array_combine(array_slice($offered, 0, 60), array_map(static fn (int $n): string => 'Buyer ' . $n, range(1, 60))),
            collectionTypes: [self::SHELF => CollectionType::Owned, ...array_fill_keys($shelves, CollectionType::Owned)],
            itemContents: $contents,
            loansWithNote: array_fill_keys(array_slice(array_values($loans), 0, 100), true),
        );
        $marks = 0;

        foreach ($puzzles as $n => $id) {
            $menu = $menus->of([
                'page_context' => 'collection', 'puzzle_id' => $id, 'puzzle_name' => 'Puzzle ' . $n, 'puzzle_statuses' => $statuses,
                'item_id' => str_replace('018d0002', '018d0007', $id), 'marks_done' => false, 'counts_as_owned' => true,
                'collection_page_url' => '/en/collection/' . self::SHELF, 'person_id' => null, 'offer_id' => null, 'reserved' => false,
                'reserved_for' => null, 'context' => 'collection-detail', 'tab' => null, 'source_collection_id' => self::SHELF,
                'currentCollectionId' => self::SHELF, 'offer_counts' => [],
            ]);
            $marks += strlen(implode('', array_filter((array) $menu)));
        }

        $lines = $menus->lines();
        self::assertLessThan(160_000, $marks, 'What 1,600 rows keep');
        self::assertLessThan(300, count($lines), 'Every different line once');
        self::assertLessThan(250_000, strlen(implode('', $lines)));
    }

    private function signIn(string $viewer): Environment
    {
        self::bootKernel();
        $container = self::getContainer();
        $request = Request::create('/en/collection/' . self::SHELF);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get(RequestStack::class)->push($request);
        TestingViewer::signIn($container, $viewer);

        return $container->get(Environment::class);
    }

    /**
     * @return iterable<string, UserPuzzleStatuses>
     */
    private static function states(): iterable
    {
        $mine = new ItemContents(comment: true, copies: 3, photos: 2, ownFields: true);
        $theirs = new ItemContents(addedBySomeoneElse: true);

        yield 'on no list' => self::statuses([]);
        yield 'wished for' => self::statuses([], wished: true);

        foreach (['none', 'lent', 'lent with a note', 'lent, a box to one', 'lent, a box to two', 'borrowed', 'borrowed with a note', 'borrowed, a box from two'] as $loan) {
            foreach (['none', 'offered', 'reserved', 'reserved for somebody'] as $offer) {
                yield "in the collection, loan: {$loan}, offer: {$offer}" => self::statuses([self::MAIN => null], $loan, $offer);
            }

            yield "on no list, loan: {$loan}" => self::statuses([], $loan);
        }

        foreach ([null, $mine, $theirs] as $contents) {
            foreach ([[self::SHELF], [self::WISHES], [self::TO_DO], [self::CLUB], [self::MAIN, self::SHELF, self::WISHES]] as $collections) {
                $what = implode(', ', array_map(static fn (string $id): string => self::NAMES[$id], $collections)) . ($contents === null ? '' : ($contents === $mine ? ' with things' : ' by somebody else'));
                yield "in {$what}" => self::statuses(array_fill_keys($collections, $contents), wished: count($collections) > 1);
                yield "in {$what}, lent and offered" => self::statuses(array_fill_keys($collections, $contents), 'lent', 'offered');
            }
        }
    }

    /**
     * @param array<string, null|ItemContents> $collections
     */
    private static function statuses(array $collections, string $loan = 'none', string $offer = 'none', bool $wished = false): UserPuzzleStatuses
    {
        $on = static fn (bool $is): array => $is ? [self::PUZZLE] : [];
        $loanId = '018d0008-0000-0000-0000-0000000000ff';
        $contents = array_filter($collections);

        return new UserPuzzleStatuses(
            solved: [],
            wishlist: $on($wished),
            unsolved: [],
            collection: $on(isset($collections[self::SHELF]) || array_key_exists(self::MAIN, $collections) || array_key_exists(self::SHELF, $collections)),
            borrowed: $on(str_starts_with($loan, 'borrowed')),
            lent: $on(str_starts_with($loan, 'lent')),
            sellSwap: $on($offer !== 'none'),
            lentPuzzleIds: str_starts_with($loan, 'lent') ? [self::PUZZLE => $loanId] : [],
            borrowedPuzzleIds: str_starts_with($loan, 'borrowed') ? [self::PUZZLE => $loanId] : [],
            puzzleCollections: $collections === [] ? [] : [self::PUZZLE => array_intersect_key(self::NAMES, $collections)],
            sellSwapItemIds: $offer === 'none' ? [] : [self::PUZZLE => '018d0006-0000-0000-0000-0000000000ff'],
            sellSwapReserved: $on(str_starts_with($offer, 'reserved')),
            sellSwapReservedNames: $offer === 'reserved for somebody' ? [self::PUZZLE => 'Ann <i>& Bob</i>'] : [],
            collectionTypes: array_intersect_key(self::TYPES, $collections),
            organizationCollections: isset($collections[self::CLUB]) || array_key_exists(self::CLUB, $collections) ? [self::CLUB => true] : [],
            itemContents: $contents === [] ? [] : [self::PUZZLE => $contents],
            loansWithNote: str_ends_with($loan, 'note') ? [$loanId => true] : [],
            loansTogether: str_contains($loan, 'a box') ? [$loanId => new LoansTogether([$loanId, self::SHELF], 1, str_ends_with($loan, 'two') ? 'Zoe <b>& "Co"</b>' : null)] : [],
        );
    }

    /**
     * What any of the lists puts into a row
     */
    private static function item(string $name, UserPuzzleStatuses $statuses): object
    {
        $reservedFor = $statuses->sellSwapReservedNames[self::PUZZLE] ?? null;
        $person = $statuses->loansWithNote === [] ? '018d0000-0000-0000-0000-0000000000f8' : null;

        return new class ($name, $person, $statuses->sellSwapReserved !== [], $reservedFor) {
            public string $collectionItemId = '018d0007-0000-0000-0000-0000000000ff';
            public string $puzzleId = '018d0002-0000-0000-0000-0000000000ff';
            public PuzzleNames $puzzleAlternativeNames;
            public null|string $searchNames = null;
            public null|string $searchCodes = null;
            public int $piecesCount = 1000;
            public null|string $manufacturerName = 'Brown & Sons';
            public null|string $image;
            public null|float $imageRatio = null;
            public null|string $comment = null;
            public null|string $notes = null;
            public null|string $firstEan = null;
            public null|string $price = null;
            public int $copies = 1;
            public bool $addedBySomeoneElse = false;
            public bool $removeOnCollectionAdd = false;
            public string $sellSwapListItemId = '018d0006-0000-0000-0000-0000000000ff';
            public null|string $currentHolderName = null;
            public null|string $ownerName = null;
            public null|string $ownerId;
            public ListingType $listingType = ListingType::Sell;
            public PuzzleCondition $condition = PuzzleCondition::LikeNew;
            public \DateTimeImmutable $addedAt;
            public \DateTimeImmutable $lentAt;

            public function __construct(
                public string $puzzleName,
                public null|string $currentHolderId,
                public bool $reserved,
                public null|string $reservedForPlayerName,
            ) {
                $this->ownerId = $currentHolderId;
                // Without a picture now and then
                $this->image = $currentHolderId === null ? null : 'camp-sight.jpg';
                $this->puzzleAlternativeNames = PuzzleNames::fromArray([]);
                $this->addedAt = $this->lentAt = TestClock::now();
            }
        };
    }

    /**
     * @param list<array{state: string, server: string, numbers: string}> $rows
     * @return list<array<string, string>>
     */
    private function differences(string $lines, array $rows): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/row-menu-harness.mjs']);
        $process->setInput(json_encode(['lines' => $lines, 'rows' => $rows], JSON_THROW_ON_ERROR));
        $process->setTimeout(120);
        $process->mustRun();

        /** @var array{compared: int, differences: list<array<string, string>>} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(count($rows), $result['compared']);

        return $result['differences'];
    }

    /**
     * A line nobody made here could be wrong without anybody seeing it
     */
    private function assertEveryLineWasThere(string $html): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $missing = [];

        foreach (['puzzle/_row_menu_lines', 'puzzle/_dropdown_actions', 'puzzle/_dropdown_removals', 'puzzle-report/_dropdown_action', 'wishlist/_dropdown_action', 'collections/_dropdown_action', 'sell-swap/_dropdown_action', 'lend-borrow/_dropdown_action'] as $template) {
            preg_match_all("/label: '([\\w.]+)'\\|trans/", (string) file_get_contents(__DIR__ . "/../templates/{$template}.html.twig"), $labels);

            foreach ($labels[1] as $label) {
                $words = explode('%', $translator->trans($label))[0];

                if (!str_contains($html, htmlspecialchars($words, ENT_QUOTES | ENT_SUBSTITUTE))) {
                    $missing[] = $label;
                }
            }
        }

        // The offers stand there after an answer only (_dropdown_actions_stream.html.twig), no page of rows counts them
        self::assertSame(['puzzler_offers.offers_link'], array_values(array_unique($missing)));
    }
}
