<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The rows of a library (_puzzle_library_item.html.twig, docs/features/puzzle-search-filters.md "A puzzle in a list"): the mark
 * and the time on a row are the viewer's own, also on somebody else's list, and a row put on the page again keeps them.
 */
final class LibraryRowsTest extends WebTestCase
{
    private const string PAGE = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;

    public function testTheMarkAndTheTimeAreTheViewersOwn(): void
    {
        // A guest: neither of the owner's solves nor of her wishes
        $browser = self::createClient();
        $page = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $page->filter('.puzzle-row'));
        self::assertSame([], $this->marks($page));
        self::assertCount(0, $page->filter('.puzzle-row-fact-mine'));

        // Another player: his solves (two of them in a pair or a team) and times. What he wishes for stands on the heart button beside, not on the picture too
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = $browser->request('GET', self::PAGE);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_300], $this->marks($page, 'solved'));
        self::assertSame([], $this->marks($page, 'wishlist'));
        self::assertCount(1, OwnIconFinder::find($this->row($page, PuzzleFixture::PUZZLE_500_04)->filter('.puzzle-wishlist-toggle [aria-pressed="true"]'), 'wish')->filter('.own-icon--on'));
        self::assertStringContainsString('29:10', $this->row($page, PuzzleFixture::PUZZLE_500_01)->filter('.puzzle-row-fact-mine')->text());

        // The owner: hers. Solved and wished for = the tick, the pill says the wish
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::PAGE);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01], $this->marks($page, 'solved'));
        self::assertCount(1, $this->row($page, PuzzleFixture::PUZZLE_500_01)->filter('[data-testid="library-row-wish"]'));
        // ... her best once, on the facts line or below it (an estimate led by it)
        self::assertSame(1, substr_count($this->row($page, PuzzleFixture::PUZZLE_500_01)->filter('.puzzle-row-body')->text(), '35:00'));
    }

    /**
     * docs/design-system/action-lists.md "In a long list": the lines behind ⋯ are the owner's, also the ones that stand once on the page
     */
    public function testEveryListOfTheLibraryHasItsLinesForTheOwnerAlone(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->get(Connection::class)->update('player', array_fill_keys(
            ['puzzle_collection_visibility', 'unsolved_puzzles_visibility', 'solved_puzzles_visibility', 'wish_list_visibility', 'lend_borrow_list_visibility'],
            'public',
        ), ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $pages = array_map(
            static fn (string $list): string => "/en/{$list}/" . PlayerFixture::PLAYER_WITH_STRIPE,
            ['puzzle-collection', 'unsolved-puzzles', 'solved-puzzles', 'wish-list', 'lend-borrow-list'],
        );

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as $url) {
                $page = $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $rows = $page->filter('[data-puzzle-id] .puzzle-row')->count();
                self::assertGreaterThan(0, $rows, $url);

                if ($viewer !== PlayerFixture::PLAYER_WITH_STRIPE) {
                    self::assertCount(0, $page->filter('[data-lines], #row-menu-lines, .puzzle-row-menu .dropdown-item'), $url);

                    continue;
                }

                $lines = RowMenus::opened($page)->filter('.puzzle-row-menu')->each(static fn (Crawler $menu): int => $menu->filter('.dropdown-item')->count());
                self::assertCount($rows, $lines, $url);
                self::assertGreaterThan(1, min($lines), $url);
            }
        }
    }

    /**
     * docs/features/puzzle-card.md "The tap": somebody else's puzzle opens its card, from the picture and the name, and says where
     * the VIEWER's box stands on it - one's own library opens the pages as before
     */
    public function testATapOnSomebodyElsesPuzzleOpensItsCard(): void
    {
        $boxes = fn (Crawler $page): array => array_map(
            fn (string $puzzleId): array => $this->row($page, $puzzleId)->filter('.puzzle-row-picture, .puzzle-row-name')->extract(['data-opens-puzzle-card', 'data-card-box']),
            [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_04],
        );
        $address = static fn (string $puzzleId, string $box): array => array_fill(0, 2, ['/en/puzzle-card/' . $puzzleId, $box]);
        $browser = self::createClient();
        $page = $browser->request('GET', self::PAGE);
        self::assertSame([$address(PuzzleFixture::PUZZLE_500_01, ''), $address(PuzzleFixture::PUZZLE_500_04, '')], $boxes($page), 'A guest has no box');
        self::assertCount(1, $page->filter('template#puzzle-card-waiting'));

        // His own best on the first one, the second nobody has solved: its card has none
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = $browser->request('GET', self::PAGE);
        self::assertSame([$address(PuzzleFixture::PUZZLE_500_01, 'two'), $address(PuzzleFixture::PUZZLE_500_04, 'none')], $boxes($page));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::PAGE);
        self::assertCount(0, $page->filter('[data-opens-puzzle-card], template#puzzle-card-waiting'));
    }

    public function testAWishOnAnOwnRowIsTheHeartOnThePicture(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->insert('collection_item', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'collection_id' => CollectionFixture::COLLECTION_FAVORITES,
            'puzzle_id' => PuzzleFixture::PUZZLE_500_04,
            'added_at' => '2026-01-01 10:00:00',
        ]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_FAVORITES);
        self::assertResponseIsSuccessful();

        self::assertSame([PuzzleFixture::PUZZLE_500_04], $this->marks($page, 'wishlist'));
        self::assertCount(0, $this->row($page, PuzzleFixture::PUZZLE_500_04)->filter('[data-testid="library-row-wish"]'), 'Said once');
        // Never solved: no "0 times"
        self::assertCount(0, $this->row($page, PuzzleFixture::PUZZLE_500_04)->filter('.puzzle-solved-times'));
    }

    public function testWithMyTimesOnTheFactsLineLeavesTheOwnTimeToThem(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET collection_display_mode = 'times' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $row = $this->row($browser->request('GET', self::PAGE), PuzzleFixture::PUZZLE_500_01);

        self::assertCount(1, $row->filter('.collection-my-times-fastest'));
        self::assertCount(0, $row->filter('.puzzle-row-fact-mine'));
        self::assertCount(1, $row->filter('.puzzle-row-fact-usual'));
    }

    /**
     * Lending, wishing, moving… replace the whole card by a stream that knows nothing of the page's list
     */
    public function testARowPutOnThePageAgainKeepsItsFacts(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();

        foreach ([PlayerFixture::PLAYER_REGULAR => CollectionFixture::COLLECTION_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE => CollectionFixture::COLLECTION_PUBLIC] as $player => $collectionId) {
            TestingLogin::asPlayer($browser, $player);
            $before = $this->row($browser->request('GET', '/en/collection/' . $collectionId), PuzzleFixture::PUZZLE_500_02);
            $after = $this->rowOfTheStream($browser, PuzzleFixture::PUZZLE_500_02, $collectionId);

            self::assertCount(1, $after->filter('.puzzle-mark-' . PuzzleFixture::PUZZLE_500_02 . ' [data-mark="solved"]'));
            // Their best once, wherever the page has it: on the facts line or in an estimate led by it (the whole row: ReplacedRowTest)
            self::assertCount(1, $after->filter('.puzzle-row-fact-mine, .est-line__icon--best'));
            self::assertCount(1, $after->filter('.puzzle-solved-times'));
            self::assertSame($before->filter('.puzzle-solved-times')->text(), $after->filter('.puzzle-solved-times')->text());

            // The difficulty chips and the sort still find it - for a member, nobody else is told
            $tier = $before->attr('data-difficulty-tier');
            self::assertSame($player === PlayerFixture::PLAYER_WITH_STRIPE, $tier !== null);
            self::assertSame($tier, $after->attr('data-difficulty-tier'));
            self::assertSame($before->attr('data-difficulty-score'), $after->attr('data-difficulty-score'));
            self::assertCount($tier === null ? 0 : 1, $after->filter('.diff-corner'));
        }
    }

    private function rowOfTheStream(KernelBrowser $browser, string $puzzleId, string $collectionId): Crawler
    {
        $browser->request('POST', '/en/wishlist/' . $puzzleId . '/add', [
            'context' => 'collection-detail',
            'collection_id' => $collectionId,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);
        self::assertResponseIsSuccessful();
        $stream = new Crawler((string) $browser->getResponse()->getContent());

        return $this->row(new Crawler($stream->filter('turbo-stream[target="library-collection-' . $puzzleId . '"] template')->html()), $puzzleId);
    }

    private function row(Crawler $page, string $puzzleId): Crawler
    {
        $row = $page->filter('#library-collection-' . $puzzleId);
        self::assertCount(1, $row);

        return $row;
    }

    /**
     * @return list<string> the puzzles with a tick or a heart on their picture
     */
    private function marks(Crawler $page, null|string $mark = null): array
    {
        $puzzleIds = [];

        foreach ($page->filter('[id^="library-collection-"]') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);

            if (new Crawler($row)->filter($mark === null ? '.puzzle-row-picture [data-mark]' : '.puzzle-row-picture [data-mark="' . $mark . '"]')->count() > 0) {
                $puzzleIds[] = $row->getAttribute('data-puzzle-id');
            }
        }

        sort($puzzleIds);

        return $puzzleIds;
    }
}
