<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;

readonly final class ReportContent
{
    public function __construct(
        public string $reporterId,
        public ReportedContentType $subjectType,
        public string $subjectId,
        public ContentReportReason $reason,
        public null|string $details,
    ) {
    }
}
