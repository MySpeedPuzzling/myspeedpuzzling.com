<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleProposalField;

/**
 * What waits for a puzzle when somebody suggests a change (GetPendingPuzzleProposals::locks()). A person is locked out of
 * nothing: every field stays open and shows what waits for it, a waiting duplicate report is only mentioned - a merge
 * takes the waiting changes along (PuzzleChangeRequest::puzzleMergedInto()). What waits already is not filed twice
 * (SubmitPuzzleChangeRequestHandler). The internal API is held by both (heldForAutomationAmong()) - an automated caller
 * comes again once it is decided.
 */
readonly final class PendingProposalLocks
{
    /**
     * @param list<PendingFieldProposal> $waiting every field of every pending change request, the oldest request first
     * @param list<ReportedSamePuzzle> $reportedSameAs the other puzzles of the waiting duplicate reports, each once
     */
    public function __construct(
        public bool $mergeRequestPending,
        public array $waiting,
        public array $reportedSameAs = [],
    ) {
    }

    /**
     * What waits for the field - or for a field that says the opposite of it (PuzzleProposalField::lockedTogether()).
     *
     * @return list<PendingFieldProposal>
     */
    public function waitingFor(PuzzleProposalField $field): array
    {
        $together = $field->lockedTogether();

        return array_values(array_filter(
            $this->waiting,
            static fn (PendingFieldProposal $proposal): bool => in_array($proposal->value->field, $together, true),
        ));
    }

    /**
     * What an automated proposal (the internal API) waits for: a field a pending change request changes, and every field
     * while a duplicate report is open - never the names (PuzzleProposalField::locksWhilePending()).
     *
     * @param list<PuzzleProposalField> $fields what a new proposal changes
     * @return list<PuzzleProposalField>
     */
    public function heldForAutomationAmong(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            fn (PuzzleProposalField $field): bool => $field->locksWhilePending()
                && ($this->mergeRequestPending || $this->waitingFor($field) !== []),
        ));
    }
}
