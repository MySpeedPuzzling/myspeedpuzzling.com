<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A member of the organization's team says whether the librarians of its collection read and answer the requests to borrow
 * from it (organization-collections.md O30).
 */
readonly final class LetLibrariansAnswerRequests
{
    public function __construct(
        public string $playerId,
        public string $collectionId,
        public bool $answer,
    ) {
    }
}
