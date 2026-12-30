<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GuestLinkAskedBy;

/**
 * The question as whoever answers it sees it (docs/features/pairs-and-teams/guest-claims.md): the player asked by
 * the member, or the member asked by the player.
 */
readonly final class GuestLinkRequestDetail
{
    public function __construct(
        public string $requestId,
        public GuestLinkAskedBy $askedBy,
        // Whoever asked - the other person of the question
        public string $askerId,
        public string $askerLabel,
        // To whoever answers: named here all the same, but without a card
        public bool $isAskerPrivate,
        public string $guestName,
        public bool $pending,
        public null|bool $accepted,
        /** @var list<PuzzlingTeamTime> The results the guest is part of - what accepting adds to the player's history */
        public array $results,
        /** @var list<GuestLinkDouble> Solves the player saved too - their own copy goes when it carries nothing of its own */
        public array $doubles = [],
    ) {
    }

    public function isClaim(): bool
    {
        return $this->askedBy === GuestLinkAskedBy::Guest;
    }

    public function removedCopiesCount(): int
    {
        return count(array_filter($this->doubles, static fn (GuestLinkDouble $double): bool => $double->removable));
    }

    public function keptCopiesCount(): int
    {
        return count($this->doubles) - $this->removedCopiesCount();
    }
}
