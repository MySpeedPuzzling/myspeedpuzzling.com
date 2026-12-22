<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Changes a confirmed box. A puzzle that stays keeps its row (PuzzleBoxItem is changed in place); nothing changed,
 * nothing logged.
 */
#[AsMessageHandler]
readonly final class EditPuzzleBoxHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private PlayerRepository $playerRepository,
        private PuzzleBoxDecisionLog $decisionLog,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws InvalidPuzzleBox
     */
    public function __invoke(EditPuzzleBox $message): void
    {
        $box = $this->puzzleBoxRepository->get($message->boxId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        // One is enough here: a merge may have left the box with a single known puzzle
        if ($message->places === []) {
            throw new InvalidPuzzleBox('A box needs its puzzles - undo the box instead.');
        }

        $this->contents->lock([...$this->puzzleBoxRepository->puzzleIdsOf($box), ...array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $message->places)]);
        $content = $this->contents->check($message->name, $message->places, $message->puzzlesCount, $message->eans);
        $itemsBefore = $this->puzzleBoxRepository->itemsOf($box);
        $before = PuzzleBoxDecisionLog::snapshot($box, $itemsBefore);

        // --- validated, now apply ---

        $box->change($content->name, $content->eans, $content->puzzlesCount);
        $left = [];

        foreach ($itemsBefore as $item) {
            $left[strtolower($item->puzzle->id->toString())] = $item;
        }

        $items = [];

        foreach ($content->places as $index => $place) {
            $key = strtolower($place->puzzleId);
            $item = $left[$key] ?? null;
            unset($left[$key]);

            if ($item === null) {
                $item = new PuzzleBoxItem(Uuid::uuid7(), $box, $content->puzzleOf($place), $index + 1);
                $this->puzzleBoxRepository->saveItem($item);
            }

            $item->change($index + 1, $place->label, $place->wholeAsOne);
            $items[] = $item;
        }

        foreach ($left as $item) {
            $this->puzzleBoxRepository->deleteItem($item);
        }

        $after = PuzzleBoxDecisionLog::snapshot($box, $items);

        if ($after === $before) {
            return;
        }

        $this->decisionLog->record(
            PuzzleModerationAction::BoxEdited,
            $moderator,
            PuzzleBoxDecisionLog::idsOf(array_map(static fn (PuzzleBoxItem $item) => $item->puzzle, [...$items, ...array_values($left)])),
            [...$after, 'before' => $before],
        );
    }
}
