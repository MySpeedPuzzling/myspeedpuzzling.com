<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetLentPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class LendBorrowListDetailControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/lend-borrow-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/lend-borrow-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.page-head a[href*="lend-borrow-history"]'));
    }

    public function testTheOwnersHistoryIsAButtonOnAComputerAndALineBehindTheMoreButtonBelowThat(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/lend-borrow-list/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $history = '/en/lend-borrow-history/' . PlayerFixture::PLAYER_WITH_STRIPE;
        self::assertSame($history, $page->filter('.page-head-fold--computer a.btn')->attr('href'));
        self::assertSame($history, $page->filter('.page-head .dropdown-menu > li.d-lg-none a')->attr('href'));
    }

    public function testALoanAlwaysSaysWithWhom(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $owner = PlayerFixture::PLAYER_WITH_STRIPE;
        // A player without a name on both sides, and a lender who deleted their account
        $connection->update('player', ['name' => null], ['id' => PlayerFixture::PLAYER_REGULAR]);
        $connection->update('lent_puzzle', ['owner_player_id' => null], ['id' => LentPuzzleFixture::LENT_05]);
        TestingLogin::asPlayer($browser, $owner);

        $page = $browser->request('GET', '/en/lend-borrow-list/' . $owner);
        self::assertResponseIsSuccessful();
        self::assertSame('Lent to #PLAYER1', $this->loanLabel($page, PuzzleFixture::PUZZLE_2000));
        self::assertSame('Lent to Jane Doe', $this->loanLabel($page, PuzzleFixture::PUZZLE_1500_01));
        self::assertSame('Lent', $this->loanLabel($page, PuzzleFixture::PUZZLE_1000_01), 'Nobody named: never "Lent to" with nothing behind it');
        self::assertSame('From #PLAYER1', $this->loanLabel($page, PuzzleFixture::PUZZLE_3000));
        self::assertSame('Borrowed', $this->loanLabel($page, PuzzleFixture::PUZZLE_1500_02));

        // The same words on the rows of a collection, which read them from the statuses
        $page = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        self::assertSame('Lent', $this->loanLabel($page, PuzzleFixture::PUZZLE_1000_01));

        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId($owner);
        self::assertSame('#PLAYER1', $statuses->lentToNames[PuzzleFixture::PUZZLE_2000]);
        self::assertSame('Jane Doe', $statuses->lentToNames[PuzzleFixture::PUZZLE_1500_01]);
        self::assertArrayNotHasKey(PuzzleFixture::PUZZLE_1000_01, $statuses->lentToNames);
        self::assertSame('#PLAYER1', $statuses->borrowedFromNames[PuzzleFixture::PUZZLE_3000]);

        self::assertSame('#PLAYER1', self::getContainer()->get(GetLentPuzzles::class)->getByPuzzleIdAndOwnerId(PuzzleFixture::PUZZLE_2000, $owner)?->currentHolderName);
        $unsolved = array_column(self::getContainer()->get(GetBorrowedPuzzles::class)->unsolvedByHolderId($owner), 'borrowedFromPlayerName', 'puzzleId');
        self::assertSame('#PLAYER1', $unsolved[PuzzleFixture::PUZZLE_3000]);
    }

    private function loanLabel(Crawler $page, string $puzzleId): string
    {
        $labels = $page->filter('[data-puzzle-id="' . $puzzleId . '"] .label-pill')
            ->reduce(static fn (Crawler $label): bool => preg_match('~^(Lent|From|Borrowed)\b~', $label->text()) === 1);
        self::assertCount(1, $labels);

        return $labels->text();
    }
}
