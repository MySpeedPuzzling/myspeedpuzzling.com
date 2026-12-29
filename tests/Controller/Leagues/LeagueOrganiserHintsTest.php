<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Small words that keep a league's organiser from a wrong step: the awards night above the last week's nights, several puzzles
 * with one result, a puzzle without a picture, and "2 events" for a series of places.
 */
final class LeagueOrganiserHintsTest extends WebTestCase
{
    private const string HINT = '[data-league-awards-hint]';
    private const string OVERVIEW = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testTheLastWeekSaysToWaitForTheAwardsNight(): void
    {
        // No awards night: nothing is said anywhere
        self::assertSame([0, 0], $this->hints());
        self::assertSame(1, $this->solidPublishButtons());

        $this->awardsNight('+7 days');
        $day = TestClock::now()->modify('+7 days')->format('j M');
        // Once above the nights of week 5, on the overview and on the weeks page
        self::assertSame([1, 1], $this->hints());
        $hint = $this->browser->getCrawler()->filter('[data-league-week] ' . self::HINT);
        self::assertStringContainsString($day, $hint->text());
        self::assertStringContainsString("To keep the winners a surprise, publish the last week's results only then.", $hint->text());
        // No solid "Check and publish" beside it
        self::assertSame(0, $this->solidPublishButtons());

        // A night of an earlier week gives nothing away: it is published as always, with the solid button
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => LeagueFixture::round('a', 'competitive', 4)]);
        self::assertSame([1, 1], $this->hints());
        self::assertSame(1, $this->solidPublishButtons());

        // Published: nothing left to keep
        $this->database->executeStatement(
            'UPDATE competition_round SET results_published_at = :now WHERE id IN (SELECT round_id FROM league_week_round lwr INNER JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :league AND lw.position = 5)',
            ['now' => TestClock::sqlParameter(), 'league' => LeagueFixture::LEAGUE_PAIRS],
        );
        self::assertSame([0, 0], $this->hints());
    }

    public function testOnTheAwardsDayTheResultsArePublished(): void
    {
        $this->awardsNight('+0 days');

        self::assertSame([0, 0], $this->hints());
        self::assertSame(1, $this->solidPublishButtons());
    }

    /**
     * The server's clock says 12:00 UTC on the day before
     */
    #[TestWith(['Pacific/Noumea', 1], 'an hour before midnight there')]
    #[TestWith(['Pacific/Auckland', 0], 'an hour after it')]
    public function testTheAwardsDayComesAtMidnightWhereTheNightsAre(string $timezone, int $hints): void
    {
        $this->database->executeStatement(
            'UPDATE competition_round SET timezone = :timezone WHERE id IN (SELECT lwr.round_id FROM league_week_round lwr INNER JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :league)',
            ['timezone' => $timezone, 'league' => LeagueFixture::LEAGUE_PAIRS],
        );
        $this->awardsNight('+1 day');

        self::assertSame([$hints, $hints], $this->hints());
    }

    public function testAnotherLeaguesAwardsNightIsNotThisOnes(): void
    {
        // The night is the last one of another league too, and only that league has an awards night
        $lastWeek = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO league_week (id, league_id, position, name, starts_on, counts) VALUES (:id, :league, 98, NULL, NULL, true)',
            ['id' => $lastWeek, 'league' => LeagueFixture::LEAGUE_QUIET_PINES],
        );
        $this->database->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id) VALUES (:id, :week, :round)',
            ['id' => Uuid::uuid7()->toString(), 'week' => $lastWeek, 'round' => LeagueFixture::round('a', 'competitive', 5)],
        );
        $this->awardsNight('+7 days', LeagueFixture::LEAGUE_QUIET_PINES, 99);

        self::assertSame([0, 0], $this->hints());
    }

    public function testSeveralPuzzlesWithOneResultAskWhetherEveryoneSolvesThemAll(): void
    {
        $night = LeagueFixture::round('a', 'competitive', 5);
        $address = '/en/manage-round-puzzles/' . $night;

        // Pick 1 of 3: nothing to ask
        $this->browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-round-one-result-hint]');

        $this->database->executeStatement("UPDATE competition_round SET puzzle_format = 'total', puzzles_to_solve = NULL WHERE id = :id", ['id' => $night]);
        $this->browser->request('GET', $address);
        self::assertSelectorTextSame('[data-round-one-result-hint]', 'This round has 3 puzzles. As it is set now, everyone solves all of them. If each team solves only some, choose “Pick some of them”.');

        // Outside a league it is an ordinary round of several puzzles
        $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id = :id', ['id' => $night]);
        $this->browser->request('GET', $address);
        self::assertSelectorNotExists('[data-round-one-result-hint]');
    }

    public function testAPuzzleWithoutAPictureOffersToAddOne(): void
    {
        $night = LeagueFixture::round('a', 'competitive', 5);
        /** @var list<string> $puzzles */
        $puzzles = $this->database->fetchFirstColumn('SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :id ORDER BY puzzle_id', ['id' => $night]);
        self::assertCount(3, $puzzles);
        [$withPicture, $without, $secret] = $puzzles;
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => 'box.jpg', 'id' => $withPicture]);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = :until WHERE id = :id', ['until' => TestClock::now()->modify('+7 days')->format('Y-m-d H:i:s'), 'id' => $secret]);
        $this->database->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = true, reveal_mode = :manual WHERE puzzle_id = :id', ['manual' => 'manual', 'id' => $secret]);

        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . $night);
        self::assertResponseIsSuccessful();
        $links = $page->filter('[data-round-puzzle-add-picture]');
        $addresses = $links->each(static fn ($link): string => (string) $link->attr('href'));
        sort($addresses);
        self::assertSame(["/en/puzzle/{$without}/suggest-change?field=photo", "/en/puzzle/{$secret}/suggest-change?field=photo"], $addresses);
        self::assertSame('modal-frame', $links->attr('data-turbo-frame'));
        // Only the one the whole site hides waits for its reveal
        self::assertCount(1, $page->filter('[data-round-puzzle-picture-waits]'));

        // Both open for the organiser, also the secret one
        foreach ($addresses as $address) {
            $this->browser->request('GET', $address);
            self::assertResponseIsSuccessful();
        }
    }

    public function testASeriesOfPlacesCountsEventsAndNotDates(): void
    {
        $page = $this->browser->request('GET', '/en/you-organize');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('2 events', $page->filter('[data-organized-id="' . LeagueFixture::SERIES_BROOKFIELD . '"] [data-organized-facts]')->text());

        // One day each: dates, as before
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', '/en/you-organize');
        self::assertStringContainsString('2 dates', $page->filter('[data-organized-id="' . CompetitionSeriesFixture::SERIES_EJJ . '"] [data-organized-facts]')->text());
    }

    /**
     * How often the overview and the weeks page say it
     *
     * @return array{int, int}
     */
    private function hints(): array
    {
        $counts = [];

        foreach ([self::OVERVIEW, self::OVERVIEW . '/weeks'] as $address) {
            $counts[] = $this->browser->request('GET', $address)->filter(self::HINT)->count();
            self::assertResponseIsSuccessful();
        }

        return [$counts[0], $counts[1]];
    }

    private function solidPublishButtons(): int
    {
        $count = $this->browser->request('GET', self::OVERVIEW)->filter('.btn-primary[data-league-results-desk]')->count();
        self::assertResponseIsSuccessful();

        return $count;
    }

    private function awardsNight(string $when, string $league = LeagueFixture::LEAGUE_PAIRS, int $position = 6): void
    {
        $this->database->executeStatement(
            'INSERT INTO league_week (id, league_id, position, name, starts_on, counts) VALUES (:id, :league, :position, :name, :day, false)',
            ['id' => Uuid::uuid7()->toString(), 'league' => $league, 'position' => $position, 'name' => 'Awards night', 'day' => TestClock::now()->modify($when)->format('Y-m-d')],
        );
    }
}
