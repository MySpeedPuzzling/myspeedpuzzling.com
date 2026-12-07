<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * Caps and storage paths of event photos (docs/features/galleries.md §2.2, §2.4). Both kinds live under the event's
 * own directory, named by a fresh uuid7 - **no player id in any path**, so a masked uploader is never identified by an
 * image URL. Nothing else is ever stored below `competitions/<uuid>/photos/` or `competitions/<uuid>/community/` (an
 * event's logo is `competitions/<id>-<time>.<ext>`, one level up), so isEventPhotoPath() is what the clean-ups
 * (DeleteEventPhotoFiles, the prune) trust before they delete anything.
 */
final class EventPhotoLimits
{
    public const int COMMUNITY_PER_PLAYER_PER_EVENT = 50;
    public const int OFFICIAL_PER_EVENT = 500;
    public const string STORAGE_ROOT = 'competitions/';

    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public static function pathForOfficial(string $competitionId): string
    {
        return self::path($competitionId, 'photos');
    }

    public static function pathForCommunity(string $competitionId): string
    {
        return self::path($competitionId, 'community');
    }

    /**
     * An object of either kind - and nothing else under `competitions/`
     */
    public static function isEventPhotoPath(string $path): bool
    {
        return preg_match('~^' . self::STORAGE_ROOT . self::UUID . '/(?:photos|community)/' . self::UUID . '\.jpg$~D', $path) === 1;
    }

    private static function path(string $competitionId, string $directory): string
    {
        if (Uuid::isValid($competitionId) === false) {
            throw new \InvalidArgumentException('An event photo belongs to an event: a uuid.');
        }

        return sprintf(self::STORAGE_ROOT . '%s/%s/%s.jpg', strtolower($competitionId), $directory, Uuid::uuid7()->toString());
    }
}
