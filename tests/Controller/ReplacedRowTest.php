<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An action on one puzzle of a list answers with its row again. That row is the one the page itself draws a moment later, in every
 * list and with everything "Display" can show - also what nobody sees and the sorting reads (Services\ResolveReplacedRow).
 */
final class ReplacedRowTest extends WebTestCase
{
    use BoxOfferSeeding;
    use QueryCountAssertions;

    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    public function testOfACollectionWhateverItIsForAndWhateverItShows(): void
    {
        $browser = $this->browser(self::MEMBER);
        // One of them somebody else added
        $this->database()->update(
            'collection_item',
            ['added_by_id' => self::FREE, 'added_by_someone_else' => 'true'],
            ['collection_id' => CollectionFixture::COLLECTION_PUBLIC, 'puzzle_id' => PuzzleFixture::PUZZLE_500_04],
        );
        $shown = '';

        foreach (
            [
                ['owned', 'off'], ['owned', 'times'], ['owned', 'times_predictions'], ['practice', 'off'], ['practice', 'times'],
                ['wishlist', 'off'], ['ordered', 'off'], ['to_do', 'off'], ['list', 'off'], ['sold', 'off'],
            ] as [$type, $display]
        ) {
            $this->show(CollectionFixture::COLLECTION_PUBLIC, $type, self::MEMBER, $display);
            $rows = $this->assertRowsAreThoseOfThePage($browser, '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, 'collection', CollectionFixture::COLLECTION_PUBLIC, "{$type}, {$display}");
            $numbers = new Crawler($rows)->filter('[data-my-fastest-seconds]')->extract(['data-my-fastest-seconds']);
            self::assertSame($display !== 'off', $numbers !== [], "{$type}, {$display}: what \"My times\" sorts by");
            self::assertSame($display !== 'off', array_filter($numbers) !== [], "{$type}, {$display}: a time among them");
            $shown .= $rows;
        }

        $shown = new Crawler($shown);

        foreach (
            [
                '[data-testid="estimate-line"]', '.collection-my-times-fastest', '.collection-my-times-unsolved', '[data-testid="collection-practice"] .fw-semibold',
                '.wishlist-availability', '[data-offers="1"]', '[data-testid="collection-item-arrived"]', '.collection-select-check', '.diff-corner',
                '[data-testid="collection-added-by"]',
            ] as $detail
        ) {
            self::assertGreaterThan(0, $shown->filter($detail)->count(), "Control: {$detail}");
        }
    }

    public function testOfTheOtherListsOfAPlayer(): void
    {
        $browser = $this->browser(self::MEMBER);

        foreach ([self::MEMBER, self::FREE] as $player) {
            TestingLogin::asPlayer($browser, $player);

            foreach (['puzzle-collection' => 'collection', 'unsolved-puzzles' => 'unsolved', 'solved-puzzles' => 'solved'] as $list => $page) {
                $this->assertRowsAreThoseOfThePage($browser, "/en/{$list}/{$player}", $page, '__system_collection__', "{$list}, {$player}");
            }
        }
    }

    /**
     * Nothing a member alone gets comes back with the row, and what everybody can tick rows for stays
     */
    public function testOfACollectionOfAPlayerWithoutAMembership(): void
    {
        $browser = $this->browser(self::FREE);
        $url = '/en/collection/' . CollectionFixture::COLLECTION_FAVORITES;

        foreach ([['owned', 'times_predictions'], ['practice', 'off'], ['wishlist', 'off']] as [$type, $display]) {
            $this->show(CollectionFixture::COLLECTION_FAVORITES, $type, self::FREE, $display);
            $rows = new Crawler($this->assertRowsAreThoseOfThePage($browser, $url, 'collection', CollectionFixture::COLLECTION_FAVORITES, "{$type}, {$display}"));
            self::assertCount(0, $rows->filter('[data-difficulty-tier], .diff-corner'), $type);
        }
    }

    /**
     * "Not solved yet" is said on a list where something was tried, on one without a single solve nothing is: the row knows the whole list
     */
    public function testAPracticeListWithoutASolveSaysNothingOfIt(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->show(CollectionFixture::COLLECTION_PUBLIC, 'practice', self::MEMBER, 'off');
        $url = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;
        $rows = $this->assertRowsAreThoseOfThePage($browser, $url, 'collection', CollectionFixture::COLLECTION_PUBLIC, 'something was tried');
        self::assertCount(1, new Crawler($rows)->filter('#library-collection-' . PuzzleFixture::PUZZLE_500_04 . ' [data-testid="collection-practice"]'));

        // The dearest row there is, whatever the length of the list
        $this->startCountingQueries($browser);
        $browser->request('POST', '/en/wishlist/' . PuzzleFixture::PUZZLE_500_04 . '/add', ['context' => 'collection-detail', 'collection_id' => CollectionFixture::COLLECTION_PUBLIC], server: self::STREAM);
        $this->assertQueryCountAtMost($browser, 21, 'The whole answer with the row');

        $this->database()->executeStatement(
            'DELETE FROM collection_item WHERE collection_id = :list AND puzzle_id <> :unsolved',
            ['list' => CollectionFixture::COLLECTION_PUBLIC, 'unsolved' => PuzzleFixture::PUZZLE_500_04],
        );
        $rows = $this->assertRowsAreThoseOfThePage($browser, $url, 'collection', CollectionFixture::COLLECTION_PUBLIC, 'nothing was tried');
        self::assertCount(0, new Crawler($rows)->filter('[data-testid="collection-practice"]'));
    }

    /**
     * A time that needs verification is no best time and no number to sort by, and a picture still secret stays so
     */
    public function testItTellsNoMoreThanThePage(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->database()->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true, seconds_to_solve = 61 WHERE id = (SELECT id FROM puzzle_solving_time WHERE player_id = :member AND puzzle_id = :puzzle AND puzzling_type = \'solo\' ORDER BY seconds_to_solve LIMIT 1)',
            ['member' => self::MEMBER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        $this->database()->executeStatement(
            "UPDATE puzzle SET image = 'secret-picture.jpg', hide_image_until = '2099-01-01 00:00:00' WHERE id = :puzzle",
            ['puzzle' => PuzzleFixture::PUZZLE_500_04],
        );

        foreach ([['owned', 'times_predictions'], ['practice', 'off'], ['wishlist', 'off']] as [$type, $display]) {
            $this->show(CollectionFixture::COLLECTION_PUBLIC, $type, self::MEMBER, $display);
            $rows = $this->assertRowsAreThoseOfThePage($browser, '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, 'collection', CollectionFixture::COLLECTION_PUBLIC, "{$type}, {$display}");
            self::assertStringContainsString('id="library-collection-' . PuzzleFixture::PUZZLE_500_04 . '"', $rows, 'The secret one is among them');
            self::assertStringNotContainsString('01:01', $rows);
            self::assertStringNotContainsString('data-my-fastest-seconds="61"', $rows);
            self::assertStringNotContainsString('secret-picture', $rows);
        }
    }

    public function testOfALoanPassedOn(): void
    {
        $browser = $this->browser(self::MEMBER);
        $form = $browser->request('GET', '/en/pass-puzzle/' . LentPuzzleFixture::LENT_01 . '?context=list&tab=lent', server: ['HTTP_TURBO_FRAME' => 'modal-frame'])
            ->filter('form[name="pass_lent_puzzle_form"]')->form();
        $browser->submit($form, ['pass_lent_puzzle_form[newHolderCode]' => 'Zoe'], [...self::STREAM, 'HTTP_TURBO_FRAME' => 'modal-frame']);

        $this->assertSameRow($browser, 'library-lend-borrow-lent-' . PuzzleFixture::PUZZLE_2000, '/en/lend-borrow-list/' . self::MEMBER);
    }

    public function testOfTheSellersOwnOffer(): void
    {
        $browser = $this->browser(self::MEMBER);
        $offer = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_03;
        $actions = [
            'not reserved' => static fn (): Crawler => $browser->request('POST', "{$offer}/unreserve", ['context' => 'list'], server: self::STREAM),
            'reserved' => static fn (): Crawler => $browser->submit(
                $browser->request('GET', "{$offer}/reserve?context=list", server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter('#modal-frame form[method="post"]')->form(),
                serverParameters: [...self::STREAM, 'HTTP_TURBO_FRAME' => 'modal-frame'],
            ),
        ];

        foreach ($actions as $state => $action) {
            $action();
            $row = new Crawler($this->assertSameRow($browser, 'library-sell-swap-' . PuzzleFixture::PUZZLE_1000_01, '/en/sell-swap-list/' . self::MEMBER));
            self::assertCount(1, $row->filter('.collection-select-check'), $state);
            self::assertCount(1, $row->filter('[data-difficulty-tier] .puzzle-solved-times'), $state);
        }
    }

    /**
     * The filters and the order read every puzzle of a whole box, not only its first one
     */
    public function testOfAnOfferOfAWholeBox(): void
    {
        $browser = $this->browser(self::MEMBER);
        $offer = $this->seedBoxOffer(self::MEMBER, [PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_01]);

        $browser->request('POST', "/en/sell-swap/{$offer}/unreserve", ['context' => 'list'], server: self::STREAM);

        $row = $this->assertSameRow($browser, 'library-sell-swap-' . PuzzleFixture::PUZZLE_500_04, '/en/sell-swap-list/' . self::MEMBER);
        self::assertMatchesRegularExpression('/data-difficulty-tier="0 [1-9]"/', $row, 'One puzzle nobody has solved, one with a difficulty.');
    }

    /**
     * Wishes for three puzzles of the list and compares the rows of the answers with the page after them
     *
     * @return string the rows
     */
    private function assertRowsAreThoseOfThePage(KernelBrowser $browser, string $url, string $page, string $collectionId, string $case): string
    {
        $puzzleIds = $browser->request('GET', $url)->filter("[id^=\"library-{$page}-\"]")->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
        self::assertResponseIsSuccessful($case);
        self::assertNotSame([], $puzzleIds, $case);
        // The one everybody solved, the one nobody did, and the last one - never borrowed, those answer without a row
        $these = [...array_intersect($puzzleIds, [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_04]), $puzzleIds[count($puzzleIds) - 1]];
        $again = [];

        foreach (array_unique($these) as $puzzleId) {
            $browser->request('POST', "/en/wishlist/{$puzzleId}/add", ['context' => "{$page}-detail", 'collection_id' => $collectionId], server: self::STREAM);
            $again["library-{$page}-{$puzzleId}"] = $this->rowOfTheAnswer($browser, "library-{$page}-{$puzzleId}");
        }

        $shown = $browser->request('GET', $url);

        foreach ($again as $id => $row) {
            self::assertSame(self::withoutItsMenu($shown->filter("#{$id}")), $row, "{$case}: {$id}");
        }

        return implode('', $again);
    }

    private function assertSameRow(KernelBrowser $browser, string $id, string $url): string
    {
        $row = $this->rowOfTheAnswer($browser, $id);
        self::assertSame(self::withoutItsMenu($browser->request('GET', $url)->filter("#{$id}")), $row);

        return $row;
    }

    private function rowOfTheAnswer(KernelBrowser $browser, string $id): string
    {
        self::assertResponseIsSuccessful();
        $stream = new Crawler((string) $browser->getResponse()->getContent())->filter("turbo-stream[action=\"replace\"][target=\"{$id}\"] template");
        self::assertCount(1, $stream, $id);

        return self::withoutItsMenu(new Crawler($stream->html())->filter("#{$id}"));
    }

    /**
     * The lines behind ⋯ are only numbers on a page, and all there in a row that comes alone (PuzzleRowMenusTest compares those)
     */
    private static function withoutItsMenu(Crawler $row): string
    {
        self::assertCount(1, $row);
        $html = (string) preg_replace(['~<ul class="dropdown-menu.*?</ul>~s', '~\s+~', '~ ?(<|>) ?~'], ['', ' ', '$1'], $row->outerHtml());

        // One attribute under the other, to see at once which one differs
        return str_replace([' data-', '<'], ["\n data-", "\n<"], $html);
    }

    private function show(string $collectionId, string $type, string $playerId, string $display): void
    {
        $this->database()->update('collection', ['type' => $type], ['id' => $collectionId]);
        $this->database()->update('player', ['collection_display_mode' => $display], ['id' => $playerId]);
    }

    private function browser(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
