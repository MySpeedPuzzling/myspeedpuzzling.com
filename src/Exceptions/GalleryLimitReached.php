<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A free player (or a lapsed member) at the free cap of albums asked for one more (GalleryLimits::forMembership()).
 */
final class GalleryLimitReached extends \Exception
{
    public function __construct(
        public readonly int $cap,
    ) {
        parent::__construct(sprintf('At most %d galleries without a membership.', $cap));
    }
}
