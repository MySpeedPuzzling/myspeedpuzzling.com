<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A line of the "Passed to the team" page (docs/features/moderation-escalation.md): the escalation, the puzzle it is
 * about, and what became of the item - read from the item itself (its status, who decided, the note they left).
 */
readonly final class ModerationEscalationListItem
{
    public function __construct(
        public ModerationEscalationOverview $escalation,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|string $puzzleImage,
        // The item's own state: pending / approved / rejected / outdated / reverted (requests), pending / approved /
        // gone (new puzzles - gone = merged into another puzzle or deleted), pending / marked / trusted / corrected /
        // gone / raised_again (time cases - the scan raised it again after it had ended, new work)
        public string $itemStatus,
        public null|string $decidedByName,
        // What the decider wrote: a rejection reason, or the note of a time decision
        public null|string $decisionNote,
    ) {
    }

    /**
     * Still with the team: not handed back and the item still waits for a decision.
     */
    public function isWaitingForTeam(): bool
    {
        return $this->escalation->isOpen() && $this->itemStatus === 'pending';
    }

    public function outcomeLabel(): string
    {
        if ($this->itemStatus === 'pending') {
            return $this->escalation->isOpen() ? 'Waiting for the team' : 'Back with the moderators';
        }

        return match ($this->itemStatus) {
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'outdated' => 'Already done',
            'reverted' => 'Merge reverted',
            'marked' => 'Needs verification',
            'trusted' => 'Looks fine',
            'corrected' => 'Corrected by the player',
            'one_box' => 'One box',
            'separate_boxes' => 'Separate boxes',
            'same_puzzle' => 'The same puzzle twice',
            'gone' => 'No longer in the queue',
            'raised_again' => 'Raised again since - new work',
            default => ucfirst($this->itemStatus),
        };
    }
}
