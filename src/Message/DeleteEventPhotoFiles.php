<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Removes the objects of event photos no row references any more (docs/features/galleries.md §4.2, §4.6): a deleted
 * photo, the photos of a deleted event, a player's Community uploads after their account is deleted.
 *
 * Dispatched with DispatchAfterCurrentBusStamp and routed async (the DeleteCompetitionDisplayImages pattern): it only
 * goes out once the change has committed, so a rolled-back removal never loses a file. The handler deletes nothing
 * still referenced and nothing that is not an event photo (EventPhotoLimits::isEventPhotoPath()).
 */
readonly final class DeleteEventPhotoFiles
{
    /**
     * @param list<string> $paths
     */
    public function __construct(
        public array $paths,
    ) {
    }
}
