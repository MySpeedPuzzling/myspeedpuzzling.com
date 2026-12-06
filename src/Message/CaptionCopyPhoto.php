<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The owner's caption of a photo of their copy ("box back", "missing piece on the left") - empty removes it. The
 * owner's own text: GenericObjectSerializer never prints it to Sentry.
 */
readonly final class CaptionCopyPhoto
{
    public function __construct(
        public string $collectionItemId,
        public string $copyPhotoId,
        public string $playerId,
        public null|string $caption,
    ) {
    }
}
