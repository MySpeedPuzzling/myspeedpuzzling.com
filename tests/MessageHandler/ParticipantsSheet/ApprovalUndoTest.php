<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\TimeProposalAnswer;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\TimeProposals\TakesOverAnotherName;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The organiser says yes to a link request and takes it back (Services\ParticipantsSheet\Undo\ApprovalUndo). The player
 * chose the Final that runs and Group B, still ahead, paid for both, and asks for the name Ben.
 */
final class ApprovalUndoTest extends KernelTestCase
{
    use TakesOverAnotherName;
    use SheetChangeSets;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_FAVORITES;

    // Everything an approval may write; the log of links and the bells tell what happened and stay
    private const array TABLES = [
        'competition_participant' => 'SELECT * FROM competition_participant WHERE competition_id = :event ORDER BY id',
        'competition_participant_round' => 'SELECT place.* FROM competition_participant_round place INNER JOIN competition_round round ON round.id = place.round_id WHERE round.competition_id = :event ORDER BY place.id',
        'competition_team' => 'SELECT team.* FROM competition_team team INNER JOIN competition_round round ON round.id = team.round_id WHERE round.competition_id = :event ORDER BY team.id',
        'competition_round_registration' => 'SELECT registration.* FROM competition_round_registration registration INNER JOIN competition_participant person ON person.id = registration.participant_id WHERE person.competition_id = :event ORDER BY registration.id',
        'competition_time_proposal' => 'SELECT proposal.* FROM competition_time_proposal proposal INNER JOIN competition_round round ON round.id = proposal.round_id WHERE round.competition_id = :event ORDER BY proposal.id',
        'participant_link_request' => 'SELECT * FROM participant_link_request WHERE competition_id = :event ORDER BY id',
    ];

    private string $approval = '';

