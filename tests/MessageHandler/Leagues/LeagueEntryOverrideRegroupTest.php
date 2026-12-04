<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportApplier;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;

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
