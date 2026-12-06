<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Photos of the player's own copy of a collection puzzle (docs/features/collections/home-collection/README.md "Photos
 * of your copy", D2/D3): private objects under `private/copies/<playerId>/`, never served through the images host.
 */
final class CopyPhotoLimits
{
    /** Adding refuses a 7th photo; two items becoming one keep every photo of both (a merge never deletes a photo) */
    public const int MAX_PER_ITEM = 6;

    public const int CAPTION_MAX = 80;

    /** Every copy photo object lives under this prefix - the images host denies it (`.docker/nginx-imgproxy.conf`) */
    public const string STORAGE_PREFIX = 'private/copies/';

    /**
     * The player's own directory of copy photos - account deletion deletes it whole (DeletePlayerStoredFilesHandler).
     */
    public static function directoryOf(string $playerId): string
    {
        return self::STORAGE_PREFIX . strtolower($playerId) . '/';
    }
}
