<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The lending and the sold/swapped history: a sentence per row on a phone, a table on a computer
 */
final class HistoryPagesTest extends WebTestCase
{
    private const string ME = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testTheLendingHistory(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM lent_puzzle_transfer WHERE :me IN (from_player_id, to_player_id, owner_player_id)', ['me' => self::ME]);
        TestingLogin::asPlayer($browser, self::ME);

        $this->handOver($database, 1, 'initial_lend', ['to_player_name' => 'Opa Heinz', 'owner_player_id' => self::ME]);
        $page = $browser->request('GET', '/en/lend-borrow-history/' . self::ME);

        self::assertSame('Lent to Opa Heinz', $this->sentence($page, 0));
        self::assertSame(['Puzzle', 'Type', 'From', 'To', 'Date'], $this->heads($page), 'All mine: nobody needs to read "You" in every row');
        self::assertSame('You', trim($page->filter('.history-table tbody tr td:nth-child(3)')->text()), 'A first loan came from its owner');
        self::assertCount(0, $page->filter('.history-table tbody tr td:nth-child(4) .lb-avatar, .history-table tbody tr td:nth-child(4) a'), 'Somebody without an account is only a name');

        $this->handOver($database, 2, 'pass', ['from_player_id' => self::ME, 'to_player_id' => PlayerFixture::PLAYER_REGULAR, 'owner_player_id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $page = $browser->request('GET', '/en/lend-borrow-history/' . self::ME);

        self::assertSame('You passed it on to ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->sentence($page, 0));
        self::assertStringContainsString('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, (string) $page->filter('.history-what a')->attr('href'));
        self::assertStringContainsString('Owner: ', $page->filter('[data-testid="history-rows"] > li')->eq(0)->text(), 'Whose it is, is said where the sentence does not');
        self::assertSame(['Puzzle', 'Type', 'From', 'To', 'Owner', 'Date'], $this->heads($page));
        self::assertCount(1, $page->filter('.history-table tbody tr:first-child td:nth-child(4) a.player-line .lb-avatar'));
    }

    public function testTheSoldHistory(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM sold_swapped_item WHERE seller_id = :me', ['me' => self::ME]);

        foreach ([['swap', null, PlayerFixture::PLAYER_REGULAR, null, null], ['sell', 20, null, 'Opa Heinz', 'EUR'], ['both', null, null, null, null], ['sell', 1250.5, null, 'Kim', null]] as $daysAgo => [$type, $price, $buyer, $typed, $currency]) {
            $database->insert('sold_swapped_item', ['id' => Uuid::uuid7()->toString(), 'listing_type' => $type, 'price' => $price, 'currency' => $currency, 'sold_at' => TestClock::now()->modify("-{$daysAgo} days")->format('Y-m-d H:i:s'), 'seller_id' => self::ME, 'buyer_player_id' => $buyer, 'buyer_name' => $typed, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
        }

        TestingLogin::asPlayer($browser, self::ME);
        $page = $browser->request('GET', '/en/sold-swapped-history/' . self::ME);

        self::assertSame('Swapped with ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->sentence($page, 0));
        self::assertSame('Sold to Opa Heinz', $this->sentence($page, 1));
        self::assertStringContainsString("Price: 20\u{a0}EUR", $page->filter('[data-testid="history-rows"] > li')->eq(1)->filter('.puzzle-row-meta')->text(normalizeWhitespace: false));
        $prices = $page->filter('.history-table tbody td:nth-child(3)')->each(static fn (Crawler $cell): string => $cell->text(normalizeWhitespace: false));
        self::assertSame("20\u{a0}EUR", $prices[1]);
        self::assertSame('1250.50', $prices[3], 'No currency was set: a bare number');
        self::assertSame('Sold/swapped', $this->sentence($page, 2), 'Which of the two it was is not kept with the sale');
        self::assertSame('Unknown', trim($page->filter('.history-table tbody tr:nth-child(3) td:nth-child(4)')->text()));
    }

    /** @param array<string, string> $people */
    private function handOver(Connection $database, int $minute, string $type, array $people): void
    {
        $database->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'transferred_at' => TestClock::now()->modify("+{$minute} minutes")->format('Y-m-d H:i:s'), 'transfer_type' => $type, 'puzzle_id' => PuzzleFixture::PUZZLE_9000, ...$people]);
    }

    private function sentence(Crawler $page, int $row): string
    {
        return trim($page->filter('.history-what')->eq($row)->text());
    }

    /** @return list<string> */
    private function heads(Crawler $page): array
    {
        return $page->filter('.history-table thead th')->each(static fn (Crawler $head): string => trim($head->text()));
    }
}
