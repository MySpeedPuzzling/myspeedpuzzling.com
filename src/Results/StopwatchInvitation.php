<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * "Eva wants to puzzle with you", in the bell, on the phone and on the shelf
 */
readonly final class StopwatchInvitation
{
    public function __construct(
        public string $stopwatchId,
        public string $ownerId,
        public string $ownerName,
        public null|string $ownerAvatar,
        public null|CountryCode $ownerCountry,
        // Private for the reader: named, because they asked the reader to join, but without a face
        public bool $isOwnerPrivate,
        // None chosen yet, or secret for the reader: both look the same
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $puzzleImage,
        public bool $isStarted,
        public bool $isRunning,
        // They have answered: nothing is left to ask
        public bool $isJoined,
    ) {
    }
}
