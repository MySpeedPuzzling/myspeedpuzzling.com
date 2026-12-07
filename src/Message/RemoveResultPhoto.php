<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * "Remove photo" on a reported result in the moderation dashboard (docs/features/result-photos.md §5,
 * docs/features/content-reports.md): one photo of the result goes - off the result (TakeResultPhotoOff, in a
 * transaction of its own under the result's lock) and then out of storage, once that committed. Object storage is a
 * slow call, so this message itself runs outside any transaction. A photo the result no longer has changes nothing.
 */
readonly final class RemoveResultPhoto implements HandledOutsideTransaction
{
    public function __construct(
        public string $solvingTimeId,
        public string $path,
        public string $adminId,
        public null|string $reason = null,
    ) {
    }
}
