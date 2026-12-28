<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InternalApiParticipantsNotAdded;
use SpeedPuzzling\Web\Exceptions\ParticipantImportPreviewStale;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\SheetChangeOutcome;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeStatus;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The internal API's way into the participants sheet's one write message (ApplyParticipantSheetChanges, under
 * CompetitionParticipantsLock): the changes as ONE group, credited to the reviewer player in the change set's receipt -
 * the sheet's rules decide, all or nothing. A conflict (the event changed since it was read) is 409 `changed_meanwhile`,
 * a refusal 422 `refused` with each refused change's reason in English (InternalApiParticipantsNotAdded).
 *
 * Used by `POST /internal-api/competitions/{id}/participants` and `POST /internal-api/rounds/{id}/teams`.
 */
readonly final class InternalApiSheetChanges
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param non-empty-list<SheetChange> $changes
     *
     * @throws InternalApiParticipantsNotAdded
     */
    public function apply(string $competitionId, string $actingPlayerId, array $changes): void
    {
        try {
            $envelope = $this->messageBus->dispatch(new ApplyParticipantSheetChanges(
                competitionId: $competitionId,
                actingPlayerId: $actingPlayerId,
                changesetId: Uuid::uuid7()->toString(),
                groups: [new SheetChangeGroup(Uuid::uuid7()->toString(), $changes)],
            ));
        } catch (ParticipantImportPreviewStale) {
            throw InternalApiParticipantsNotAdded::changedMeanwhile();
        } catch (HandlerFailedException $exception) {
            // A player deleted between the plan and the write - rolled back, like the sheet's own controller says it
            if ($exception->getPrevious() instanceof ForeignKeyConstraintViolationException) {
                throw InternalApiParticipantsNotAdded::changedMeanwhile();
            }

            throw $exception;
        }

        $applied = $envelope->last(HandledStamp::class)?->getResult();
        assert($applied instanceof AppliedParticipantSheetChanges);
        $group = $applied->groups[0] ?? null;
        assert($group !== null);

        if ($group->status === SheetChangeStatus::Conflict) {
            throw InternalApiParticipantsNotAdded::changedMeanwhile();
        }

        if ($group->status === SheetChangeStatus::Refused) {
            $reasons = [];

            foreach ($group->changes as $outcome) {
                if ($outcome->status === SheetChangeStatus::Refused) {
                    $reasons[] = $this->describe($changes[$outcome->index] ?? null, $outcome);
                }
            }

            throw InternalApiParticipantsNotAdded::refused($reasons !== [] ? $reasons : ['refused']);
        }

        // Committed by now - like the sheet's own controller: the open sheets and the event's displays read again
        if ($applied->changedTheSheet()) {
            $this->sheetLiveUpdates->changed($competitionId, $applied->versionAfter);
            $this->displayLiveUpdates->resultsChangedInCompetition($competitionId);
        }
    }

    private function describe(null|SheetChange $change, SheetChangeOutcome $outcome): string
    {
        $parameters = [];

        foreach ($outcome->parameters as $name => $value) {
            $parameters['%' . $name . '%'] = $value ?? '-';
        }

        $key = $outcome->messageKey();
        $text = $key !== null ? $this->translator->trans($key, $parameters, null, 'en') : '';
        $who = $change->name ?? $change->participantId ?? $change->teamId ?? '?';
        $where = $change?->roundId !== null ? ' (round ' . $change->roundId . ')' : '';

        return sprintf('%s%s: %s%s', $who, $where, (string) $outcome->reason, $text !== '' ? ' - ' . $text : '');
    }
}
