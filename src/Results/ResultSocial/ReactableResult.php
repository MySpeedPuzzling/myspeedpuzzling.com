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

    public function canBeReactedToBy(null|string $playerId): bool
    {
        return $this->reactable && $playerId !== null && $this->isOwnedBy($playerId) === false;
    }

    public function canBeSharedBy(null|string $playerId): bool
    {
        return $this->isPublic && $playerId !== null && $this->trackerId !== null && strtolower($this->trackerId) === strtolower($playerId);
    }
}
