<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Unlisted;

/**
 * What AddUnlistedPuzzle answers: the player's unlisted puzzle - the new one, or the one they had already (the same name,
 * pieces and brand are one unlisted puzzle, wherever it came from).
 */
readonly final class UnlistedPuzzleAdded
{
    public function __construct(
        public string $unlistedPuzzleId,
        public bool $alreadyThere,
        /** It was in another collection until now: whoever saved it is told, or it would seem to have vanished there */
        public null|UnlistedCollectionPlace $movedFrom = null,
        /** They matched it with a catalogue puzzle already: it is no unlisted puzzle any more and was put nowhere */
        public bool $matchedBefore = false,
        /** ... and that puzzle */
        public null|string $matchedPuzzleId = null,
        /** The form was sent again with another puzzle in it, and the first one lies beside it */
        public null|UnlistedPuzzleStillThere $stillThere = null,
    ) {
    }
}