    protected function setUp(): void
    {
        self::bootKernel();
        self::aPlayerInTheFinal();
        self::roundsAreChosen();
        self::db()->executeStatement('UPDATE competition_round_registration SET paid_at = registered_at WHERE participant_id = ?', [self::OWN_ROW]);
        self::db()->update('competition_participant_round', ['table_number' => 17], ['id' => self::OWN_ENTRY]);
        self::db()->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [Cup::COMPETITION_RESULTS_CUP]);
    }

    public function testEverythingIsAsItWas(): void
    {
        self::db()->update('competition_participant', ['phone' => '+420 700 000 001'], ['id' => self::OWN_ROW]);
        self::assertSame(TimeProposalAnswer::PROPOSED, self::propose('participant_round:' . self::OWN_ENTRY, self::PLAYER)->status);
        $this->asks();
        $before = $this->rows();

        $this->approve();
        self::assertSame(Cup::PARTICIPANT_BEN, self::holderOf(self::OWN_ENTRY));
        self::assertSame('+420 700 000 001', self::db()->fetchOne('SELECT phone FROM competition_participant WHERE id = ?', [Cup::PARTICIPANT_BEN]));
        $approved = $this->rows();

        self::assertSame(['applied'], self::groupStatuses($this->undo()));
        self::assertEquals($before, $this->rows());

        // The history names it as a step of its own. The row they had themselves was only set aside, never unlinked
        self::assertSame(['linked', 'unlinked'], self::db()->fetchFirstColumn(
            'SELECT action FROM participant_link_log WHERE player_id = ? AND by_player_id = ? ORDER BY at, id',
            [self::PLAYER, PlayerFixture::PLAYER_WITH_STRIPE],
        ));

        // And the yes again is one, to take back again
        $this->approve();
        self::assertSame(array_keys($approved), array_keys($this->rows()));
        self::assertSame(['applied'], self::groupStatuses($this->undo()));
        self::assertEquals($before, $this->rows());
    }

    public function testATeamRegisteredAsAWholeHasItsCaptainAndItsPaymentAgain(): void
    {
        [$team, $registration] = ['018d0005-0000-0000-0000-0000000000e1', '018d0005-0000-0000-0000-0000000000e2'];
        $round = self::db()->fetchOne('SELECT round_id FROM competition_participant_round WHERE id = ?', [self::OWN_ENTRY]);
        self::db()->executeStatement("UPDATE competition_round SET category = 'team', team_size = 4, registers_whole_teams = true WHERE id = ?", [$round]);
        self::db()->insert('competition_team', ['id' => $team, 'round_id' => $round, 'name' => 'Night Owls']);
        self::db()->update('competition_participant_round', ['team_id' => $team], ['id' => self::OWN_ENTRY]);
        self::db()->insert('competition_team_registration', [
            'id' => $registration, 'round_id' => $round, 'captain_id' => self::OWN_ROW, 'team_id' => $team, 'places' => 4,
            'registered_at' => '2026-10-01 10:00:00', 'teammates' => '[]', 'paid_at' => '2026-10-02 10:00:00',
        ]);
        $teams = static fn (): array => self::db()->fetchAllAssociative('SELECT ctr.*, cpr.participant_id FROM competition_team_registration ctr LEFT JOIN competition_participant_round cpr ON cpr.team_id = ctr.team_id ORDER BY ctr.id');
        $this->asks();
        [$before, $teamsBefore] = [$this->rows(), $teams()];

        $this->approve();
        self::assertSame([Cup::PARTICIPANT_BEN, '2026-10-02 10:00:00'], [$teams()[0]['captain_id'] ?? null, $teams()[0]['paid_at'] ?? null], 'The team and its payment go on under the name they were given');

        self::assertSame(['applied'], self::groupStatuses($this->undo()));
        self::assertSame($teamsBefore, $teams());
        self::assertEquals($before, $this->rows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changes(): iterable
    {
        $ben = Cup::PARTICIPANT_BEN;
        $final = Cup::ROUND_FINAL;
        $entry = self::OWN_ENTRY;

        yield 'a result entered' => ["UPDATE competition_participant_round SET result_seconds = 600 WHERE id = '{$entry}'"];
        yield 'a payment taken back' => ["UPDATE competition_round_registration SET paid_at = NULL WHERE participant_id = '{$ben}' AND round_id = '{$final}'"];
        yield 'a payment noted' => ["INSERT INTO competition_round_registration (id, participant_id, round_id, paid_at) VALUES (gen_random_uuid(), '{$ben}', '" . Cup::ROUND_GROUP_A . "', '2026-10-14 11:00:00')"];
        yield 'taken out of the round' => ["DELETE FROM competition_participant_round WHERE id = '{$entry}'"];
        yield 'linked again since' => ["UPDATE competition_participant SET connected_at = '2026-10-14 12:30:00' WHERE id = '{$ben}'"];
        yield 'the free spot is somebody else\'s' => [self::somebodyTakesTheSpot()];
        yield 'the event\'s free spot is somebody else\'s' => [self::somebodyTakesTheEventsSpot()];
    }

    /**
     * The event has a limit of its own beside those of its rounds, and it is full again
     */
    private static function somebodyTakesTheEventsSpot(): string
    {
        $event = Cup::COMPETITION_RESULTS_CUP;

        return <<<SQL
WITH somebody AS (
    INSERT INTO competition_participant (id, competition_id, name, source, registration_status)
    VALUES (gen_random_uuid(), '{$event}', 'Somebody New', 'self_joined', 'reserved')
    RETURNING competition_id
)
UPDATE competition SET capacity = 1 + (
    SELECT COUNT(*) FROM competition_participant person WHERE person.competition_id = competition.id AND person.deleted_at IS NULL
)
WHERE id IN (SELECT competition_id FROM somebody)
SQL;
    }

    /**
     * The round is full again: one more person is in it, and that is its number
     */
    private static function somebodyTakesTheSpot(): string
    {
        $event = Cup::COMPETITION_RESULTS_CUP;
        $round = Cup::ROUND_GROUP_B;
        $ben = Cup::PARTICIPANT_BEN;

        return <<<SQL
WITH somebody AS (
    INSERT INTO competition_participant_round (id, participant_id, round_id)
    SELECT gen_random_uuid(), person.id, '{$round}'
    FROM competition_participant person
    WHERE person.competition_id = '{$event}' AND person.deleted_at IS NULL AND person.id <> '{$ben}'
        AND NOT EXISTS (SELECT 1 FROM competition_participant_round place WHERE place.participant_id = person.id AND place.round_id = '{$round}')
    ORDER BY person.id
    LIMIT 1
    RETURNING round_id
)
UPDATE competition_round SET registration_capacity = 1 + (
    SELECT COUNT(*)
    FROM competition_participant_round place
    INNER JOIN competition_participant person ON person.id = place.participant_id
    WHERE place.round_id = competition_round.id AND person.deleted_at IS NULL
)
WHERE id IN (SELECT round_id FROM somebody)
SQL;
    }

    #[DataProvider('changes')]
    public function testChangedMeanwhileTakesNothingBack(string $sql): void
    {
        $this->asks();
        $this->approve();
        self::assertSame(1, self::db()->executeStatement($sql));
        $since = $this->rows();

        $undo = $this->undo();
        self::assertSame(['conflict'], self::groupStatuses($undo));
        self::assertSame(self::PLAYER, $undo->groups[0]->changes[0]->current);
        self::assertEquals($since, $this->rows());
    }

    public function testTwiceMovesNothingTwice(): void
    {
        $this->asks();
        $before = $this->rows();
        $this->approve();
        $undo = Uuid::uuid7()->toString();
        self::assertFalse($this->undo($undo)->replayed);

        // The same one again, and one more of another page
        self::assertTrue($this->undo($undo)->replayed);
        $another = $this->undo();
        self::assertSame(['unchanged'], self::groupStatuses($another));
        self::assertSame([], $another->groups[0]->warnings);
        self::assertEquals($before, $this->rows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withoutWhatWasKept(): iterable
    {
        yield 'pruned after 90 days' => ['DELETE FROM participant_sheet_change_receipt'];
        yield 'from before there was any' => ["UPDATE participant_sheet_change_receipt SET changes = (SELECT json_agg(step::jsonb - 'approval') FROM json_array_elements(changes) step)"];
        yield 'of another event' => ["UPDATE participant_sheet_change_receipt SET competition_id = (SELECT id FROM competition WHERE id <> competition_id ORDER BY id LIMIT 1)"];
    }

    #[DataProvider('withoutWhatWasKept')]
    public function testWithoutWhatWasKeptOnlyTheLinkIsTakenBack(string $sql): void
    {
        $this->asks();
        $this->approve();
        self::assertSame(1, self::db()->executeStatement($sql));

        $undo = $this->undo();
        self::assertSame(['applied'], self::groupStatuses($undo));
        self::assertSame(['place_not_moved_back'], array_column($undo->groups[0]->warnings, 'code'));
        self::assertNull($this->playerOf(Cup::PARTICIPANT_BEN));
        self::assertSame(Cup::PARTICIPANT_BEN, self::holderOf(self::OWN_ENTRY));
    }

    public function testNothingOfItIsSentToAPage(): void
    {
        self::db()->update('competition_participant', ['phone' => '+420 700 000 001', 'claim_token' => 'OwnSecretToken1'], ['id' => self::OWN_ROW]);
        $this->asks();
        $first = $this->approve();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $replayed = $this->applySheetChanges([$this->group(null, self::PLAYER)], changesetId: $this->approval);
        self::assertTrue($replayed->replayed);

        foreach ([$first, $replayed] as $answer) {
            self::assertStringNotContainsString(self::OWN_ENTRY, json_encode($answer->outcomes(), JSON_THROW_ON_ERROR));
        }

        $receipt = json_encode(self::db()->fetchAllAssociative('SELECT * FROM participant_sheet_change_receipt'), JSON_THROW_ON_ERROR);
        self::assertStringContainsString(self::OWN_ENTRY, $receipt);
        self::assertStringNotContainsString('700 000 001', $receipt);
        self::assertStringNotContainsString('OwnSecretToken1', $receipt);
    }

    private function asks(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(ClaimOutcome::Requested, self::bus()->dispatch(new JoinCompetition(
            competitionId: Cup::COMPETITION_RESULTS_CUP,
            playerId: self::PLAYER,
            participantId: Cup::PARTICIPANT_BEN,
            releasesOwnRegistration: true,
        ))->last(HandledStamp::class)?->getResult());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function approve(): AppliedParticipantSheetChanges
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->approval = Uuid::uuid7()->toString();
        $applied = $this->applySheetChanges([$this->group(null, self::PLAYER)], changesetId: $this->approval);
        self::assertSame(['applied'], self::groupStatuses($applied));

        return $applied;
    }

    private function undo(null|string $changesetId = null): AppliedParticipantSheetChanges
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $this->applySheetChanges([[...$this->group(self::PLAYER, null, 'undo'), 'undoes' => ['changeset' => $this->approval, 'group' => 'approval']]], changesetId: $changesetId);
    }

    /**
     * @return array<string, mixed>
     */
    private function group(null|string $from, null|string $to, string $id = 'approval'): array
    {
        return ['id' => $id, 'changes' => [['op' => 'player', 'participant' => Cup::PARTICIPANT_BEN, 'from' => $from, 'to' => $to]]];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     *
     * @phpstan-impure
     */
    private function rows(): array
    {
        return array_map(static fn (string $sql): array => self::db()->fetchAllAssociative($sql, ['event' => Cup::COMPETITION_RESULTS_CUP]), self::TABLES);
    }

    private static function holderOf(string $entryId): mixed
    {
        return self::db()->fetchOne('SELECT participant_id FROM competition_participant_round WHERE id = ?', [$entryId]);
    }
}
