<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\UnofficialResults;

/**
 * One accepted unofficial result as everybody sees it on the round's results page (venue-parts.md §5 "Who sees what") -
 * no place, never the note nor the photo. `playerId` / `playerCode` only when the viewer may see the player; a private
 * one (`masked`) is "Private puzzler" in place of the first name, the others as typed. `opensPlayerCard`: a tap on the name
 * opens the player card - the sender's own account, or a participant whose link is proven (ParticipantLinkProven).
 */
readonly final class PublicUnofficialResult
{
    /**
     * @param list<string> $names the first one the player's when there is a player
     */
    public function __construct(
        public string $id,
        public array $names,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $missingPieces,
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
        public null|string $playerCountry,
        public bool $masked,
        public bool $isViewers,
        public bool $opensPlayerCard,
    ) {
    }

    /**
     * The names after the first (a pair's / team's partners)
     *
     * @return list<string>
     */
    public function partners(): array
    {
        return array_slice($this->names, 1);
    }
}
