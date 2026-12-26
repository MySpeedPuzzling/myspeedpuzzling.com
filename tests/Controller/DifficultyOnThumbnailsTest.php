<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\ActivityCalendar;
use SpeedPuzzling\Web\Component\LadderTable;
use SpeedPuzzling\Web\Component\MarketplaceListing;
use SpeedPuzzling\Web\Component\RecentActivity;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The difficulty tier on the corner of puzzle thumbnails (_difficulty_corner.html.twig via ResolveDifficultyTiers):
 * every listed puzzle for a member, nothing for a free player or a guest - the viewer decides.
 */
final class DifficultyOnThumbnailsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;

    public function testRecentActivity(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $crawler = $this->component(RecentActivity::class, ['limit' => 20], $viewer);
            $rows = $crawler->filter('tr[id^="activity-"]');

            self::assertGreaterThan(0, $rows->count());
            $this->assertCorners($isMember ? $rows->count() : 0, $crawler, $viewer);

            if ($isMember) {
                self::assertNotSame([], $this->ratedCorners($crawler), 'Some fixture puzzles are rated');
            }
        }
    }

    public function testLadder(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $crawler = $this->component(LadderTable::class, ['type' => 'solo', 'piecesCount' => 500, 'limit' => 10], $viewer);
            $rows = $crawler->filter('.times-list tbody tr');

            self::assertGreaterThan(0, $rows->count());
            $this->assertCorners($isMember ? $rows->count() : 0, $crawler, $viewer);
        }
    }

    public function testMarketplaceCards(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $crawler = $this->component(MarketplaceListing::class, [], $viewer);
            $cards = $crawler->filter('[id^="marketplace-listing-"]');

            self::assertGreaterThan(0, $cards->count());
            $this->assertCorners($isMember ? $cards->count() : 0, $crawler, $viewer);

            // None of the found puzzles is measured yet: a member sees that too, on the picture like everywhere
            $crawler = $this->component(MarketplaceListing::class, ['search' => 'Puzzle 12'], $viewer);
            self::assertGreaterThan(0, $crawler->filter('[id^="marketplace-listing-"]')->count());
            $this->assertCorners($isMember ? $crawler->filter('[id^="marketplace-listing-"]')->count() : 0, $crawler, $viewer);
            self::assertSame([], array_filter($this->ratedCorners($crawler), static fn (string $name): bool => !str_ends_with($name, '(estimated)')), 'the search finds no measured puzzle');
        }
    }

    /**
     * The starting view's rows (All time: no window to seed) and the results of a filter - a member also sees that a
     * puzzle has no difficulty yet
     */
    public function testPuzzleDatabaseRows(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $browser = $this->browser($viewer);

            foreach (['/en/puzzle?period=all-time' => '.popular-row', '/en/puzzle/500-pieces' => '.puzzle-list-item'] as $url => $row) {
                $rows = $browser->request('GET', $url)->filter($row . '.puzzle-row');
                self::assertResponseIsSuccessful();

                self::assertGreaterThan(0, $rows->count(), $url);
                $this->assertCorners($isMember ? $rows->count() : 0, $rows, $viewer);
                self::assertCount(0, $rows->filter('.bi-lock, .bi-lock-fill, .ci-lock'), 'No lock for anybody');
            }

            self::ensureKernelShutdown();
        }
    }

    /**
     * The rows of a library, on the owner's page and on somebody else's: the viewer's membership decides
     */
    public function testLibraryRows(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $rows = $this->browser($viewer)->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC)->filter('[id^="library-collection-"] > .puzzle-row');
            self::assertResponseIsSuccessful();

            self::assertCount(8, $rows);
            $this->assertCorners($isMember ? 8 : 0, $rows, $viewer);
            self::ensureKernelShutdown();
        }
    }

    /**
     * A seller's own list, on the picture too - and nowhere else on the card
     */
    public function testSellerListCards(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $cards = $this->browser($viewer)->request('GET', '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE)->filter('.offer-card--list');
            self::assertResponseIsSuccessful();

            self::assertGreaterThan(0, $cards->count());
            $this->assertCorners($isMember ? $cards->count() : 0, $cards->filter('.offer-picture'), $viewer);
            self::assertCount(0, $cards->filter('.offer-line .diff-icon'));
            self::ensureKernelShutdown();
        }
    }

    /**
     * One puzzle alone in its result's window: not rated yet is said too
     */
    public function testAResultOfAPuzzleNotRatedYet(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $browser = $this->browser($viewer);
            $browser->getContainer()->get(Connection::class)->executeStatement('DELETE FROM puzzle_difficulty');
            $picture = $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_01)->filter('.pr-puzzle-image');
            self::assertResponseIsSuccessful();

            self::assertCount(1, $picture);
            $this->assertCorners($isMember ? 1 : 0, $picture, $viewer);
            self::assertSame([], $this->ratedCorners($picture));
            self::ensureKernelShutdown();
        }
    }

    public function testActivityCalendarSelectedDay(): void
    {
        $finishedAt = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COALESCE(finished_at, tracked_at) FROM puzzle_solving_time WHERE player_id = :player ORDER BY tracked_at DESC LIMIT 1',
            ['player' => self::FREE],
        );
        self::assertIsString($finishedAt);
        $day = new DateTimeImmutable($finishedAt);
        self::ensureKernelShutdown();

        foreach ($this->viewers() as $viewer => $isMember) {
            $crawler = $this->component(ActivityCalendar::class, [
                'playerId' => self::FREE,
                'year' => (int) $day->format('Y'),
                'month' => (int) $day->format('n'),
                'selectedDay' => $day->format('Y-m-d'),
            ], $viewer);
            $solves = $crawler->filter('[data-testid="calendar-day-results"] > li a.puzzle-row-picture');

            self::assertGreaterThan(0, $solves->count());
            $this->assertCorners($isMember ? $solves->count() : 0, $solves, $viewer);
            $this->assertCorners($isMember ? $solves->count() : 0, $crawler, $viewer);
        }
    }

    public function testRoundResultsShowTheTierOnlyOnARevealedPicture(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $browser = $this->browser($viewer);
            $connection = self::getContainer()->get(Connection::class);
            $connection->executeStatement(
                "UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id",
                ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
            );
            // Of the round's two puzzles only one has a picture
            $connection->executeStatement("UPDATE puzzle SET image = 'box.jpg' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);

            $crawler = $browser->request('GET', '/en/events/wjpc-2024/results/qualification-round');
            self::assertResponseIsSuccessful();

            $this->assertCorners($isMember ? 1 : 0, $crawler, $viewer);
            self::ensureKernelShutdown();
        }
    }

    public function testResultDetail(): void
    {
        foreach ($this->viewers() as $viewer => $isMember) {
            $browser = $this->browser($viewer);

            $crawler = $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_01, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertResponseIsSuccessful();

            $this->assertCorners($isMember ? 1 : 0, $crawler->filter('.pr-puzzle'), $viewer);
            self::ensureKernelShutdown();
        }
    }

    /**
     * @return iterable<string, bool> viewer (player id, '' = guest) => is a member
     */
    private function viewers(): iterable
    {
        yield self::MEMBER => true;
        yield self::FREE => false;
        yield '' => false;
    }

    private function browser(string $viewer): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();

        if ($viewer !== '') {
            TestingLogin::asPlayer($browser, $viewer);
        }

        return $browser;
    }

    /**
     * @param class-string $component
     * @param array<string, mixed> $props
     */
    private function component(string $component, array $props, string $viewer): Crawler
    {
        $live = $this->createLiveComponent($component, $props, $this->browser($viewer));
        $live->setRouteLocale('en');
        $crawler = $live->render()->crawler();
        self::ensureKernelShutdown();

        return $crawler;
    }

    private function assertCorners(int $expected, Crawler $crawler, string $viewer): void
    {
        self::assertCount($expected, $crawler->filter('[data-testid="difficulty-corner"]'), $viewer === '' ? 'guest' : $viewer);
    }

    /**
     * @return list<string> tier names other than "Unknown"
     */
    private function ratedCorners(Crawler $crawler): array
    {
        return array_values(array_filter(
            $crawler->filter('[data-testid="difficulty-corner"]')->each(static fn (Crawler $corner): string => (string) $corner->attr('title')),
            static fn (string $name): bool => $name !== 'Unknown',
        ));
    }
}
