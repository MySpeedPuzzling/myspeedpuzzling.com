<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportApplier;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * A league's entry override follows a pair the participants import / sheet regroups into another team of the round;
 * it goes only when the team goes without its people forming another one (docs/features/leagues/README.md "Who is
 * which team").
 */
final class LeagueEntryOverrideRegroupTest extends LeagueHandlerTestCase
{
    public function testARegroupedPairKeepsItsOverride(): void
    {
        $entries = $this->entriesOf(LeagueFixture::TEAM_B_OWLS_KIM_4);
        self::assertCount(2, $entries);

        $this->apply(new ParticipantImportOperations(
            newTeams: [['key' => 'n:owls', 'roundId' => LeagueFixture::round('b', 'relaxed', 4), 'name' => null]],
            entryTeams: array_map(static fn (string $entryId): array => ['entryId' => $entryId, 'team' => 'n:owls'], $entries),
            deletedTeams: [LeagueFixture::TEAM_B_OWLS_KIM_4],
        ));

        $teamId = $this->connection->fetchOne('SELECT team_id FROM league_entry_link WHERE id = :id', ['id' => LeagueFixture::ENTRY_LINK_OWLS_KIM]);
        self::assertIsString($teamId);
        self::assertNotSame(LeagueFixture::TEAM_B_OWLS_KIM_4, $teamId);
        self::assertSame($entries, $this->entriesOf($teamId), 'the same people, another team');
    }

    public function testATeamThatHasAnOverrideOfItsOwnKeepsIt(): void
    {
        /** @var false|string $otherId */
        $otherId = $this->connection->fetchOne(
            'SELECT id FROM competition_team WHERE round_id = (SELECT round_id FROM competition_team WHERE id = :owls) AND id <> :owls ORDER BY id LIMIT 1',
            ['owls' => LeagueFixture::TEAM_B_OWLS_KIM_4],
        );
        self::assertIsString($otherId);
        $this->messageBus->dispatch(new LinkLeagueEntry(LeagueFixture::LEAGUE_PAIRS, RoundEntryRef::team($otherId), LeagueFixture::ENTRANT_LAZY_EDGES));
        $this->clear();

        // The Owls' people join that team: one override per team per league - the team's own stays, the Owls' goes
        $this->apply(new ParticipantImportOperations(
            entryTeams: array_map(static fn (string $entryId): array => ['entryId' => $entryId, 'team' => 't:' . $otherId], $this->entriesOf(LeagueFixture::TEAM_B_OWLS_KIM_4)),
            deletedTeams: [LeagueFixture::TEAM_B_OWLS_KIM_4],
        ));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entry_link WHERE id = :id', ['id' => LeagueFixture::ENTRY_LINK_OWLS_KIM]));
        self::assertSame(LeagueFixture::ENTRANT_LAZY_EDGES, $this->connection->fetchOne('SELECT entrant_id FROM league_entry_link WHERE team_id = :team', ['team' => $otherId]));
    }

    public function testATeamDeletedWithoutItsPeopleRegroupedTakesItsOverride(): void
    {
        $this->apply(new ParticipantImportOperations(deletedTeams: [LeagueFixture::TEAM_B_OWLS_KIM_4]));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entry_link WHERE id = :id', ['id' => LeagueFixture::ENTRY_LINK_OWLS_KIM]));
    }

    private function apply(ParticipantImportOperations $operations): void
    {
        self::getContainer()->get(ParticipantImportApplier::class)->applyOperations(LeagueFixture::VENUE_B, $operations);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /**
     * @return list<string>
     */
    private function entriesOf(string $teamId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM competition_participant_round WHERE team_id = :team ORDER BY id', ['team' => $teamId]);

        return $ids;
    }
}
