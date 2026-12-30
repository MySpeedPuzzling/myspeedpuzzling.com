<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\CompetitionToolkit\TimeProposals;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\TimeProposalAnswer;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Somebody who said "I'm going" themselves plays a round that runs, and only then takes over their name of the
 * organiser's list, which has a place in the round already: the time they sent to the judge is not lost. Without a place of
 * the name's own: PlacesGoAlongTest.
 */
final class PickingAnotherNameKeepsTheTimeTest extends KernelTestCase
{
    use TakesOverAnotherName;

    private const string BENS_ENTRY = '018d0020-0000-0000-0000-0000000009a4';

    protected function setUp(): void
    {
        self::bootKernel();
        self::aPlayerInTheFinal();
        self::db()->insert('competition_participant_round', ['id' => self::BENS_ENTRY, 'participant_id' => OfficialResultsFixture::PARTICIPANT_BEN, 'round_id' => OfficialResultsFixture::ROUND_FINAL]);
    }

    #[DataProvider('ways')]
    public function testATimeThatWaitsStaysWithTheJudge(string $way): void
    {
        $entry = 'participant_round:' . self::OWN_ENTRY;
        $answer = self::propose($entry, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(TimeProposalAnswer::PROPOSED, $answer->status);

        $this->takeOver($way);

        // Theirs is the listed name now; the place with the time is the organiser's
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->playerOf(OfficialResultsFixture::PARTICIPANT_BEN));
        self::assertNull($this->playerOf(self::OWN_ROW));
        self::assertContains($entry, $this->entriesOfTheFinal());

        // The judge says yes to it
        self::record([self::resultChange($entry, null, ['seconds' => 598], $answer->proposalId)]);
        self::assertSame(598, self::db()->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = ?', [self::OWN_ENTRY]));
        self::assertSame('confirmed', self::proposalRow((string) $answer->proposalId)['status']);
    }

    #[DataProvider('ways')]
    public function testThePairsTimeThatWaitsKeepsThePairTogether(string $way): void
    {
        self::db()->insert('competition_team', ['id' => self::OWN_PAIR, 'round_id' => OfficialResultsFixture::ROUND_PAIRS, 'result_did_not_start' => 'false', 'result_in_extra_time' => 'false']);

        foreach ([self::OWN_ROW, OfficialResultsFixture::PARTICIPANT_IVAN] as $member) {
            self::db()->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $member, 'round_id' => OfficialResultsFixture::ROUND_PAIRS, 'team_id' => self::OWN_PAIR]);
        }

        $answer = self::propose('team:' . self::OWN_PAIR, PlayerFixture::PLAYER_WITH_FAVORITES, roundId: OfficialResultsFixture::ROUND_PAIRS);
        self::assertSame(TimeProposalAnswer::PROPOSED, $answer->status);

        $this->takeOver($way);

        self::assertSame(2, self::db()->fetchOne('SELECT COUNT(*) FROM competition_participant_round entry INNER JOIN competition_participant person ON person.id = entry.participant_id WHERE entry.team_id = ? AND person.deleted_at IS NULL', [self::OWN_PAIR]));
    }

    /**
     * @return iterable<string, array{string, DateTimeImmutable}>
     */
    public static function waysWhereRoundsAreChosen(): iterable
    {
        foreach (self::ways() as $name => [$way]) {
            yield $name . ', the round began as planned' => [$way, TestClock::now()->modify('-10 minutes')];
            // The stopwatch says that a round has begun, not the plan
            yield $name . ', the round began before its planned start' => [$way, TestClock::now()->modify('+30 minutes')];
        }
    }

    /**
     * Where people choose their rounds themselves: the round still ahead is given back, the one with the time is not
     */
    #[DataProvider('waysWhereRoundsAreChosen')]
    public function testOnlyTheRoundStillAheadIsGivenBack(string $way, DateTimeImmutable $plannedStart): void
    {
        self::db()->executeStatement('UPDATE competition SET registration_managed = true, registration_by_round = true WHERE id = ?', [OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::db()->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [$plannedStart->format('Y-m-d H:i:s'), OfficialResultsFixture::ROUND_FINAL]);
        self::db()->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), OfficialResultsFixture::ROUND_GROUP_B]);
        self::db()->update('competition_participant', ['registration_status' => 'reserved'], ['id' => self::OWN_ROW]);
        self::db()->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::OWN_ROW, 'round_id' => OfficialResultsFixture::ROUND_GROUP_B]);

        foreach ([OfficialResultsFixture::ROUND_FINAL, OfficialResultsFixture::ROUND_GROUP_B] as $roundId) {
            self::db()->insert('competition_round_registration', [
                'id' => Uuid::uuid7()->toString(),
                'participant_id' => self::OWN_ROW,
                'round_id' => $roundId,
                'registered_at' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'),
            ]);
        }

        $entry = 'participant_round:' . self::OWN_ENTRY;
        $answer = self::propose($entry, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(TimeProposalAnswer::PROPOSED, $answer->status);

        $this->takeOver($way);

        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->playerOf(OfficialResultsFixture::PARTICIPANT_BEN));
        self::assertNull($this->playerOf(self::OWN_ROW));
        self::assertSame([OfficialResultsFixture::ROUND_FINAL], self::db()->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = ?', [self::OWN_ROW]));
        self::assertSame(
            [OfficialResultsFixture::ROUND_FINAL],
            self::db()->fetchFirstColumn('SELECT round_id FROM competition_round_registration WHERE participant_id = ? AND registered_at IS NOT NULL', [self::OWN_ROW]),
        );

        self::assertContains($entry, $this->entriesOfTheFinal());
        self::assertSame('pending', self::proposalRow((string) $answer->proposalId)['status']);
        self::record([self::resultChange($entry, null, ['seconds' => 598], $answer->proposalId)]);
        self::assertSame(598, self::db()->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = ?', [self::OWN_ENTRY]));
    }

    /**
     * Only a time of theirs that waits: what they took back themselves, or what others of the event sent, holds nothing
     */
    #[DataProvider('ways')]
    public function testARowWithoutAWaitingTimeStillGoes(string $way): void
    {
        $answer = self::propose('participant_round:' . self::OWN_ENTRY, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::withdraw((string) $answer->proposalId, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(TimeProposalAnswer::PROPOSED, self::propose(self::ANNA_FINAL)->status);
        self::assertSame(TimeProposalAnswer::PROPOSED, self::propose(self::UNNAMED_PAIR, PlayerFixture::PLAYER_REGULAR, roundId: OfficialResultsFixture::ROUND_PAIRS)->status);

        $this->takeOver($way);

        self::assertNotNull(self::db()->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [self::OWN_ROW]));
    }
}
