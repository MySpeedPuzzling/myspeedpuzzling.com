<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Query\GetPuzzleMergeRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The change and merge request lists show one page of a tab at a time, with Previous / Next and a box to type the
 * page to go to - like the time verification queue and the new puzzles.
 */
final class ModerationListPaginationTest extends WebTestCase
{
    public function testTheChangeRequestsTabIsSplitIntoPagesWithAPageBox(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // One page and one more: copies of the rejected fixture request
        self::copyRow($browser, 'puzzle_change_request', PuzzleReportFixture::CHANGE_REQUEST_REJECTED, GetPuzzleChangeRequests::PAGE_SIZE);

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests?tab=rejected');
        self::assertResponseIsSuccessful();
        self::assertCount(GetPuzzleChangeRequests::PAGE_SIZE, $crawler->filter('.list-group a[href^="/admin/puzzle-change-requests/"]'));
        self::assertSelectorTextContains('nav.admin-pagination', 'of 2');
        self::assertSelectorExists('nav.admin-pagination a[href="/admin/puzzle-change-requests?tab=rejected&page=2"]');
        // The page box keeps the tab
        self::assertSelectorExists('nav.admin-pagination form input[type="hidden"][name="tab"][value="rejected"]');
        self::assertSelectorExists('nav.admin-pagination input[name="page"][max="2"][value="1"]');

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests?tab=rejected&page=2');
        self::assertCount(1, $crawler->filter('.list-group a[href^="/admin/puzzle-change-requests/"]'));

        // A page past the end shows the last one
        $browser->request('GET', '/admin/puzzle-change-requests?tab=rejected&page=99');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav.admin-pagination input[name="page"][value="2"]');
    }

    public function testTheMergeRequestsTabIsSplitIntoPagesWithAPageBox(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // The fixtures hold one merge request, a pending one
        self::copyRow($browser, 'puzzle_merge_request', PuzzleReportFixture::MERGE_REQUEST_PENDING, GetPuzzleMergeRequests::PAGE_SIZE);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests');
        self::assertResponseIsSuccessful();
        self::assertCount(GetPuzzleMergeRequests::PAGE_SIZE, $crawler->filter('.list-group a[href^="/admin/puzzle-merge-requests/"]'));
        self::assertSelectorExists('nav.admin-pagination a[href="/admin/puzzle-merge-requests?tab=pending&page=2"]');

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests?tab=pending&page=2');
        self::assertCount(1, $crawler->filter('.list-group a[href^="/admin/puzzle-merge-requests/"]'));
    }

    public function testAShortListHasNoPager(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-change-requests');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('nav.admin-pagination');
    }

    /**
     * Copies a fixture row $copies times under new ids - every column as it is, only the id is new.
     */
    private static function copyRow(KernelBrowser $browser, string $table, string $id, int $copies): void
    {
        $connection = $browser->getContainer()->get(Connection::class);
        /** @var list<string> $columns */
        $columns = $connection->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table AND column_name <> 'id' ORDER BY ordinal_position",
            ['table' => $table],
        );
        $list = implode(', ', array_map(static fn (string $column): string => '"' . $column . '"', $columns));

        $connection->executeStatement(
            "INSERT INTO {$table} (id, {$list}) SELECT gen_uuid_v7(), {$list} FROM {$table}, generate_series(1, :copies) WHERE id = :id",
            ['id' => $id, 'copies' => $copies],
        );
    }
}
