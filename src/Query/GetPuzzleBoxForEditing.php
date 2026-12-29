<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Results\PuzzleBoxEditor;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDrafter;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;
use SpeedPuzzling\Web\Value\PuzzleToBox;

/**
 * A box for the moderators: one that exists, or the draft of a card - joined with the box some of its puzzles are in.
 */
readonly final class GetPuzzleBoxForEditing
{
    public function __construct(
        private Connection $database,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PuzzleIsStillSecret
     */
    public function box(string $boxId): PuzzleBoxEditor
    {
        /** @var false|array{name: string, name_language: null|string, alternative_names: null|string, ean: null|string, puzzles_count: int, image: null|string} $box */
        $box = Uuid::isValid($boxId)
            ? $this->database->fetchAssociative('SELECT name, name_language, alternative_names, ean, puzzles_count, image FROM puzzle_box WHERE id = :id', ['id' => $boxId])
            : false;

        if ($box === false) {
            throw new PuzzleBoxNotFound();
        }

        /** @var list<array{puzzle_id: string, label: null|string, whole_as_one: bool}> $items */
        $items = $this->database->fetchAllAssociative(
            'SELECT puzzle_id, label, whole_as_one FROM puzzle_box_item WHERE puzzle_box_id = :id ORDER BY position, id',
            ['id' => $boxId],
        );
        $this->assertNoneIsSecret(array_column($items, 'puzzle_id'));
        $places = array_map(static fn (array $item): PuzzleBoxPlace => new PuzzleBoxPlace($item['puzzle_id'], $item['label'], $item['whole_as_one']), $items);

        return new PuzzleBoxEditor(
            strtolower($boxId),
            $box['name'],
            $box['puzzles_count'],
            $places,
            $this->puzzlesOf($places),
            $box['ean'],
            image: $box['image'],
            boxPhotos: $this->boxPhotosAmong(array_column($items, 'puzzle_id')),
            alternativeNames: PuzzleNames::fromJson($box['alternative_names']),
            nameLanguage: $box['name_language'],
        );
    }

    /**
     * @param list<string> $puzzleIds
     *
     * @throws PuzzleBoxNotFound
     * @throws PuzzleIsStillSecret
     */
    public function draft(array $puzzleIds): PuzzleBoxEditor
    {
        $boxId = $this->getPuzzleBoxAnswers->boxWithMostOf($puzzleIds);
        $puzzles = $this->getPuzzleOverview->byIds($puzzleIds);
        $draft = PuzzleBoxDrafter::draft(array_values(array_map(
            static fn (PuzzleOverview $puzzle): PuzzleToBox => new PuzzleToBox($puzzle->puzzleId, $puzzle->puzzleName, $puzzle->piecesCount),
            $puzzles,
        )));

        if ($boxId === null) {
            return new PuzzleBoxEditor(null, $draft->name, $draft->puzzlesCount, $draft->places, $puzzles, boxPhotos: $this->boxPhotosAmong(array_keys($puzzles)));
        }

        $box = $this->box($boxId);
        $new = array_filter($draft->places, static fn (PuzzleBoxPlace $place): bool => isset($box->puzzles[$place->puzzleId]) === false);
        // The same day twice stands side by side, so a puzzle the catalogue has twice is seen
        $places = PuzzleBoxPlace::inNumberOrder([...$box->places, ...array_values($new)]);

        return new PuzzleBoxEditor(
            $boxId,
            $box->name,
            max($box->puzzlesCount, PuzzleBoxPlace::countInside($places)),
            $places,
            [...$box->puzzles, ...$puzzles],
            $box->ean,
            image: $box->image,
            boxPhotos: [...$box->boxPhotos, ...$this->boxPhotosAmong(array_keys($puzzles))],
            alternativeNames: $box->alternativeNames,
            nameLanguage: $box->nameLanguage,
        );
    }

    /**
     * The box with a suggested change in it: what is suggested to be added is ticked, what does not belong is not.
     */
    public function filledIn(PuzzleBoxEditor $box, PuzzleBoxProposal $proposal): PuzzleBoxEditor
    {
        $puzzles = [...$box->puzzles, ...$this->puzzlesOf($proposal->toAdd)];
        $mainName = $proposal->name ?? $box->name;

        return new PuzzleBoxEditor(
            $box->boxId,
            $mainName,
            $proposal->puzzlesCount ?? $box->puzzlesCount,
            PuzzleBoxPlace::inNumberOrder([...$box->places, ...$proposal->toAdd]),
            $puzzles,
            $box->ean,
            $proposal->toRemove,
            $box->image,
            $this->boxPhotosAmong(array_keys($puzzles)),
            $proposal->otherNames->applyTo($box->alternativeNames->cleanedFor($mainName))->cleanedFor($mainName),
            $proposal->changesLanguage ? $proposal->language : $box->nameLanguage,
        );
    }

    /**
     * What a refused form had, with the puzzles that were only added in it.
     *
     * @param list<PuzzleBoxPlace> $submitted
     */
    public function resubmitted(PuzzleBoxEditor $editor, string $name, null|int $puzzlesCount, array $submitted): PuzzleBoxEditor
    {
        $ticked = array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $submitted);
        $left = array_values(array_filter($editor->places, static fn (PuzzleBoxPlace $place): bool => in_array($place->puzzleId, $ticked, true) === false));
        $puzzles = [...$editor->puzzles, ...$this->puzzlesOf($submitted)];
        $submitted = array_values(array_filter($submitted, static fn (PuzzleBoxPlace $place): bool => isset($puzzles[$place->puzzleId])));

        return new PuzzleBoxEditor(
            $editor->boxId,
            $name,
            $puzzlesCount ?? $editor->puzzlesCount,
            [...$submitted, ...$left],
            $puzzles,
            $editor->ean,
            array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $left),
            $editor->image,
            $this->boxPhotosAmong(array_keys($puzzles)),
        );
    }

    /**
     * Whose picture is a photo of a box, as the image pipeline saw the picture the puzzle has now.
     *
     * @param array<string> $puzzleIds
     * @return array<string, bool> By puzzle id: whether the text on the box says that there are several inside
     */
    private function boxPhotosAmong(array $puzzleIds): array
    {
        $fingerprint = PuzzleImageFingerprint::sql('puzzle.image');

        /** @var array<string, bool> $photos */
        $photos = $this->database->fetchAllKeyValue(<<<SQL
SELECT puzzle.id, COALESCE(jsonb_typeof(box_text.result -> 'multiPack') = 'object', false)
FROM puzzle
INNER JOIN puzzle_image_analysis artwork ON artwork.puzzle_id = puzzle.id AND artwork.analyzer = 'artwork'
    AND artwork.image_fingerprint = {$fingerprint} AND artwork.result ->> 'kind' IN ('box_front', 'box_angled')
LEFT JOIN puzzle_image_analysis box_text ON box_text.puzzle_id = puzzle.id AND box_text.analyzer = 'box_text'
    AND box_text.image_fingerprint = {$fingerprint}
WHERE puzzle.id IN (:puzzleIds)
ORDER BY puzzle.id
SQL, ['puzzleIds' => $puzzleIds], ['puzzleIds' => ArrayParameterType::STRING]);

        return $photos;
    }

    /**
     * A box with a puzzle a competition keeps secret by now waits for the reveal, as a card with one does.
     *
     * @param array<string> $puzzleIds
     *
     * @throws PuzzleIsStillSecret
     */
    private function assertNoneIsSecret(array $puzzleIds): void
    {
        $secret = $this->database->fetchOne(
            'SELECT p.id FROM puzzle p WHERE p.id IN (:puzzleIds) AND ' . PuzzleSecrecy::sqlSecret('p') . ' LIMIT 1',
            ['puzzleIds' => $puzzleIds, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            ['puzzleIds' => ArrayParameterType::STRING],
        );

        if (is_string($secret)) {
            throw new PuzzleIsStillSecret($secret);
        }
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @return array<string, PuzzleOverview>
     */
    private function puzzlesOf(array $places): array
    {
        return $this->getPuzzleOverview->byIds(array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $places));
    }
}
