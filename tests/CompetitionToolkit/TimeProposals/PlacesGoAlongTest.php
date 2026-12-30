<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\CompetitionToolkit\TimeProposals;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Query\GetRoundsUnderAnotherName;
use SpeedPuzzling\Web\Results\RoundUnderAnotherName;
use SpeedPuzzling\Web\Results\TimeProposalAnswer;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Taking over another name of the event: the place in a round that has begun goes along, with everything on it. What stays
 * behind when the name has a place there already: PickingAnotherNameKeepsTheTimeTest.
 */
final class PlacesGoAlongTest extends KernelTestCase
{
    use TakesOverAnotherName;

    protected function setUp(): void
    {
        self::bootKernel();
        self::aPlayerInTheFinal();
    }

    #[DataProvider('ways')]
    public function testTheWaitingTimeGoesAlong(string $way): void
    {
        self::db()->update('competition_participant_round', ['table_number' => 17], ['id' => self::OWN_ENTRY]);
        $entry = 'participant_round:' . self::OWN_ENTRY;
        $sent = self::propose($entry, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(TimeProposalAnswer::PROPOSED, $sent->status);

        $this->takeOver($way);

        self::assertSame(['participant_id' => OfficialResultsFixture::PARTICIPANT_BEN, 'table_number' => 17], self::entryRow(self::OWN_ENTRY));
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->playerOf(OfficialResultsFixture::PARTICIPANT_BEN));
        // Nothing is left on the row they made themselves
        self::assertNotNull(self::db()->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [self::OWN_ROW]));

        $proposal = self::proposalRow((string) $sent->proposalId);
        self::assertSame('pending', $proposal['status']);
        self::assertSame(OfficialResultsFixture::PARTICIPANT_BEN, $proposal['proposed_by_participant_id']);

