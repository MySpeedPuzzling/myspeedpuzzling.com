<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use Doctrine\DBAL\Connection;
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
    }
}
