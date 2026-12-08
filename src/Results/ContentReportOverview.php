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
        // "Report photo": the stored path of the reported photo of a result (docs/features/result-photos.md §5)
        public null|string $photoPath = null,
        /** @var list<string> a reported result's photos as they are now, the cover first */
        public array $resultPhotos = [],
        // A reported gallery as it is now (docs/features/galleries.md §4.3) - null when it is gone or not a gallery
        public null|ReportedGallery $gallery = null,
        // A reported event photo as it is now (docs/features/galleries.md §7) - null when it is gone or not an event photo
        public null|ReportedEventPhoto $eventPhoto = null,
    ) {
    }
}
