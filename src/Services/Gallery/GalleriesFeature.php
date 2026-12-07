<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Whether player galleries are on (docs/features/feature_flags.md "GALLERIES"): albums, sharing the photo wall, the
 * `/g/` links and their card - and the 3-album cap of free players, which has no flag of its own (Jan, Q 7). Off by
 * default; never switched on between a store submission and its approval (docs/features/galleries.md D14).
 */
readonly final class GalleriesFeature
{
    public function __construct(
        #[Autowire(param: 'galleries')]
        private bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
