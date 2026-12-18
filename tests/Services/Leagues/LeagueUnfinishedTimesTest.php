<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueUnfinishedTimes;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringModes;
use SpeedPuzzling\Web\Services\Leagues\Rules\Scoring\TotalTimeScoring;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What a result that did not finish counts as in the league (results desk "counts as 1:37:10 in the league"): the
 * line the desk's script extends is the league's own week value for every count - for every registered scoring mode,
 * with and without a penalty per missing piece - and the desk of a league night carries it.
 */
final class LeagueUnfinishedTimesTest extends WebTestCase
{
    use LeagueCalculatorTesting;

    public function testTheLineIsTheLeaguesOwnWeekValueForEveryCount(): void
    {
        $modes = 0;

        foreach (self::getContainer()->get(LeagueScoringModes::class)->all() as $scoring) {
            foreach ([0, 10, 45] as $penalty) {
                $rules = self::rules($scoring, penalty: $penalty);
                $line = LeagueUnfinishedTimes::of($rules, 21);

                if ($line === null) {
                    continue;
                }

                $modes++;

                foreach ([1, 2, 43, 457, 4999] as $missing) {
                    foreach ([1, 300, 4999] as $placed) {
                        self::assertSame(
                            LeagueUnfinishedTimes::weekValue($rules, 21, $missing, $placed),
                            $line['baseSeconds'] + $line['secondsPerPiece'] * $missing,
                            sprintf('%s, %d s per piece, %d missing, %d placed', $scoring->key(), $penalty, $missing, $placed),
                        );
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(2, $modes, 'total time with a penalty at least');

        // 21 minutes, 10 s per missing piece: 457 missing of 500 count as 1:37:10
        $herRules = self::rules(new TotalTimeScoring(), penalty: 10);
        self::assertSame(['baseSeconds' => 1260, 'secondsPerPiece' => 10], LeagueUnfinishedTimes::of($herRules, 21));
        self::assertSame(5830, LeagueUnfinishedTimes::weekValue($herRules, 21, 457, 43));

        // No penalty per missing piece: the league gives an unfinished result no time of its own to say
        self::assertNull(LeagueUnfinishedTimes::of(self::rules(new TotalTimeScoring()), 21));
    }

    public function testTheDeskOfALeagueNightCarriesWhatItCountsAs(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $round = LeagueFixture::round('b', 'competitive', 5);
        $desk = '/en/manage-round-results/' . $round;
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // No penalty per missing piece yet: nothing to say
        $browser->request('GET', $desk);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('leagueUnfinished', (string) $browser->getResponse()->getContent());
        self::assertSame([], self::getContainer()->get(LeagueUnfinishedTimes::class)->forRound($round, 90));

        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules::jsonb, '{penaltySecondsPerPiece}', '10')::jsonb WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);

        self::assertSame(
            [['name' => LeagueFixture::LEAGUE_PAIRS_NAME, 'baseSeconds' => 5400, 'secondsPerPiece' => 10]],
            self::getContainer()->get(LeagueUnfinishedTimes::class)->forRound($round, 90),
        );
        // A round without a limit: an unfinished result has no time anywhere
        self::assertSame([], self::getContainer()->get(LeagueUnfinishedTimes::class)->forRound($round, null));

        $page = $browser->request('GET', $desk);
        $state = json_decode((string) $page->filter('[data-results-desk-state-value]')->attr('data-results-desk-state-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame([['name' => LeagueFixture::LEAGUE_PAIRS_NAME, 'baseSeconds' => 5400, 'secondsPerPiece' => 10]], $state['leagueUnfinished'] ?? null);
        // Pieces missing from a finished puzzle cost nothing in this league: no box for them on the desk
        self::assertArrayNotHasKey('leaguePenalisedMissing', $state);

        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules::jsonb, '{penaliseFinishedMissing}', 'true')::jsonb WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertTrue(self::getContainer()->get(LeagueUnfinishedTimes::class)->penalisesFinishedMissing($round));
        $page = $browser->request('GET', $desk);
        $state = json_decode((string) $page->filter('[data-results-desk-state-value]')->attr('data-results-desk-state-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertTrue($state['leaguePenalisedMissing'] ?? null);
        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules::jsonb, '{penaliseFinishedMissing}', 'false')::jsonb WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);

        // What the desk says is what the league's table counts, with the pieces the desk counts against: a pick night
        // (the chosen 1000-piece puzzle, 900 placed: 100 missing) and a one-puzzle night (the round's 6000 pieces, 5957
        // placed: 43 missing) - 5400 + 10 s per missing piece
        $pick = $database->fetchAllAssociative('SELECT id, result_puzzles FROM competition_team WHERE round_id = :round ORDER BY id', ['round' => $round]);
        $unfinished = null;

        foreach ($pick as $team) {
            self::assertIsString($team['result_puzzles']);
            $puzzles = json_decode($team['result_puzzles'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($puzzles);
            self::assertIsArray($puzzles[0] ?? null);
            $pieces = $database->fetchOne('SELECT p.pieces_count FROM competition_round_puzzle crp JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.id = :id', ['id' => $puzzles[0]['roundPuzzleId']]);

            if ($pieces === 1000) {
                $database->executeStatement('UPDATE competition_team SET result_seconds = NULL, result_pieces_placed = 900, result_puzzles = :puzzles WHERE id = :id', [
                    'puzzles' => json_encode([['roundPuzzleId' => $puzzles[0]['roundPuzzleId'], 'done' => false, 'piecesPlaced' => 900]], JSON_THROW_ON_ERROR),
                    'id' => $team['id'],
                ]);
                $unfinished = $team['id'];
                break;
            }
        }

        self::assertNotNull($unfinished, 'a team of the pick night chose the 1000-piece puzzle');
        $onePuzzle = LeagueFixture::round('b', 'competitive', 2);
        self::assertSame(6000, $database->fetchOne('SELECT SUM(p.pieces_count) FROM competition_round_puzzle crp JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = :round', ['round' => $onePuzzle]));
        $database->executeStatement('UPDATE competition_team SET result_seconds = NULL, result_pieces_placed = 5957 WHERE id = (SELECT id FROM competition_team WHERE round_id = :round ORDER BY id LIMIT 1)', ['round' => $onePuzzle]);

        $counted = [];

        foreach (self::getContainer()->get(LeagueReader::class)->organiserView(LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)->result->tables as $table) {
            foreach ($table->rows as $row) {
                foreach ($row->cells as $cell) {
                    if (in_array($cell->roundId, [$round, $onePuzzle], true)) {
                        $counted[$cell->roundId][] = $cell->value;
                    }
                }
            }
        }

        self::assertContains(5400 + 10 * 100, $counted[$round] ?? []);
        self::assertContains(5400 + 10 * 43, $counted[$onePuzzle] ?? []);
    }
}
