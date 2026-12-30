<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PuzzleBoxPictureRecord;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * The one place that reads a puzzle's pictures beside its main one (docs/features/puzzle-pictures.md). While the puzzle or
 * its picture is hidden there is nothing, for its organisers too: a box says the name, the brand and the number, and a
 * second picture would say that there is one. PuzzlePicturesReadInOnePlaceTest lists who else may name the table.
 */
readonly final class GetPuzzlePictures
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The box picture of the puzzle row `$puzzleAlias` as {path, ratio}, null for none - for a statement that reads the
     * puzzle anyway (GetPuzzleSummary), so a page asks nothing more for it. Bind :now as 'Y-m-d H:i:s', read it with
     * fromJson().
     */
    public static function sqlBoxPicture(string $puzzleAlias): string
    {
        // Without a main picture there is nothing to stand beside
        $hidden = PuzzleArtists::sqlHidden($puzzleAlias);

        return <<<SQL
(SELECT json_build_object('path', box_picture.path, 'ratio', box_picture.ratio)
    FROM puzzle_picture box_picture
    WHERE box_picture.puzzle_id = {$puzzleAlias}.id AND box_picture.kind = 'box' AND {$puzzleAlias}.image IS NOT NULL AND NOT {$hidden})
SQL;
    }

    public static function fromJson(null|string $json): null|StoredPicture
    {
        $picture = $json !== null ? json_decode($json, true) : null;

        if (is_array($picture) === false || is_string($picture['path'] ?? null) === false) {
            return null;
        }

        $ratio = $picture['ratio'] ?? null;

        return new StoredPicture($picture['path'], is_int($ratio) || is_float($ratio) ? (float) $ratio : null);
    }

    /**
     * Whether the puzzle and its picture are shown to everybody - only then a box picture is, and may come.
     */
    public function mayShow(string $puzzleId): bool
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        return $this->database->fetchOne(
            "SELECT NOT {$hidden} FROM puzzle WHERE puzzle.id = :puzzleId",
            ['puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        ) === true;
    }

    /**
     * The puzzle's own box picture as its page shows it.
     */
    public function boxPicture(string $puzzleId): null|StoredPicture
    {
        $boxPicture = self::sqlBoxPicture('puzzle');
        $json = $this->database->fetchOne(
            "SELECT {$boxPicture} FROM puzzle WHERE puzzle.id = :puzzleId",
            ['puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        return self::fromJson(is_string($json) ? $json : null);
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, string> Puzzle id => the path of its box picture, for those that have one (the merge review)
     */
    public function boxPicturePathsForModerators(array $puzzleIds): array
    {
        $hidden = PuzzleArtists::sqlHidden('puzzle');

        /** @var array<string, string> $paths */
        $paths = $this->database->executeQuery(
            <<<SQL
SELECT box_picture.puzzle_id, box_picture.path
FROM puzzle_picture box_picture
INNER JOIN puzzle ON puzzle.id = box_picture.puzzle_id
WHERE box_picture.puzzle_id IN (:puzzleIds) AND box_picture.kind = 'box' AND NOT {$hidden}
SQL,
            [
                'puzzleIds' => $puzzleIds,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllKeyValue();

        return $paths;
    }

    public function boxPictureForModerators(string $puzzleId): null|PuzzleBoxPictureRecord
    {
        if (Uuid::isValid($puzzleId) === false) {
            return null;
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');

        /** @var false|array{path: string, added_at: string, added_by_id: null|string, added_by_name: null|string, added_by_code: null|string} $row */
        $row = $this->database->executeQuery(
            <<<SQL
SELECT box_picture.path, box_picture.added_at, player.id AS added_by_id, player.name AS added_by_name, player.code AS added_by_code
FROM puzzle_picture box_picture
INNER JOIN puzzle ON puzzle.id = box_picture.puzzle_id
LEFT JOIN player ON player.id = box_picture.added_by_id
WHERE box_picture.puzzle_id = :puzzleId AND box_picture.kind = 'box' AND NOT {$hidden}
SQL,
            [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new PuzzleBoxPictureRecord(
            path: $row['path'],
            addedAt: new DateTimeImmutable($row['added_at']),
            addedById: $row['added_by_id'],
            addedByName: $row['added_by_name'],
            addedByCode: $row['added_by_code'],
        );
    }
}
