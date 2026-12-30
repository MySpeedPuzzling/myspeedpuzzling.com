<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PuzzlePictures\SharedBoxPicture;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Whether the add/edit-time form asks for a photo of the puzzle's box (ResultBoxPhoto): the puzzle exists, nothing about it
 * is hidden, it shows no picture of its box and none waits for a moderator.
 *
 * BoxPictureToSuggest::now() has the same answer with the picture itself, in four statements - the add form is opened far too
 * often for that. Every condition here is the shared piece of its rule; ResultBoxPhotoTest compares the two.
 */
readonly final class IsBoxPhotoMissing
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetPuzzleBoxes $getPuzzleBoxes,
    ) {
    }

    /**
     * One statement. A second one only for a puzzle sold in a box with others whose photo is there: whether the puzzle shows
     * that photo is decided in one place, SharedBoxPicture.
     */
    public function ofPuzzle(string $puzzleId): bool
    {
        if (Uuid::isValid($puzzleId) === false) {
            return false;
        }

        $hidden = PuzzleArtists::sqlHidden('puzzle');
        $notSecret = PuzzleSecrecy::sqlNotSecret('puzzle');
        $boxPicture = GetPuzzlePictures::sqlBoxPicture('puzzle');
        $waits = GetPendingPuzzleProposals::sqlWaitsForBoxPicture('puzzle');

        /** @var false|array{is_in_a_pictured_box: bool} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT EXISTS (
    SELECT 1
    FROM puzzle_box_item
    INNER JOIN puzzle_box ON puzzle_box.id = puzzle_box_item.puzzle_box_id
    WHERE puzzle_box_item.puzzle_id = puzzle.id AND puzzle_box.image IS NOT NULL
) AS is_in_a_pictured_box
FROM puzzle
WHERE puzzle.id = :puzzleId
    AND NOT {$hidden}
    AND {$notSecret}
    AND {$boxPicture} IS NULL
    AND NOT {$waits}
SQL,
            ['puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
        );

        if ($row === false) {
            return false;
        }

        return $row['is_in_a_pictured_box'] === false || SharedBoxPicture::boxOf($this->getPuzzleBoxes->ofPuzzle($puzzleId)) === null;
    }
}
