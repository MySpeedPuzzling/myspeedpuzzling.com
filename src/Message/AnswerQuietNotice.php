<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\QuietNotice;

/**
 * The tap on the line that offers a quiet notice: "Tell me next time" or "No, thanks" (docs/features/quiet-notices.md)
 */
readonly final class AnswerQuietNotice
{
    public function __construct(
        public string $playerId,
        public QuietNotice $notice,
        public bool $isOn,
    ) {
    }
}
