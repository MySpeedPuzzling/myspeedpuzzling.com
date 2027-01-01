<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PlayerStatisticsControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
    }

    /**
     * Every ?month=&year= period used to be crawled as its own noindex URL (a crawl trap):
     * the page is noindex, nofollow and every link to a statistics page is rel="nofollow".
     */
    public function testPageIsNoindexNofollowAndSoAreLinksToIt(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?month=6&year=2024');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        // The player header's tab (the period is a Live switch now - buttons, no links to crawl)
        $links = $crawler->filter('a[href^="/en/player-statistics/"]');
        self::assertGreaterThanOrEqual(1, $links->count());
        self::assertSame(array_fill(0, $links->count(), 'nofollow'), $links->each(static fn (Crawler $link): null|string => $link->attr('rel')));
    }

    public function testMenuLinkToOwnStatisticsIsNofollow(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();

        // The signed-in user menu and the player header
        $links = $crawler->filter('a[href="/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '"]');
        self::assertGreaterThanOrEqual(2, $links->count());
        self::assertSame(array_fill(0, $links->count(), 'nofollow'), $links->each(static fn (Crawler $link): null|string => $link->attr('rel')));
    }

    public function testNonsensicalYearRedirectsToCanonicalUrl(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?month=6&year=783');

        $this->assertResponseRedirects('/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
    }

    public function testMonthWithoutYearRedirectsToCanonicalUrl(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?month=6');

        $this->assertResponseRedirects('/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
    }

    public function testValidPeriodIsNotRedirected(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?month=6&year=2024');

        $this->assertResponseIsSuccessful();
    }

    public function testShowAllIsNotRedirected(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?show-all=1');

        $this->assertResponseIsSuccessful();
    }

    public function testPageWithoutPeriodOpensOnNewestResultMonthWhenCurrentMonthIsEmpty(): void
    {
        $browser = self::createClient();

        // The frozen clock is in October 2026; the twins' newest result is from 4 September 2026 (R4-14)
        $crawler = $browser->request('GET', '/en/player-statistics/' . DuplicateResultsFixture::PLAYER_TWINS);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('September 2026', $crawler->filter('[data-testid="period-picker"]')->text());
    }

    public function testPageWithoutPeriodSkipsAMonthWithOnlySuspiciousResults(): void
    {
        $browser = self::createClient();

        // The twins' September results are all suspicious: the statistics would count nothing there
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET suspicious = true
             WHERE (player_id = :player OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:player AS UUID))))
               AND finished_at >= '2026-09-01'",
            ['player' => DuplicateResultsFixture::PLAYER_TWINS],
        );

        $crawler = $browser->request('GET', '/en/player-statistics/' . DuplicateResultsFixture::PLAYER_TWINS);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('August 2026', $crawler->filter('[data-testid="period-picker"]')->text());
        self::assertStringNotContainsString('Zilch', $crawler->text());
    }

    public function testPageWithoutPeriodStaysOnCurrentMonthWhenItHasResults(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('October 2026', $crawler->filter('[data-testid="period-picker"]')->text());
    }

    public function testExplicitEmptyMonthOffersAddingATimeToAPlayerWithResults(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, DuplicateResultsFixture::PLAYER_TWINS);

        $crawler = $browser->request('GET', '/en/player-statistics/' . DuplicateResultsFixture::PLAYER_TWINS . '?month=10&year=2026');

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('Add your first solve', $crawler->text());
        self::assertGreaterThan(0, $crawler->filter('a[href="/en/puzzle-add"]')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), 'Add a solve'))->count());
    }

    /**
     * "How fast" moved here from the profile: the average time by month and the skill tier for members, the rating for
     * everybody, after everything the period changes (docs/features/player-statistics.md)
     */
    public function testAMemberReadsHowFastUnderThePeriodAndNobodyElseDoes(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?show-all=1');

        $this->assertResponseIsSuccessful();
        // Outside the component of the period: another month neither changes it nor asks for it again
        self::assertCount(1, $crawler->filter('#how-fast'));
        self::assertCount(0, $crawler->filter('.pstats #how-fast'));
        self::assertSame('How fast', trim($crawler->filter('#how-fast h2')->first()->text()));
        self::assertGreaterThanOrEqual(2, $crawler->filter('#how-fast h3')->count());
        self::assertStringContainsString('MSP Rating', $crawler->filter('#how-fast .profile-standing-cards')->text());
        // The way there from the times of the period
        self::assertCount(1, $crawler->filter('[data-testid="to-how-fast"][href="#how-fast"]'));
        self::assertCount(0, $crawler->filter('[data-testid="statistics-rating"], .pstats-cross-link'));

        // A guest and a player without a membership: the rating before the one lock, and no chart, not even a covered one
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?show-all=1');

            self::assertCount(0, $crawler->filter('#how-fast, [data-testid="to-how-fast"], [data-testid="average-time-locked"]'));
            self::assertStringContainsString('MSP Rating', $crawler->filter('[data-testid="statistics-rating"] + [data-testid="statistics-upsell"]')->previousAll()->first()->text());
            self::assertStringNotContainsString('Skill tier', $crawler->filter('[data-testid="statistics-rating"]')->text());
            self::assertStringContainsString('Skill tier', $crawler->filter('[data-testid="statistics-upsell"]')->text());
            // The way to Insights stays the owner's last line
            self::assertCount($viewer === null ? 0 : 1, $crawler->filter('.pstats-cross-link'));
        }
    }

    #[TestWith(['ranking_opted_out', 'feature-ranking'])]
    #[TestWith(['is_private', null])]
    public function testOnlyTheOwnerReadsWhyThereIsNoRating(string $column, null|string $wayBack): void
    {
        $browser = self::createClient();
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        PlayerProfileRenderCharacterizationTest::ratingsWorld();
        $database->executeStatement("UPDATE player SET {$column} = true WHERE id = ?", [PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $reasons = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR)->filter('[data-testid="statistics-rating"]');
        self::assertCount(2, $reasons->filter('.card'));
        self::assertMatchesRegularExpression('/"outOfRankings":"(opted_out|private)"/', html_entity_decode((string) $browser->getResponse()->getContent()));
        self::assertStringNotContainsString('#', $reasons->text());
        self::assertCount($wayBack === null ? 0 : 2, $reasons->filter('a[href$="#feature-ranking"]'));

        // Nobody else, not even in the component's props
        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES, null] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
            self::assertCount(0, $crawler->filter('.profile-standing-cards'));
            self::assertDoesNotMatchRegularExpression('/"outOfRankings":"(opted_out|private)"/', html_entity_decode((string) $browser->getResponse()->getContent()));
        }
    }

    public function testAPlayerWithoutAResultHasNoHowFast(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :player OR (team::jsonb -> \'puzzlers\') @> jsonb_build_array(jsonb_build_object(\'player_id\', CAST(:player AS UUID)))', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $crawler = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#how-fast, [data-testid="statistics-rating"], .pstats-cross-link'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMalformedQueries(): array
    {
        // Payloads vulnerability scanners sent to production - each used to answer 400 (logged as an error)
        return [
            'SQL injection in show-all' => ["show-all=1' AND 1=1 UNION SELECT NULL-- -"],
            'template injection in year' => ['year=${903093104+922406280}'],
            'quote after the month' => ["month=1'&year=2025"],
            'quote after the year' => ['year=2025"'],
            'array instead of a value' => ['year[]=2024'],
        ];
    }

    #[DataProvider('provideMalformedQueries')]
    public function testMalformedQueryRedirectsToCanonicalUrl(string $query): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR . '?' . $query);

        $this->assertResponseRedirects('/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
    }
}
