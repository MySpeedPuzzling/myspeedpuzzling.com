<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Show my partners' photos on my profile" on Settings → Privacy (docs/features/result-photos.md "Hide from my profile"): all
 * pair/team results somebody else added at once. What was hidden one by one stays stored and counts again when it is on.
 */
readonly final class ChangePartnersPhotosOnProfile
{
    public function __construct(
        public string $playerId,
        public bool $show,
    ) {
    }
}
