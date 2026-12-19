<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * A ranking over time's public surfaces cost the same number of statements for 3 people as for 2,000 people over 100
 * events (docs/features/leagues/ranking.md "Budgets") - the table is one statement, a person's lines one more when opened.
 */
final class RankingPagesQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;
    use WithRankingData;

    public function testTheCostDoesNotGrowWithThePeople(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('rkb_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/ranking-budget-test')));
        $data = $this->rankingData();
        $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900, 'Zoe Field' => 2000]);
        $ranking = $data->ranking();
        $page = $data->published($ranking);
        $small = $this->costs($browser, $page);

        $this->fill($ranking);
        self::getContainer()->get(LeagueSnapshots::class)->changed($ranking);
        self::assertSame(2003, $data->database->fetchOne('SELECT COUNT(*) FROM league_ranking_person WHERE league_id = :id', ['id' => $ranking]));
        $browser->getCookieJar()->clear();

        self::assertSame($small, $this->costs($browser, $page));
        self::assertSame(['cold' => 2, 'warm' => 1, 'lines' => 3, 'signed in' => 6], $small);
    }

    /**
     * @return array<string, int>
     */
    private function costs(KernelBrowser $browser, string $page): array
    {
        $costs = ['cold' => $this->measure($browser, $page), 'warm' => $this->measure($browser, $page)];
        $lines = (string) $browser->getCrawler()->filter('[data-ranking-rows] turbo-frame')->first()->attr('src');
        $costs['lines'] = $this->measure($browser, $lines);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->measure($browser, $page);
        $costs['signed in'] = $this->measure($browser, $page);

        return $costs;
    }

    /**
     * 100 events of one individual round each, 2,000 people, everybody at every 10th event - 20,000 lines as the
     * calculation writes them (making them here would spend the test's memory on the debug records of 20,000 inserts).
     */
    private function fill(string $rankingId): void
    {
        $database = $this->rankingData()->database;
        $database->executeStatement(<<<'SQL'
INSERT INTO competition (id, name, slug, organization_id, approved_at, created_at, date_from, date_to, location_country_code)
SELECT gen_uuid_v7(), 'Event ' || n, 'budget-event-' || n, :organization, day, day, day::date, day::date, 'cz'
FROM (SELECT n, TIMESTAMP '2024-11-01 10:00:00' + make_interval(days => n * 7) AS day FROM generate_series(1, 100) n) events
SQL, ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $database->executeStatement(<<<'SQL'
INSERT INTO competition_round (id, competition_id, name, slug, starts_at, minutes_limit, category, results_published_at)
SELECT gen_uuid_v7(), c.id, 'Final', 'final-' || c.slug, c.created_at, 60, 'solo', c.created_at FROM competition c WHERE c.slug LIKE 'budget-event-%'
SQL);
        $database->executeStatement(<<<'SQL'
INSERT INTO competition_participant (id, name, source, competition_id)
SELECT gen_uuid_v7(), 'Person ' || p, 'imported', c.id
FROM competition c CROSS JOIN generate_series(1, 2000) p
WHERE c.slug LIKE 'budget-event-%' AND p % 10 = CAST(substring(c.slug FROM 14) AS int) % 10
SQL);
        $database->executeStatement(<<<'SQL'
INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_pieces_placed, result_did_not_start, result_entered_at)
SELECT gen_uuid_v7(), cp.id, cr.id, 1000 + (row_number() OVER (PARTITION BY cr.id ORDER BY cp.name))::int, NULL, false, cr.starts_at
FROM competition_participant cp INNER JOIN competition_round cr ON cr.competition_id = cp.competition_id
WHERE cr.slug LIKE 'final-budget-event-%'
SQL);
        $database->executeStatement(<<<'SQL'
INSERT INTO league_ranking_person (id, name, created_at, account_by_organiser, league_id)
SELECT gen_uuid_v7(), 'Person ' || p, TIMESTAMP '2026-10-01 10:00:00', false, :league FROM generate_series(1, 2000) p
SQL, ['league' => $rankingId]);
        $database->executeStatement(<<<'SQL'
INSERT INTO league_ranking_point (id, name, name_key, day, points, events, place, field_size, unfinished, matched_by, person_id, league_id, round_id, entry_id)
SELECT gen_uuid_v7(), cp.name, lower(cp.name), cr.starts_at::date, e.result_seconds, 1, 1, 200, false, 'name', rp.id, rp.league_id, cr.id, e.id
FROM competition_participant_round e
INNER JOIN competition_round cr ON cr.id = e.round_id
INNER JOIN competition_participant cp ON cp.id = e.participant_id
INNER JOIN league_ranking_person rp ON rp.league_id = :league AND rp.name = cp.name
WHERE cr.slug LIKE 'final-budget-event-%'
SQL, ['league' => $rankingId]);
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $this->queryCount($browser);
    }
}
