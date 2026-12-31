<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use SpeedPuzzling\Web\Value\TeamWishState;

/**
 * Whom somebody in a pair or team wants on a free place of it (registration.md "Own questions"). The name is as whoever asked wrote it, the
 * account what a yes links - nothing else of it: who may not see that profile reads the same name here.
 */
readonly final class ParticipantsSheetTeamWish implements \JsonSerializable
{
    public function __construct(
        public string $id,
        public string $roundId,
        public string $teamId,
        public string $name,
        public null|string $playerId,
        // Whoever asked, a participant
        public string $askedById,
        // How many a pair or team of the round has
        public int $places,
        public TeamWishState $state,
        // How many are in it: the page counts them itself
        public int $members = 0,
        // Whom the organisers put in for the name: once they are out again, by an undo too, the page asks again
        public null|string $addedAsId = null,
    ) {
    }

    /**
     * @return array{id: string, roundId: string, teamId: string, name: string, playerId: null|string, askedById: string, places: int, addedAsId: null|string}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'roundId' => $this->roundId,
            'teamId' => $this->teamId,
            'name' => $this->name,
            'playerId' => $this->playerId,
            'askedById' => $this->askedById,
            'places' => $this->places,
            'addedAsId' => $this->addedAsId,
        ];
    }
}
