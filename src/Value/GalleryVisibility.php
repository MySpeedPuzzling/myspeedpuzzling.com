<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who sees a player's gallery (docs/features/galleries.md §3.2). The photo wall is only ever `Link` or `OnlyMe`
 * (sharing stopped).
 *
 * Every gate asks GalleryAccess ("shown to this viewer") - never `=== OnlyMe`, which would let a `Chosen` gallery
 * through to everybody (the CollectionVisibility rule).
 */
enum GalleryVisibility: string
{
    case OnlyMe = 'only_me';
    case Chosen = 'chosen';
    case Link = 'link';
    case Profile = 'profile';

    /**
     * Somebody besides the owner may see it at all - who exactly is GalleryAccess's question
     */
    public function isShared(): bool
    {
        return $this !== self::OnlyMe;
    }
}
