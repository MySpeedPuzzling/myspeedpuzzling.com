<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Keeps a picture made in the picture editor under a temporary address (SharedPictures,
 * docs/features/result-picture.md) - object storage only, no row, so outside a transaction. The handler answers the path
 * on this site, or null when the content is no picture of the editor.
 */
readonly final class KeepSharedPicture implements HandledOutsideTransaction
{
    public function __construct(
        public string $content,
    ) {
    }
}
