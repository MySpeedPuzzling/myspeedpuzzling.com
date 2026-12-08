<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * A reported gallery as the moderation dashboard shows it now (docs/features/galleries.md §7): hidden or not, who sees
 * it, and its current token for the admins' "Open" - read live, never kept in the report's copy (a token in the
 * support e-mail or the stored copy would outlive a reset)
 */
readonly final class ReportedGallery
{
    public function __construct(
        public bool $hidden,
        public GalleryVisibility $visibility,
        public string $shareToken,
    ) {
    }
}
