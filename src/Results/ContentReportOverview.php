<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;

readonly final class ContentReportOverview
{
    public function __construct(
        public string $reportId,
        public ReportedContentType $subjectType,
        public string $subjectId,
        public ContentReportReason $reason,
        public null|string $details,
        public string $contentSnapshot,
        public ReportStatus $status,
        public DateTimeImmutable $reportedAt,
        // Null once the reporter deleted their account
        public null|string $reporterName,
        public null|string $reporterCode,
        // Null once the reported player deleted their account (or a result nobody tracked)
        public null|string $reportedPlayerId,
        public null|string $reportedPlayerName,
        public null|string $reportedPlayerCode,
        public null|DateTimeImmutable $resolvedAt,
        public null|string $resolvedByName,
        public null|string $adminNote,
    ) {
    }
}
