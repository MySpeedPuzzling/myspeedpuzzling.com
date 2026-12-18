<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\OnlineMessageReportAnswer;

/**
 * A host answers a report on the moderation page (venue-parts.md §4 "Moderation", block 4): Delete the message, Keep
 * it, or Remove the person (the message deleted, its writer taken out of the lounge - the controller then dispatches
 * TakePersonOutOfVenue). Every open report of the same message gets the answer. Logged.
 */
readonly final class AnswerOnlineMessageReport
{
    public function __construct(
        public string $competitionId,
        public string $reportId,
        public OnlineMessageReportAnswer $answer,
        public string $hostPlayerId,
    ) {
    }
}
