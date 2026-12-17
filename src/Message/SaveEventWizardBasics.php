<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OrganizationItemKind;

/**
 * The event creation wizard's Basics saved again (W-creation-wizard-research.md §3.3): the event's details and its
 * single round's start following the date and start time - in one transaction. The handler dispatches EditCompetition,
 * then EditCompetitionRound (the round's start and zone, every other field kept as the round has it) or, for a draft
 * without a round yet, AddCompetitionRound - only while it still has none under the lock (a second save of the same page
 * creates no second round). The caller sends the round edit only when the date, start time or zone changed, so a round
 * moved on the rounds page is not pulled back by a save of the other fields.
 *
 * Takes the event's participants lock (EditCompetitionRound does) for the whole transaction - the nested
 * EditCompetitionRound passes through it (LockUntilCommittedMiddleware).
 */
readonly final class SaveEventWizardBasics implements SerializedByLock
{
    public function __construct(
        public string $competitionId,
        public EditCompetition $competition,
        public null|EditCompetitionRound $roundEdit = null,
        public null|AddCompetitionRound $newRound = null,
        // Into another organization, or out of one
        public null|AssignEventToOrganization $organization = null,
    ) {
        if ($competition->competitionId !== $competitionId) {
            throw new \InvalidArgumentException('The event edited must be the one locked.');
        }

        if ($roundEdit !== null && $roundEdit->competitionId !== $competitionId) {
            throw new \InvalidArgumentException('The round edited must belong to the event.');
        }

        if ($newRound !== null && $newRound->competitionId !== $competitionId) {
            throw new \InvalidArgumentException('The new round must belong to the event.');
        }

        if ($organization !== null && ($organization->kind !== OrganizationItemKind::Competition || $organization->itemId !== $competitionId)) {
            throw new \InvalidArgumentException('The organization is the event\'s.');
        }
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}
