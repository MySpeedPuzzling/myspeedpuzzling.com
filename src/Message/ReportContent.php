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
        /**
         * "Report photo" in the photo viewer: which of the result's photos (1 = the cover, 2-5 its other photos, in the
         * order the reporter saw them) - the handler reads which file that is
         */
        public null|int $photoPosition = null,
        /**
         * A gallery shared by link is reached by id only with the proof its page rendered (GalleryReportProof,
         * docs/features/galleries.md §4.3) - never its token
         */
        public null|string $galleryProof = null,
    ) {
    }
}
