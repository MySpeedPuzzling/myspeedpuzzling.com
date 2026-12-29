<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Pictures beside a puzzle's main one for tests - never in the shared fixtures, whose puzzles carry query budgets.
 */
final class PuzzlePictureSeeding
{
    /**
     * @return string the row's id
     */
    public static function picture(Connection $database, string $puzzleId, string $path, string $kind = 'box', int $position = 0, null|string $addedBy = PlayerFixture::PLAYER_REGULAR): string
    {
        $id = Uuid::uuid7()->toString();
        $database->insert('puzzle_picture', [
            'id' => $id,
            'puzzle_id' => $puzzleId,
            'kind' => $kind,
            'path' => $path,
            'ratio' => 1.5,
            'position' => $position,
            'added_by_id' => $addedBy,
            'added_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * @return list<array{id: string, puzzle: string, kind: string, path: string, position: int}> of these puzzles, by path
     */
    public static function rows(Connection $database, string ...$puzzleIds): array
    {
        /** @var list<array{id: string, puzzle: string, kind: string, path: string, position: int}> $rows */
        $rows = $database->executeQuery(
            'SELECT id, puzzle_id AS puzzle, kind, path, position FROM puzzle_picture WHERE puzzle_id IN (:ids) ORDER BY path',
            ['ids' => $puzzleIds],
            ['ids' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return $rows;
    }

    public static function photo(int $width = 60, int $height = 40): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'puzzle_picture_') . '.jpg';
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }
}
