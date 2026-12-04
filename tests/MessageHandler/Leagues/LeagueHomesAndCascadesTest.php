<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use SpeedPuzzling\Web\Exceptions\CompetitionSeriesHasLeagues;
use SpeedPuzzling\Web\Exceptions\OrganizationNotEmpty;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeleteCompetitionSeries;
use SpeedPuzzling\Web\Message\DeleteOrganization;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;

/**
 * A home with a league is not deleted; a round's or a participant's delete takes its league rows along (the foreign
 * keys cascade - nothing of an event knows about leagues). docs/features/leagues/README.md "Home".
 */
final class LeagueHomesAndCascadesTest extends LeagueHandlerTestCase
{
    public function testASeriesWithALeagueIsNotDeleted(): void
    {
        try {
            $this->messageBus->dispatch(new DeleteCompetitionSeries(LeagueFixture::SERIES_BROOKFIELD));
            self::fail('CompetitionSeriesHasLeagues expected');
        } catch (CompetitionSeriesHasLeagues $exception) {
            self::assertSame(1, $exception->leagueCount);
        }

        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM competition WHERE series_id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]));
        self::assertSame(21, $this->rows('SELECT COUNT(*) FROM league_week_round'));
    }

    public function testAnOrganizationWithALeagueIsNotDeleted(): void
    {
        // Riverbend has series and an event too - an organization emptied of them still has its league
        $this->connection->executeStatement('UPDATE competition_series SET organization_id = NULL WHERE organization_id = :id', ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $this->connection->executeStatement('UPDATE competition SET organization_id = NULL WHERE organization_id = :id', ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        try {
            $this->messageBus->dispatch(new DeleteOrganization(OrganizationFixture::ORGANIZATION_RIVERBEND));
            self::fail('OrganizationNotEmpty expected');
        } catch (OrganizationNotEmpty $exception) {
            self::assertSame(0, $exception->seriesCount);
            self::assertSame(0, $exception->eventCount);
            self::assertSame(1, $exception->leagueCount);
        }
    }

    public function testADeletedRoundLeavesItsWeek(): void
    {
        $round = LeagueFixture::round('b', 'relaxed', 5);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_week_round WHERE round_id = :id', ['id' => $round]));

        // Its recorded results first - a round with official results is not deleted
        $this->connection->executeStatement('DELETE FROM competition_participant_round WHERE round_id = :id', ['id' => $round]);
        $this->connection->executeStatement('DELETE FROM competition_team WHERE round_id = :id', ['id' => $round]);
        $this->messageBus->dispatch(new DeleteCompetitionRound($round, LeagueFixture::VENUE_B));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition_round WHERE id = :id', ['id' => $round]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_week_round WHERE round_id = :id', ['id' => $round]));
        self::assertSame(20, $this->rows('SELECT COUNT(*) FROM league_week_round'));
    }

    public function testADeletedParticipantLeavesItsLinks(): void
    {
        $participant = LeagueFixture::PARTICIPANT_A_SUB_SAM;
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_entrant_link WHERE participant_id = :id', ['id' => $participant]));

        $this->connection->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => $participant]);
        $this->connection->executeStatement('DELETE FROM competition_participant WHERE id = :id', ['id' => $participant]);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entrant_link WHERE participant_id = :id', ['id' => $participant]));
    }

    public function testADeletedEntryLeavesItsOverride(): void
    {
        $team = LeagueFixture::TEAM_B_OWLS_KIM_4;
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_entry_link WHERE team_id = :id', ['id' => $team]));

        $this->connection->executeStatement('DELETE FROM competition_participant_round WHERE team_id = :id', ['id' => $team]);
        $this->connection->executeStatement('DELETE FROM competition_team WHERE id = :id', ['id' => $team]);

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entry_link'));
    }
}
