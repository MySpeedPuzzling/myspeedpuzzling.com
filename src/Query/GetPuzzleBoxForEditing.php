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
        /** @var false|array{name: string, ean: null|string, puzzles_count: int} $box */
        $box = Uuid::isValid($boxId)
            ? $this->database->fetchAssociative('SELECT name, ean, puzzles_count FROM puzzle_box WHERE id = :id', ['id' => $boxId])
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

        return new PuzzleBoxEditor(strtolower($boxId), $box['name'], $box['puzzles_count'], $places, $this->puzzlesOf($places), $box['ean']);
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
            return new PuzzleBoxEditor(null, $draft->name, $draft->puzzlesCount, $draft->places, $puzzles);
        }

        $box = $this->box($boxId);
        $new = array_filter($draft->places, static fn (PuzzleBoxPlace $place): bool => isset($box->puzzles[$place->puzzleId]) === false);
        // The same day twice stands side by side, so a puzzle the catalogue has twice is seen
        $places = PuzzleBoxPlace::inNumberOrder([...$box->places, ...array_values($new)]);
        $inside = count(array_filter($places, static fn (PuzzleBoxPlace $place): bool => $place->wholeAsOne === false));

        return new PuzzleBoxEditor($boxId, $box->name, max($box->puzzlesCount, $inside), $places, [...$box->puzzles, ...$puzzles], $box->ean);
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
        );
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
