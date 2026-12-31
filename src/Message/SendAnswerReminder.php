<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * One e-mail of AskForMissingAnswers, sent async. It carries the address it was recorded for: a changed or erased one gets nothing.
 */
readonly final class SendAnswerReminder
{
    public function __construct(
        public string $participantId,
        public string $email,
    ) {
    }
}
