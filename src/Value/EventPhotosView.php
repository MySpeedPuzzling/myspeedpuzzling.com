<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The tabs of an event's Photos page (docs/features/galleries.md §6.2): `?view=official|community`. Official opens only
 * when it has photos or for the event's team; otherwise the page opens on Community - a requested tab that is not shown
 * falls back to it.
 */
enum EventPhotosView: string
{
    case Official = 'official';
    case Community = 'community';

    public static function chosen(mixed $requested, bool $officialShown, bool $officialHasPhotos): self
    {
        $view = is_string($requested) ? self::tryFrom($requested) : null;

        if ($view === self::Official && $officialShown) {
            return self::Official;
        }

        if ($view === self::Community) {
            return self::Community;
        }

        return $officialHasPhotos ? self::Official : self::Community;
    }
}
