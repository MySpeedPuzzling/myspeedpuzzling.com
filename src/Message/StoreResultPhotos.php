<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The photo row of a saved result, as the add/edit form sent it (docs/features/result-photos.md §3) - the separate
 * step after the form's own save, which already stored the cover it carried (`form`). Reads the photos uploaded in the
 * background back from the PhotoStash, optimises and strips each one like the cover (ImageOptimizer) and stores it under
 * the tracker's prefix - object storage and ImageMagick take seconds, so outside any transaction; the rows are written
 * by ArrangeResultPhotos, in a transaction of its own. Sent again (the form's automatic resend), it stores nothing twice:
 * an uploaded photo's stored path is made of the result and its upload token.
 *
 * The handler answers a ResultPhotosOutcome.
 */
readonly final class StoreResultPhotos implements HandledOutsideTransaction
{
    /**
     * @param list<string> $refs ResultPhotoRef::toString() in the player's order, the cover first
     * @param null|array{path: string, metadata: null|array<mixed>} $coverBefore the edit form's cover as it was before the
     *        form saved - a photo the form replaced as the cover can still be kept as another photo of the result
     */
    public function __construct(
        public string $solvingTimeId,
        public string $playerId,
        public array $refs,
        public null|array $coverBefore = null,
    ) {
    }
}
