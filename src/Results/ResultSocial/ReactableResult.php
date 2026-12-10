<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * What the reactions and the story card need to know about one result for one viewer (GetReactableResult,
 * docs/features/home-feed/phase-3-reactions-share.md "Reactions: the rules"). Only results the viewer may open come back.
 */
readonly final class ReactableResult
{
    /**
     * @param list<string> $memberIds registered members of a pair/team (empty for a solo result)
     */
    public function __construct(
        public string $timeId,
        public string $puzzleId,
        public null|string $trackerId,
        public array $memberIds,
        // A result that gets a reactions row at all: not needing verification, not unfinished, not a relay leg, not
        // tracker-less, puzzle not secret
        public bool $reactable,
        // Shareable as a story card: reactable, the tracker's own profile public, the puzzle's picture not held back
        public bool $isPublic,
        public null|int $seconds,
        public \DateTimeImmutable $trackedAt,
        // Comments (docs/features/home-feed/phase-4-comments.md "Who may comment"): the same rules as `reactable` - one
        // gate for both features (D-unfinished)
        public bool $commentable = false,
        // Closed only because the time needs verification: its owners (and admins) still read the thread (rule 1)
        public bool $closedForVerification = false,
    ) {
    }

    public function isOwnedBy(null|string $playerId): bool
    {
        if ($playerId === null) {
            return false;
        }

        $playerId = strtolower($playerId);

        return ($this->trackerId !== null && strtolower($this->trackerId) === $playerId)
            || in_array($playerId, array_map('strtolower', $this->memberIds), true);
    }

    /**
     * Everybody who owns it: the tracker and every registered member, once each
     *
     * @return list<string>
     */
    public function ownerIds(): array
    {
        $ids = $this->memberIds;

        if ($this->trackerId !== null) {
            $ids[] = $this->trackerId;
        }

        return array_values(array_unique(array_map('strtolower', $ids)));
    }

    /**
     * An owner's "Hide applause" does not close the result (Jan 2026-12-10, D-optout-reach): it only hides applause
     * from that owner and stops their notifications - others applaud as on any result
     */
    public function canBeReactedToBy(null|string $playerId): bool
    {
        return $this->reactable && $playerId !== null && $this->isOwnedBy($playerId) === false;
    }

    /**
     * New comments and replies: owners comment on their own result too (answering is the point of a thread). An owner's
     * "Hide comments" does not close the result (Jan 2026-12-10, D-optout-reach, D-pairs) - it only hides comments from
     * that owner and stops their notifications
     */
    public function canBeCommentedOnBy(null|string $playerId): bool
    {
        return $this->commentable && $playerId !== null;
    }

    /**
     * Thread rule 1 (docs/features/home-feed/phase-4-comments.md "What a viewer sees of a thread"): the result is
     * commentable, or it is closed only because the time needs verification and the viewer is an owner or an admin.
     * An owner's opt-out does not hide the thread from others (D-optout-reach).
     */
    public function threadShownTo(null|string $viewerId, bool $viewerIsAdmin): bool
    {
        if ($this->commentable) {
            return true;
        }

        return $this->closedForVerification && ($viewerIsAdmin || $this->isOwnedBy($viewerId));
    }

    public function canBeSharedBy(null|string $playerId): bool
    {
        return $this->isPublic && $playerId !== null && $this->trackerId !== null && strtolower($this->trackerId) === strtolower($playerId);
    }
}
