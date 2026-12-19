<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;

/**
 * "A new week of its own" on the add nights page (docs/features/leagues/moving-divisions.md Part 5,
 * `LeagueRoundToAdd::$newWeek`): one new week for the night, whatever divisions it is added for, never a make-up, last
 * in the season; a week chosen too is refused.
 */
final class LeagueNightOfItsOwnWeekTest extends LeagueHandlerTestCase
{
    public function testANightAddedForTwoDivisionsGetsOneNewWeek(): void
    {
        $weeksBefore = $this->rows('SELECT COUNT(*) FROM league_week WHERE league_id = :league', ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $round = OfficialResultsFixture::ROUND_PAIRS;

        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($round, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE), newWeek: true),
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($round, LeagueFixture::LEAGUE_DIVISION_RELAXED), newWeek: true),
        ], null));

        self::assertSame($weeksBefore + 1, $this->rows('SELECT COUNT(*) FROM league_week WHERE league_id = :league', ['league' => LeagueFixture::LEAGUE_PAIRS]));
        // Both rows in the one new week, regular nights
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_week_round WHERE round_id = :round AND make_up = false', ['round' => $round]));
        self::assertSame(1, $this->rows('SELECT COUNT(DISTINCT week_id) FROM league_week_round WHERE round_id = :round', ['round' => $round]));
        $weekId = $this->connection->fetchOne('SELECT week_id FROM league_week_round WHERE round_id = :round LIMIT 1', ['round' => $round]);
        self::assertNotContains($weekId, array_map(LeagueFixture::week(...), range(1, 5)));
    }

    public function testANewWeekAndAChosenWeekTogetherAreRefused(): void
    {
        $this->expectException(LeagueInputRefused::class);

        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(OfficialResultsFixture::ROUND_PAIRS, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE), LeagueFixture::week(1), newWeek: true),
        ], null));
    }
}
