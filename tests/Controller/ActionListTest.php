<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The lists behind ⋯ (DESIGN.md "The List Rule"): every line has its icon, what deletes or removes stands last after a divider,
 * the list knows what it belongs to.
 */
final class ActionListTest extends WebTestCase
{
    use HomeFeedSeeding;

    public function testEveryListOfThePuzzleAndPlayerPagesKeepsTheRule(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $puzzlePage = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $pages = [
            '/en/puzzle?period=all' => true,
            $puzzlePage => true,
            '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE => true,
            '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR => false,
        ];

        foreach ($pages as $page => $removes) {
            $lists = $browser->request('GET', $page)->filter('.action-list');
            self::assertResponseIsSuccessful($page);
            self::assertGreaterThan(0, $lists->count(), $page);
            $lists->each(static fn (Crawler $list) => self::assertKeepsTheRule($list, $page));
            self::assertSame($removes, $lists->filter('.action-list-danger')->count() > 0, $page);
        }

        // A moderator's own lines too
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $lists = $browser->request('GET', $puzzlePage)->filter('.more-menu .action-list');
        self::assertGreaterThan(0, $lists->filter('a[href*="/admin/"]')->count());
        $lists->each(static fn (Crawler $list) => self::assertKeepsTheRule($list, $puzzlePage . ' (moderator)'));
    }

    /**
     * The other lists: offers, a conversation, comments, questions, Home's cards, the library and its pages, an event's puzzles.
     */
    public function testEveryListOfOffersMessagesPostsAndTheLibraryKeepsTheRule(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $me = PlayerFixture::PLAYER_WITH_STRIPE;

        self::seedHomeFeed($container, [$me, PlayerFixture::PLAYER_ADMIN]);
        $event = EventCollectionSeeding::ofEvent($database, MarketplaceEventFixture::COMPETITION_SWAP_FAIR);
        $result = $database->fetchOne('SELECT id FROM puzzle_solving_time WHERE player_id = :player AND seconds_to_solve IS NOT NULL AND puzzlers_count = 1 ORDER BY id LIMIT 1', ['player' => $me]);
        self::assertIsString($result);

        foreach ([$me, PlayerFixture::PLAYER_REGULAR] as $player) {
            EventCollectionSeeding::entry($database, $event, $player, PuzzleFixture::PUZZLE_500_01);
            $database->executeStatement(
                "INSERT INTO result_comment (id, content, created_at, solving_time_id, player_id) VALUES (gen_uuid_v7(), 'Well done', " . TestClock::SQL_NOW . ', :result, :player)',
                ['result' => $result, 'player' => $player],
            );
        }

        EventPhotoSeeding::community($database, CompetitionFixture::COMPETITION_WJPC_2024, $me);
        EventPhotoSeeding::community($database, CompetitionFixture::COMPETITION_WJPC_2024, PlayerFixture::PLAYER_REGULAR);

        // [where the lists stand => does one of them remove something]
        $pages = [
            '/en/sell-swap-list/' . $me => ['.offer-menu' => true, '.page-head' => false],
            '/en/marketplace' => ['.offer-menu' => true],
            '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE => ['.conversation-header' => false, '.conversation-context' => false],
            '/en/result/' . $result => ['.rc-menu' => true],
            '/en/result/' . PuzzleSolvingTimeFixture::TIME_06 => ['.pr-menu' => false],
            '/en/hub' => ['.hf-menu' => false],
            '/en/puzzle-library/' . $me => ['.library-tile' => false, '.library-rows' => true, '.page-head' => false],
            '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC => ['.page-head' => false, '.collection-selection-bar' => true],
            '/en/lend-borrow-list/' . $me => ['.page-head' => false],
            '/en/event-puzzles/' . $event => ['.ec-menu' => true],
            '/en/events/wjpc-2024/photos?view=community' => ['.ep-upload-menu' => true],
            '/en/participants-sheet/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP => ['.participants-sheet-bar__tools' => false],
        ];
        TestingLogin::asPlayer($browser, $me);

        foreach ($pages as $page => $places) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);

            foreach ($places as $place => $removes) {
                $lists = $crawler->filter($place . ' .action-list');
                self::assertGreaterThan(0, $lists->count(), "{$page} {$place}");
                $lists->each(static fn (Crawler $list) => self::assertKeepsTheRule($list, "{$page} {$place}"));
                self::assertSame($removes, $lists->filter('.action-list-danger')->count() > 0, "{$page} {$place}");
            }

