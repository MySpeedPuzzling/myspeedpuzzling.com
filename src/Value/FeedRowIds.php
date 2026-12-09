<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * A group card's rows in a URL (hub_feed_group, docs/features/home-feed/ranking.md "Group rows load on open"): feed_event ids, each as 22
 * base64url characters, joined by dots - 23 characters a row instead of 37. Only ids of the log, never a player id; the
 * frame reads them through every condition of the feed again, so a made-up list shows nothing the viewer may not see.
 */
final class FeedRowIds
{
    // A group is one session or one puzzle's finishes close together (the busiest 2-hour block held ~250 rows); more is no list of ours
    public const int MAX = 500;

    /**
     * @param list<string> $ids
     */
    public static function encode(array $ids): string
    {
        return implode('.', array_map(
            static fn (string $id): string => rtrim(strtr(base64_encode(Uuid::fromString($id)->getBytes()), '+/', '-_'), '='),
            $ids,
        ));
    }

    /**
     * The ids in their order; anything that is no id is left out, at most MAX
     *
     * @return list<string>
     */
    public static function decode(null|string $encoded): array
    {
        if ($encoded === null || $encoded === '') {
            return [];
        }

        $ids = [];

        foreach (array_slice(explode('.', $encoded), 0, self::MAX) as $key) {
            if (preg_match('/^[A-Za-z0-9_-]{22}$/', $key) !== 1) {
                continue;
            }

            $bytes = base64_decode(strtr($key, '-_', '+/') . '==', true);

            if ($bytes === false || strlen($bytes) !== 16) {
                continue;
            }

            $ids[] = Uuid::fromBytes($bytes)->toString();
        }

        return array_values(array_unique($ids));
    }
}
