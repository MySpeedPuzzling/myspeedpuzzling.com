<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\ReportStatus;

readonly final class ReportDetail
{
    public function __construct(
        public string $reportId,
        public null|string $reporterName,
        public null|string $reporterCode,
        public null|string $reporterId,
        public null|string $reportedPlayerName,
        public null|string $reportedPlayerCode,
        public null|string $reportedPlayerId,
        public string $conversationId,
        public string $reason,
        public ReportStatus $status,
        public DateTimeImmutable $reportedAt,
        public null|string $puzzleName = null,
        public null|DateTimeImmutable $resolvedAt = null,
        public null|string $resolvedByName = null,
        public null|string $adminNote = null,
    ) {
    }
}
