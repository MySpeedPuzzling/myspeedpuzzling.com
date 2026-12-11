<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * docs/features/hidden-results.md: how many results a player may keep hidden, and where their photos wait.
 */
final class HiddenResultLimits
{
    /** Waiting or refused rows of one tracker - the 21st is refused */
    public const int MAX_PER_PLAYER = 20;

    /** Every photo of a hidden result lives under this prefix - the images host denies `/private/` (`.docker/nginx-imgproxy.conf`) */
    public const string STORAGE_PREFIX = 'private/hidden-results/';

    /**
     * The player's own directory - account deletion deletes it whole (DeletePlayerStoredFilesHandler).
     */
    public static function directoryOf(string $playerId): string
    {
        return self::STORAGE_PREFIX . strtolower($playerId) . '/';
    }

    public static function objectKey(string $playerId, string $hiddenResultId, int $index): string
    {
        return self::directoryOf($playerId) . strtolower($hiddenResultId) . '/' . $index;
    }
}
