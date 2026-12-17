<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The player's photo alone, positioned in the round frame (docs/features/settings.md "The photo") - the rest of the
 * profile stays as it is stored.
 */
readonly final class ChangePlayerAvatar
{
    public function __construct(
        public string $playerId,
        public UploadedFile $photo,
    ) {
    }
}
