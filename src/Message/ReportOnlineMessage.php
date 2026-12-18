<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Report" on somebody else's lounge message (venue-parts.md §4 "Chat", "Reports and the app stores"): an
 * online_message_report for the hosts, with a copy of the text; a signed-in reporter's (the link's player) also a
 * content_report for MySpeedPuzzling's admins at once. Once per message and reporter (a repeat changes nothing).
 */
readonly final class ReportOnlineMessage
{
    public function __construct(
        public string $reportId,
        public string $competitionId,
        public string $messageId,
        public string $reporterParticipantId,
    ) {
    }
}
