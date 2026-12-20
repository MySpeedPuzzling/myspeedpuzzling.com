<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The objects of unofficial results' photos that no row holds any more - dispatched after the commit that let go of
 * them (DispatchAfterCurrentBusStamp), best effort (UnofficialResultPhotos::delete())
 */
readonly final class DeleteUnofficialResultPhotos
{
    /**
     * @param list<string> $paths
     */
    public function __construct(
        public array $paths,
    ) {
    }
}
