<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The owner turns the opt-in public page of their Puzzled year on or off (docs/features/puzzled-2026.md "The public
 * page"). A private owner turns it on only with `$privateOwnerConfirmed` - they saw the warning.
 */
readonly final class ChangePuzzledPublicPage
{
    public function __construct(
        public string $playerId,
        public int $year,
        public bool $enabled,
        public bool $privateOwnerConfirmed = false,
    ) {
    }
}
