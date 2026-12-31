<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The words of one e-mail about missing answers, for the e-mail and for its preview in the organisers' window
 */
readonly final class AnswerReminderEmail
{
    public function __construct(
        public string $subject,
        public string $title,
        // Our markup, what others typed is escaped
        public string $introHtml,
        /** @var non-empty-list<string> */
        public array $questions,
        public string $untilHtml,
        public string $button,
        public string $reply,
    ) {
    }
}
