<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The photos of one result among the tiles of a photo row or grid (docs/features/result-photos.md "As built: phase 3"):
 * the tiles of one result stand next to each other (the list goes result by result), and the viewer opened from any of
 * them shows every photo of that result - also those the row or the page has no tile for.
 */
readonly final class SharedResultPhotoGroup
{
    /**
     * @param non-empty-array<int, SharedResultPhoto> $tiles tile index (0-based, over the whole row or page) => photo
     */
    public function __construct(
        public SharedResultPhoto $result,
        public array $tiles,
    ) {
    }

    /**
     * @param list<SharedResultPhoto> $photos in the list's order
     * @return list<self>
     */
    public static function group(array $photos): array
    {
        $groups = [];
        $tiles = [];

        foreach ($photos as $index => $photo) {
            if ($tiles !== [] && reset($tiles)->timeId !== $photo->timeId) {
                $groups[] = new self(reset($tiles), $tiles);
                $tiles = [];
            }

            $tiles[$index] = $photo;
        }

        if ($tiles !== []) {
            $groups[] = new self(reset($tiles), $tiles);
        }

        return $groups;
    }

    /**
     * Every photo of the result in its order, as the viewer lists them: the tile showing it (its index), or null for a
     * photo without a tile here (a hidden link of the viewer)
     *
     * @return list<array{path: string, tile: null|int}>
     */
    public function items(): array
    {
        $tileOfPath = [];

        foreach ($this->tiles as $index => $photo) {
            $tileOfPath[$photo->path] = $index;
        }

        $items = [];

        foreach ($this->result->resultPhotos as $path) {
            $items[] = ['path' => $path, 'tile' => $tileOfPath[$path] ?? null];
        }

        return $items;
    }
}
