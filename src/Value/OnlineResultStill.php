<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\OnlineEntryMedia;

/**
 * The finish photo an online result takes to the profile (OnlineResultPhotoPick): a whole photo (a Finished tap's, the
 * end photo) or one frame of a finish burst - `offset`/`length` say where its JPEG lies inside the burst object.
 */
readonly final class OnlineResultStill
{
    public function __construct(
        public OnlineEntryMedia $media,
        public null|int $offset = null,
        public null|int $length = null,
    ) {
    }

    public function isFrame(): bool
    {
        return $this->offset !== null && $this->length !== null;
    }
}
