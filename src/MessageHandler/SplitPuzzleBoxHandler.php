<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * Moves some puzzles of a box into a new one. Both keep the barcodes - what a scan then offers is a choice of two boxes.
 * Each holds as many puzzles as it now lists; EditPuzzleBox says so when more are inside.
 */
#[AsMessageHandler]
readonly final class SplitPuzzleBoxHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private PlayerRepository $playerRepository,
        private PuzzleBoxDecisionLog $decisionLog,
        private ClockInterface $clock,
        private PuzzleBoxChangeRequests $changeRequests,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     * @throws InvalidPuzzleBox
     */
    public function __invoke(SplitPuzzleBox $message): void
    {
        if ($this->puzzleBoxRepository->find($message->newBoxId->toString()) !== null) {
            return;
        }

        $box = $this->puzzleBoxRepository->get($message->boxId);
        $moderator = $this->playerRepository->get($message->moderatorId);
        $newName = $this->contents->checkedName($message->newName);
        // A merge moving a place at this moment finishes first
        $this->contents->lock($box);
        $itemsBefore = $this->puzzleBoxRepository->itemsOf($box);
        $wanted = array_unique(array_map(strtolower(...), $message->puzzleIds));
        $moves = static fn (PuzzleBoxItem $item): bool => in_array(strtolower($item->puzzle->id->toString()), $wanted, true);
        $moving = array_values(array_filter($itemsBefore, $moves));
        $staying = array_values(array_filter($itemsBefore, static fn (PuzzleBoxItem $item): bool => $moves($item) === false));

        if (count($moving) !== count($wanted)) {
            throw new InvalidPuzzleBox('Only puzzles of this box can move to the new one.');
        }

        if (count($moving) < 2 || count($staying) < 2) {
            throw new InvalidPuzzleBox('Each of the two boxes needs at least two puzzles - to take out one puzzle, edit the box.');
        }

        $before = PuzzleBoxDecisionLog::snapshot($box, $itemsBefore);

        // --- validated, now apply ---

        $newBox = new PuzzleBox(
            id: $message->newBoxId,
            name: $newName,
            ean: $box->ean,
            puzzlesCount: self::inside($moving),
            confirmedAt: $this->clock->now(),
            confirmedById: $moderator->id,
        );
        $this->puzzleBoxRepository->save($newBox);

        foreach ($moving as $index => $item) {
            $item->moveToBox($newBox, $index + 1);
        }

        foreach ($staying as $index => $item) {
            $item->change($index + 1, $item->label, $item->wholeAsOne);
        }

        $box->change(EanList::fromStored($box->ean), self::inside($staying));
        // It showed them all, those of the new box too - whose photo it is, a moderator says anew (the log names the file)
        $box->changePicture(null);

        $this->decisionLog->record(
            PuzzleModerationAction::BoxSplit,
            $moderator,
            PuzzleBoxDecisionLog::idsOf(array_map(static fn (PuzzleBoxItem $item) => $item->puzzle, $itemsBefore)),
            [
                ...PuzzleBoxDecisionLog::snapshot($box, $staying),
                'newBox' => PuzzleBoxDecisionLog::snapshot($newBox, $moving),
                'before' => $before,
            ],
        );
        // A suggested change stays with this box, which keeps its address
        $this->changeRequests->afterBoxChange($box, $staying, $moderator);
    }

    /**
     * @param list<PuzzleBoxItem> $items
     */
    private static function inside(array $items): int
    {
        return max(2, PuzzleBoxPlace::countInside(array_map(static fn (PuzzleBoxItem $item): PuzzleBoxPlace => $item->place(), $items)));
    }
}
