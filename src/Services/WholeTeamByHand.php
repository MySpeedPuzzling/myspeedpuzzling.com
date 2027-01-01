<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeStatus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * An organiser fills a pair or team of a round where one person registers the whole one, outside the participants sheet: on
 * the round's page and at the check-in (docs/features/competitions-management/registration.md). The changes are the sheet's own,
 * so they keep its rules and its "Recent changes" can take them back.
 */
readonly final class WholeTeamByHand
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Somebody of the round without a pair or team
     *
     * @param null|string $teamId null = a new one
     */
    public function put(string $competitionId, string $roundId, string $participantId, null|string $teamId): bool
    {
        $joins = $teamId ?? Uuid::uuid7()->toString();

        $place = SheetChange::place($participantId, $roundId, SheetChange::IN, SheetChange::teamPlace($joins));

        return $this->apply($competitionId, $teamId === null ? [SheetChange::newTeam($joins, $roundId, null), $place] : [$place]);
    }

    /** Somebody nobody knew before, into a free place */
    public function writeDown(string $competitionId, string $roundId, string $teamId, string $name): bool
    {
        $participantId = Uuid::uuid7()->toString();

        return $this->apply($competitionId, [
            SheetChange::newParticipant($participantId, $name, null, null),
            SheetChange::place($participantId, $roundId, SheetChange::OUT, SheetChange::teamPlace($teamId)),
        ]);
    }

    /**
     * @param non-empty-list<SheetChange> $changes
     */
    private function apply(string $competitionId, array $changes): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return false;
        }

        $applied = $this->messageBus->dispatch(new ApplyParticipantSheetChanges(
            competitionId: $competitionId,
            actingPlayerId: $profile->playerId,
            changesetId: Uuid::uuid7()->toString(),
            groups: [new SheetChangeGroup(Uuid::uuid7()->toString(), $changes)],
        ))->last(HandledStamp::class)?->getResult();

        if (!$applied instanceof AppliedParticipantSheetChanges || $applied->groups[0]->status !== SheetChangeStatus::Applied) {
            return false;
        }

        $this->sheetLiveUpdates->changedAfterResponse($competitionId);

        return true;
    }
}
