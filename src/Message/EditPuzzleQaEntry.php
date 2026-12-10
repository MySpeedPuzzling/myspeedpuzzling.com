<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The author changes their question (until its first answer), answer (15 minutes) or tip (any time).
 */
readonly final class EditPuzzleQaEntry
{
    public function __construct(
        public string $entryId,
        public string $playerId,
        public string $text,
        public null|string $language,
    ) {
    }
}
