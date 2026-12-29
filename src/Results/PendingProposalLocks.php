<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleProposalField;

/**
 * What waits for a puzzle when somebody suggests a change (GetPendingPuzzleProposals::locks()): a field a pending change
 * request changes is locked until a moderator decides it; the names are never locked
 * (PuzzleProposalField::locksWhilePending()). A waiting duplicate report locks nothing for a person: a merge takes the
 * waiting changes along (PuzzleChangeRequest::puzzleMergedInto()), so the form only says so. For the internal API it
 * still holds every field (heldForAutomationAmong()) - an automated caller comes again once it is decided.
 */
readonly final class PendingProposalLocks
{
    /**
     * @param array<string, PendingFieldProposal> $waiting the locked fields (PuzzleProposalField values) with what is
     *                                                     proposed for them - the oldest pending proposal of each
     * @param list<ReportedSamePuzzle> $reportedSameAs the other puzzles of the waiting duplicate reports, each once
     */
    public function __construct(
        public bool $mergeRequestPending,
        public array $waiting,
        public array $reportedSameAs = [],
    ) {
    }

    public function isLocked(PuzzleProposalField $field): bool
    {
        return $field->locksWhilePending() && $this->waitingFor($field) !== null;
    }

    /**
     * The pending proposal of the field - or of a field locked together with it (PuzzleProposalField::lockedTogether()).
     */
    public function waitingFor(PuzzleProposalField $field): null|PendingFieldProposal
    {
        foreach ($field->lockedTogether() as $together) {
            if (isset($this->waiting[$together->value])) {
                return $this->waiting[$together->value];
            }
        }

        return null;
    }

    /**
     * The pending proposal waiting for the field is "the box has no barcode" (shown instead of a proposed value).
     */
    public function waitingForEanAbsent(): bool
    {
        return isset($this->waiting[PuzzleProposalField::EanAbsent->value]);
    }

    /**
     * isLocked() by the field's name (a PuzzleProposalField value) - for the templates.
     */
    public function fieldLocked(string $field): bool
    {
        return $this->isLocked(PuzzleProposalField::from($field));
    }

    public function waitingForField(string $field): null|PendingFieldProposal
    {
        return $this->waitingFor(PuzzleProposalField::from($field));
    }

    /**
     * @param list<PuzzleProposalField> $fields what a new proposal changes
     * @return list<PuzzleProposalField> those of them that are locked
     */
    public function lockedAmong(array $fields): array
    {
        return array_values(array_filter($fields, $this->isLocked(...)));
    }

    /**
     * What an automated proposal (the internal API) waits for: the locked fields, and every lockable one while a
     * duplicate report is open.
     *
     * @param list<PuzzleProposalField> $fields what a new proposal changes
     * @return list<PuzzleProposalField>
     */
    public function heldForAutomationAmong(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            fn (PuzzleProposalField $field): bool => $this->isLocked($field) || ($this->mergeRequestPending && $field->locksWhilePending()),
        ));
    }
}