            self::assertCount(0, $crawler->filter('.hf-list .dropdown-menu:not(.action-list)'), $page);
        }

        // Questions are open to admins only for now
        $question = $database->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :player, 'en', 'How do the pieces fit?', " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsString($question);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $lists = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/questions/' . $question)->filter('.qa-menu .action-list');
        self::assertCount(1, $lists);
        self::assertKeepsTheRule($lists, 'a question');
        self::assertCount(1, $lists->filter('.action-list-danger'));
    }

    /**
     * The order of a list, what a collection shows, the country: one line has the tick and says so.
     */
    public function testAListWhereOneThingIsChosenTicksItsLine(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $lists = [
            '/en/puzzle?period=all' => ['.filter-sort', 'Most solved'],
            '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE => ['.filter-sort', 'Fastest'],
            '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC => ['.collection-display', 'Off'],
            '/en/puzzlers' => ['.community-scope-dropdown', 'World'],
            '/en/events/results-cup/results/group-a' => ['main .dropdown:not([data-testid])', 'Group A04.10. 11:00'],
        ];

        foreach ($lists as $page => [$place, $chosen]) {
            $list = $browser->request('GET', $page)->filter($place . ' .action-list');
            self::assertCount(1, $list, $page);
            self::assertNotEmpty($list->attr('data-list-title'), $page);
            self::assertGreaterThan(1, $list->filter('.dropdown-item')->count(), $page);
            self::assertSame([$chosen], $list->filter('.dropdown-item[aria-current]')->each(static fn (Crawler $line): string => trim($line->text())), $page);
            self::assertCount(1, $list->filter('.action-list-icon .bi-check-lg'), $page);
            self::assertCount(1, $list->filter('.dropdown-item[aria-current] .bi-check-lg'), $page);
        }
    }

    public function testTheListsInAConversationKeepTheirPuzzleAfterAnAction(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $lists = '#conversation-listing-actions-' . SellSwapListItemFixture::SELLSWAP_01 . ' .action-list';
        $heads = static fn (Crawler $lists): array => $lists->each(static fn (Crawler $list): array => [$list->attr('data-list-title'), $list->attr('data-list-note'), $list->attr('data-list-picture')]);

        $page = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE)->filter($lists);
        self::assertCount(2, $page);

        $browser->request('POST', '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_01 . '/unreserve', [
            'context' => 'conversation',
            'other_player_id' => PlayerFixture::PLAYER_REGULAR,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        $answer = new Crawler((string) $browser->getResponse()->getContent())->filter('turbo-stream[target^="conversation-listing-actions-"] .action-list');
        self::assertSame($heads($page), $heads($answer));
    }

    /**
     * What an action sends back for the list is what the page draws anew: the offers, the QR code and the suggestion too.
     */
    #[DataProvider('providePuzzles')]
    public function testAnActionAnswersWithTheLinesOfThePage(string $puzzleId, bool $offered): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $offers = $database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE published_on_marketplace AND puzzle_id = :id', ['id' => $puzzleId]);
        self::assertSame($offered, $offers > 0);

        $browser->request('POST', "/en/remove-from-wish-list/{$puzzleId}", server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        $answer = new Crawler((string) $browser->getResponse()->getContent());
        $lines = ".puzzle-dropdown-actions-{$puzzleId}";
        $everywhere = $answer->filter("turbo-stream[targets=\"{$lines}\"]");
        $puzzlePage = $answer->filter("turbo-stream[targets=\".more-menu {$lines}\"]");
        self::assertCount(1, $everywhere);
        self::assertCount($offered ? 0 : 1, $puzzlePage);

        $name = $database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsString($name);
        $browser->request('GET', '/en/puzzle-search-items?offset=0&search=' . urlencode($name));
        self::assertResponseIsSuccessful();
        $rows = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertIsString($rows['html']);
        $row = new Crawler($rows['html'])->filter(".puzzle-row-menu {$lines}");
        self::assertCount(1, $row);
        self::assertSame(self::lines($row), self::lines($everywhere));

        $page = $browser->request('GET', "/en/puzzle/{$puzzleId}")->filter(".more-menu {$lines}")->first();
        self::assertSame(self::lines($page), self::lines($offered ? $everywhere : $puzzlePage));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providePuzzles(): iterable
    {
        yield 'offered by somebody' => [PuzzleFixture::PUZZLE_500_01, true];
        yield 'offered by nobody' => [PuzzleFixture::PUZZLE_6000, false];
    }

    /**
     * @return list<string>
     */
    private static function lines(Crawler $list): array
    {
        return $list->filter('.dropdown-item')->each(static fn (Crawler $line): string => $line->text() . ' ' . $line->attr('href'));
    }

    private static function assertKeepsTheRule(Crawler $list, string $page): void
    {
        $title = $list->attr('data-list-title');
        $where = sprintf('%s, "%s"', $page, $title);
        self::assertNotEmpty($title, $where);
        self::assertStringNotContainsString('&', $list->attr('data-list-note') ?? '', $where);
        self::assertNull($list->attr('id'), $where);

        // What each line is, in their order: an action, a divider or something that deletes
        $kinds = $list->filter('.dropdown-item, .dropdown-divider')->each(static function (Crawler $line) use ($where): string {
            $class = (string) $line->attr('class');

            if (str_contains($class, 'dropdown-divider')) {
                return '-';
            }

            self::assertCount(1, $line->filter('.action-list-icon'), $where . ': ' . $line->text());
            self::assertNotSame('', $line->filter('.action-list-words')->text(), $where);

            return str_contains($class, 'action-list-danger') ? 'x' : 'a';
        });

        self::assertMatchesRegularExpression('/^(a+(-a+)*(-x+)?|x+)$/', implode('', $kinds), $where);
    }
}
