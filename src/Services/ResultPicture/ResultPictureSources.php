<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPicture;

use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;

/**
 * The stored pictures the editor of a result may draw with: the puzzle's own and, for whoever may edit the result, its
 * photos. Each is asked for by a key made of its path (ResultPictureSourceController) - a path is never taken from the
 * browser.
 */
final class ResultPictureSources
{
    /**
     * @return null|string null while the puzzle is a secret (its image is held back) or has none
     */
    public static function boxOf(SolvedPuzzleDetail $result): null|string
    {
        return $result->puzzleImage;
    }

    /**
     * @return list<string> the cover first
     */
    public static function photosOf(SolvedPuzzleDetail $result, string $playerId): array
    {
        if ($result->isEditableBy($playerId) === false || $result->finishedPuzzlePhoto === null) {
            return [];
        }

        return [$result->finishedPuzzlePhoto, ...$result->extraPhotos];
    }

    public static function keyOf(string $path): string
    {
        return substr(hash('sha256', $path), 0, 16);
    }

    public static function pathOf(SolvedPuzzleDetail $result, string $playerId, string $key): null|string
    {
        $box = self::boxOf($result);

        foreach ([...($box !== null ? [$box] : []), ...self::photosOf($result, $playerId)] as $path) {
            if (self::keyOf($path) === $key) {
                return $path;
            }
        }

        return null;
    }
}
