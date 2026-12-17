<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCompetitionParticipantsForManagement;
use SpeedPuzzling\Web\Query\GetCompetitionRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetCompetitionRoundsTest extends KernelTestCase
{
    /**
     * The badges beside a person stand by the rounds' start, whatever order the rows were written in: without an ORDER BY
     * any UPDATE of a round could swap them
     *
     * @param list<string> $expected
     */
    #[DataProvider('provideStarts')]
    public function testTheRoundsOfAPersonStandByTheirStart(string $qualification, string $final, array $expected): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $participantId = CompetitionParticipantFixture::PARTICIPANT_CONNECTED;

        $database->delete('competition_participant_round', ['participant_id' => $participantId]);
        $starts = [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION => $qualification, CompetitionRoundFixture::ROUND_WJPC_FINAL => $final];

        // The last one first, in both tables
        foreach (array_reverse($expected) as $roundId) {
            $database->update('competition_round', ['starts_at' => $starts[$roundId]], ['id' => $roundId]);
            $database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $participantId, 'round_id' => $roundId]);
        }

        $rounds = self::getContainer()->get(GetCompetitionRounds::class);

        self::assertSame($expected, $rounds->forAllCompetitionParticipants(CompetitionFixture::COMPETITION_WJPC_2024)[$participantId]);
        self::assertSame($expected, $rounds->forAllCompetitionParticipants(CompetitionFixture::COMPETITION_WJPC_2024, $expected)[$participantId], 'and with the rounds filtered');
        self::assertSame(
            $expected,
            self::getContainer()->get(GetCompetitionParticipantsForManagement::class)->byId(CompetitionFixture::COMPETITION_WJPC_2024, $participantId)->roundIds,
            'and for one person',
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideStarts(): iterable
    {
        $qualification = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
        $final = CompetitionRoundFixture::ROUND_WJPC_FINAL;

        yield 'the qualification first' => ['2026-11-01 09:00:00', '2026-11-01 14:00:00', [$qualification, $final]];
        yield 'the final first' => ['2026-11-01 14:00:00', '2026-11-01 09:00:00', [$final, $qualification]];
        yield 'both at once: by id' => ['2026-11-01 09:00:00', '2026-11-01 09:00:00', [$qualification, $final]];
    }
}
