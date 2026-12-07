<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Removes the objects of a removed photo of a player's copy - dispatched with DispatchAfterCurrentBusStamp and routed
 * async, so a rolled-back removal never leaves a row pointing at a deleted object. The handler deletes nothing that a
 * row still references (a copy of the item in another collection shares the objects).
 */
readonly final class DeleteCopyPhotoObjects
{
    /**
     * @param list<string> $paths
     */
    public function __construct(
        public array $paths,
    ) {
    }
}
