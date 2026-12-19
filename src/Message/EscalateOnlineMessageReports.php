<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A guest's report of a lounge message that no host answered within a day goes to MySpeedPuzzling's admins
 * (venue-parts.md §4 "Reports and the app stores"): a content_report with the copy of the text. Run by
 * `myspeedpuzzling:prune-online-messages` (daily).
 */
readonly final class EscalateOnlineMessageReports
{
}
