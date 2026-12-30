<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\CompetitionToolkit\TimeProposals;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ClaimLinkOutcome;
use SpeedPuzzling\Web\Value\ClaimOutcome;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Somebody who said "I'm going" themselves is in the Final that runs, and takes over the name Ben of the organiser's list -
 * in the three ways there are. Ben is not in the Final.
 */
trait TakesOverAnotherName
{
    use TimeProposalScenario;

    private const string OWN_ROW = '018d0020-0000-0000-0000-0000000009a1';
    private const string OWN_ENTRY = '018d0020-0000-0000-0000-0000000009a2';
    protected const string OWN_PAIR = '018d0020-0000-0000-0000-0000000009a3';
    private const string TOKEN = 'PickAnotherNameTest123';

    private static function aPlayerInTheFinal(): void
    {
        self::runningRounds();

        self::db()->insert('competition_participant', [
            'id' => self::OWN_ROW,
            'competition_id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            'name' => 'Ben',
            'source' => 'self_joined',
            'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES,
            'connected_at' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'),
            'connected_via' => 'self_join',
        ]);
        self::db()->insert('competition_participant_round', ['id' => self::OWN_ENTRY, 'participant_id' => self::OWN_ROW, 'round_id' => OfficialResultsFixture::ROUND_FINAL]);
        self::db()->executeStatement(
            "UPDATE competition SET participant_claims = 'open' WHERE id = :id",
            ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
    }

    /** They chose the Final that runs and Group B, still ahead */
    private static function roundsAreChosen(null|string $paid = null): void
    {
        self::db()->executeStatement('UPDATE competition SET registration_managed = true, registration_by_round = true WHERE id = ?', [OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::db()->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), OfficialResultsFixture::ROUND_GROUP_B]);
        self::db()->update('competition_participant', ['registration_status' => 'reserved'], ['id' => self::OWN_ROW]);
        self::db()->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::OWN_ROW, 'round_id' => OfficialResultsFixture::ROUND_GROUP_B]);

        foreach ([OfficialResultsFixture::ROUND_FINAL, OfficialResultsFixture::ROUND_GROUP_B] as $roundId) {
            self::db()->insert('competition_round_registration', [
                'id' => Uuid::uuid7()->toString(),
                'participant_id' => self::OWN_ROW,
                'round_id' => $roundId,
                'registered_at' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'),
                'paid_at' => $roundId === $paid ? TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s') : null,
            ]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ways(): iterable
    {
        yield 'picked from the list' => ['list'];
        yield 'by the claim link' => ['link'];
        yield 'the organiser says yes in the sheet' => ['sheet'];
    }

    private function takeOver(string $way): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        match ($way) {
            'list' => $this->pickFromTheList(),
            'link' => $this->claimByLink(),
            default => $this->askTheOrganiser(),
        };
    }

    private function askTheOrganiser(): void
    {
        self::db()->executeStatement("UPDATE competition SET participant_claims = 'approval' WHERE id = ?", [OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::assertSame(ClaimOutcome::Requested, $this->pick());

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::bus()->dispatch(new ApplyParticipantSheetChanges(OfficialResultsFixture::COMPETITION_RESULTS_CUP, PlayerFixture::PLAYER_WITH_STRIPE, Uuid::uuid7()->toString(), [
            new SheetChangeGroup('g1', [SheetChange::player(OfficialResultsFixture::PARTICIPANT_BEN, null, PlayerFixture::PLAYER_WITH_FAVORITES)]),
        ]));
    }

    private function playerOf(string $participantId): mixed
    {
        return self::db()->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [$participantId]);
    }

    private function pickFromTheList(): void
    {
        self::assertSame(ClaimOutcome::Linked, $this->pick());
    }

    private function pick(): mixed
    {
        return self::bus()->dispatch(new JoinCompetition(
            competitionId: OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            participantId: OfficialResultsFixture::PARTICIPANT_BEN,
        ))->last(HandledStamp::class)?->getResult();
    }

    private function claimByLink(): void
    {
        self::db()->update('competition_participant', ['claim_token' => self::TOKEN], ['id' => OfficialResultsFixture::PARTICIPANT_BEN]);

        $outcome = self::bus()->dispatch(new ClaimParticipantByToken(
            competitionId: OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            token: self::TOKEN,
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            switch: true,
        ))->last(HandledStamp::class)?->getResult();

        self::assertSame(ClaimLinkOutcome::Linked, $outcome);
    }

    /**
     * @return list<string>
     */
    private function entriesOfTheFinal(): array
    {
        return array_map(
            static fn (RoundResultEntry $entry): string => $entry->ref->toString(),
            self::getContainer()->get(GetRoundResultEntries::class)->forRound(OfficialResultsFixture::ROUND_FINAL),
        );
    }
}
