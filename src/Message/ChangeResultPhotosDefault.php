<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Show new photos to others" in Edit profile (docs/features/result-photos.md §1): how the "Show to others" switch of
 * a new result's photos starts in the add/edit form. Publishes nothing by itself - no result's photos change.
 */
readonly final class ChangeResultPhotosDefault
{
    public function __construct(
        public string $playerId,
        public bool $showNewPhotos,
    ) {
    }
}
