<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBoxSeparation;
use SpeedPuzzling\Web\Entity\PuzzleBoxSeparationItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ConfirmSeparatePuzzleBoxes;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSeparationRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Remembers "separate boxes, same barcode" about a group of puzzles, so nobody is asked about it again. The same or a
 * wider answer given before is enough.
 */
#[AsMessageHandler]
readonly final class ConfirmSeparatePuzzleBoxesHandler
{
    public function __construct(
        private PuzzleBoxSeparationRepository $separationRepository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private PlayerRepository $playerRepository,
        private PuzzleBoxDecisionLog $decisionLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws InvalidPuzzleBox
     */
    public function __invoke(ConfirmSeparatePuzzleBoxes $message): void
    {
        $moderator = $this->playerRepository->get($message->moderatorId);

        if (count($message->puzzleIds) < 2) {
            throw new InvalidPuzzleBox('Pick at least two puzzles.');
        }

        $puzzles = array_values($this->contents->lockedPuzzles($message->puzzleIds));
        $inBox = [];

        foreach ($this->puzzleBoxRepository->itemsOfPuzzles($puzzles) as $item) {
            $boxId = $item->puzzleBox->id->toString();

            if (isset($inBox[$boxId])) {
                throw new InvalidPuzzleBox(sprintf('Two of these puzzles are in the box "%s" already. Leave only what is in that box ticked and answer "One box".', $item->puzzleBox->name));
            }

            $inBox[$boxId] = true;
        }

        $decided = [];

        foreach ($this->separationRepository->itemsOfPuzzles($puzzles) as $item) {
            $separationId = $item->separation->id->toString();
            $decided[$separationId] = ($decided[$separationId] ?? 0) + 1;
        }

        if (in_array(count($puzzles), $decided, true)) {
            return;
        }

        // --- validated, now apply ---

        $separation = new PuzzleBoxSeparation($message->separationId, $this->clock->now(), $moderator->id);
        $this->separationRepository->save($separation);

        foreach ($puzzles as $puzzle) {
            $this->separationRepository->saveItem(new PuzzleBoxSeparationItem(Uuid::uuid7(), $separation, $puzzle));
        }

        $this->decisionLog->record(
            PuzzleModerationAction::BoxesSeparate,
            $moderator,
            PuzzleBoxDecisionLog::idsOf($puzzles),
            [
                'separationId' => $message->separationId->toString(),
                'puzzleNames' => array_map(static fn (Puzzle $puzzle): string => $puzzle->name, $puzzles),
            ],
        );
    }
}