        // Still one time at once, theirs to take back and send again
        self::assertNotSame(TimeProposalAnswer::PROPOSED, self::propose($entry, PlayerFixture::PLAYER_WITH_FAVORITES)->status);
        self::withdraw((string) $sent->proposalId, PlayerFixture::PLAYER_WITH_FAVORITES);
        $again = self::propose($entry, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(TimeProposalAnswer::PROPOSED, $again->status);

        // The judge's list has the entry, and a yes is for the listed name
        self::assertContains($entry, $this->entriesOfTheFinal());
        self::record([self::resultChange($entry, null, ['seconds' => 598], $again->proposalId)]);
        self::assertSame(598, self::db()->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [OfficialResultsFixture::PARTICIPANT_BEN, OfficialResultsFixture::ROUND_FINAL]));
    }

    /**
     * A name alone is no proof while the clock runs - the claim link and the organiser's yes are
     */
    #[DataProvider('ways')]
    public function testAPlaceWithoutATimeGoesAlong(string $way): void
    {
        $this->takeOver($way);

        self::assertSame(OfficialResultsFixture::PARTICIPANT_BEN, self::entryRow(self::OWN_ENTRY)['participant_id']);

        $answer = self::propose('participant_round:' . self::OWN_ENTRY, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame($way === 'list' ? 'linked_after_start' : null, $answer->reason);
    }

    #[DataProvider('ways')]
    public function testARecordedResultStaysWhereItIs(string $way): void
    {
        self::db()->update('competition_participant_round', ['result_seconds' => 700], ['id' => self::OWN_ENTRY]);

        $this->takeOver($way);

        self::assertSame(self::OWN_ROW, self::entryRow(self::OWN_ENTRY)['participant_id']);
        self::assertNull($this->playerOf(self::OWN_ROW));
        self::assertSame(0, self::db()->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [OfficialResultsFixture::PARTICIPANT_BEN, OfficialResultsFixture::ROUND_FINAL]));
    }

    #[DataProvider('ways')]
    public function testThePairStaysTogetherUnderTheNewName(string $way): void
    {
        self::db()->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [OfficialResultsFixture::PARTICIPANT_BEN, OfficialResultsFixture::ROUND_PAIRS]);
        self::db()->insert('competition_team', ['id' => self::OWN_PAIR, 'round_id' => OfficialResultsFixture::ROUND_PAIRS, 'name' => 'Night Owls', 'result_did_not_start' => 'false', 'result_in_extra_time' => 'false']);

        foreach ([self::OWN_ROW, OfficialResultsFixture::PARTICIPANT_IVAN] as $member) {
            self::db()->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $member, 'round_id' => OfficialResultsFixture::ROUND_PAIRS, 'team_id' => self::OWN_PAIR]);
        }

        $sent = self::propose('team:' . self::OWN_PAIR, PlayerFixture::PLAYER_WITH_FAVORITES, roundId: OfficialResultsFixture::ROUND_PAIRS);
        self::assertSame(TimeProposalAnswer::PROPOSED, $sent->status);

        $this->takeOver($way);

        self::assertEqualsCanonicalizing(
            [OfficialResultsFixture::PARTICIPANT_BEN, OfficialResultsFixture::PARTICIPANT_IVAN],
            self::db()->fetchFirstColumn('SELECT participant_id FROM competition_participant_round WHERE team_id = ?', [self::OWN_PAIR]),
        );
        self::assertSame('Night Owls', self::db()->fetchOne('SELECT name FROM competition_team WHERE id = ?', [self::OWN_PAIR]));
        self::assertSame('pending', self::proposalRow((string) $sent->proposalId)['status']);
    }

    /**
     * Where people choose their rounds: what is noted of the round goes with the place, also what they paid for it - nothing
     * is lost, so nobody has to say yes to losing it. The round still ahead is given back.
     */
    #[DataProvider('ways')]
    public function testTheRoundsPaymentGoesWithThePlace(string $way): void
    {
        self::roundsAreChosen(paid: OfficialResultsFixture::ROUND_FINAL);

        $this->takeOver($way);

        self::assertSame(OfficialResultsFixture::PARTICIPANT_BEN, self::entryRow(self::OWN_ENTRY)['participant_id']);
        self::assertSame([OfficialResultsFixture::ROUND_FINAL], self::paidRoundsOf(OfficialResultsFixture::PARTICIPANT_BEN));
        self::assertSame([], self::paidRoundsOf(self::OWN_ROW));
        self::assertSame(
            [OfficialResultsFixture::ROUND_FINAL],
            self::db()->fetchFirstColumn('SELECT round_id FROM competition_round_registration WHERE participant_id = ? AND registered_at IS NOT NULL', [OfficialResultsFixture::PARTICIPANT_BEN]),
        );
        self::assertSame(0, self::db()->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = ? AND round_id = ? AND result_seconds IS NULL', [OfficialResultsFixture::PARTICIPANT_BEN, OfficialResultsFixture::ROUND_GROUP_B]));
        self::assertNotNull(self::db()->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = ?', [self::OWN_ROW]));
    }

    public function testAPaidRoundStillAheadNeedsTheirYes(): void
    {
        self::roundsAreChosen(paid: OfficialResultsFixture::ROUND_GROUP_B);

        self::assertSame(ClaimOutcome::ReleaseNotConfirmed, $this->pick());
        self::assertSame(self::OWN_ROW, self::entryRow(self::OWN_ENTRY)['participant_id']);
    }

    /**
     * What the page said is what happens - or nothing does
     */
    public function testOtherRoundsThanThePageSaidChangeNothing(): void
    {
        self::roundsAreChosen();

        self::assertSame(ClaimOutcome::RoundsChanged, self::pickTold([]));
        self::assertSame(ClaimOutcome::RoundsChanged, self::pickTold([OfficialResultsFixture::ROUND_GROUP_B, OfficialResultsFixture::ROUND_FINAL]));
        self::assertNull($this->playerOf(OfficialResultsFixture::PARTICIPANT_BEN));
        self::assertSame(self::OWN_ROW, self::entryRow(self::OWN_ENTRY)['participant_id']);

        self::assertSame(ClaimOutcome::Linked, self::pickTold([OfficialResultsFixture::ROUND_GROUP_B]));
    }

    public function testWhatIsGivenBackAndWhatGoesAlong(): void
    {
        self::roundsAreChosen();
        $rounds = self::getContainer()->get(GetRoundsUnderAnotherName::class)->ofPlayer(OfficialResultsFixture::COMPETITION_RESULTS_CUP, PlayerFixture::PLAYER_WITH_FAVORITES);
        $names = static fn (RoundUnderAnotherName $round): string => $round->name;

        self::assertSame(['Group B'], array_map($names, $rounds->givenBack));
        self::assertSame(['Final'], array_map($names, $rounds->goingAlong));
        self::assertSame(['Final'], array_map($names, $rounds->leftToTheReferee()));

        // An online event is as it was
        self::db()->executeStatement('UPDATE competition SET is_online = true WHERE id = ?', [OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        $online = self::getContainer()->get(GetRoundsUnderAnotherName::class)->ofPlayer(OfficialResultsFixture::COMPETITION_RESULTS_CUP, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame([], [...$online->givenBack, ...$online->goingAlong]);
    }

    /**
     * @param list<string> $told
     */
    private static function pickTold(array $told): mixed
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::bus()->dispatch(new JoinCompetition(
            competitionId: OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            participantId: OfficialResultsFixture::PARTICIPANT_BEN,
            toldRoundIds: $told,
        ))->last(HandledStamp::class)?->getResult();
    }

    /**
     * @return array<string, mixed>
     */
    private static function entryRow(string $entryId): array
    {
        $row = self::db()->fetchAssociative('SELECT participant_id, table_number FROM competition_participant_round WHERE id = ?', [$entryId]);
        self::assertNotFalse($row);

        return $row;
    }

    /**
     * @return list<mixed>
     */
    private static function paidRoundsOf(string $participantId): array
    {
        return self::db()->fetchFirstColumn('SELECT round_id FROM competition_round_registration WHERE participant_id = ? AND paid_at IS NOT NULL', [$participantId]);
    }
}
