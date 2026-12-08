<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whether the player may make one more gallery (docs/features/galleries.md §6.4, §8, Q 7) and which words say why not:
 * - Open: a member, or fewer than GalleryLimits::FREE albums;
 * - NeverMember: at the free cap, never had a membership - "Members have unlimited galleries";
 * - Lapsed: at or above the cap with a membership row that is no longer active (an ended subscription, grant or free
 *   trial) - "N galleries · free players make up to 3. Your galleries stay as they are".
 */
enum GalleryLock: string
{
    case Open = 'open';
    case NeverMember = 'never_member';
    case Lapsed = 'lapsed';

    public function isLocked(): bool
    {
        return $this !== self::Open;
    }
}
