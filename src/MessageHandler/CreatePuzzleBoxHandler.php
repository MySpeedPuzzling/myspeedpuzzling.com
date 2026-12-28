<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\CreatePuzzleBox;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Confirms a box (docs/features/multi-box/README.md). Sent twice, the second one changes nothing.
 */
#[AsMessageHandler]
readonly final class CreatePuzzleBoxHandler
{
    public function __construct(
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
    public function __invoke(CreatePuzzleBox $message): void
    {
        if ($this->puzzleBoxRepository->find($message->boxId->toString()) !== null) {
            return;
        }

        $moderator = $this->playerRepository->get($message->moderatorId);

        if (count($message->places) < 2) {
            throw new InvalidPuzzleBox('Pick at least two puzzles of the box.');
        }

        $content = $this->contents->check($message->name, $message->places, $message->puzzlesCount, $message->eans, $message->alternativeNames, $message->nameLanguage);
        $this->refuseABoxThatExists(array_values($content->puzzles));

        // --- validated, now apply ---

        $box = new PuzzleBox(
            id: $message->boxId,
            name: $content->name,
            ean: $content->eans->toStored(),
            puzzlesCount: $content->puzzlesCount,
            confirmedAt: $this->clock->now(),
            confirmedById: $moderator->id,
            alternativeNames: $content->alternativeNames ?? new PuzzleNames(),
            nameLanguage: $content->nameLanguage,
        );
        $this->puzzleBoxRepository->save($box);
        $items = [];

        foreach ($content->places as $index => $place) {
            $items[] = $item = new PuzzleBoxItem(
                id: Uuid::uuid7(),
                puzzleBox: $box,
                puzzle: $content->puzzleOf($place),
                position: $index + 1,
                label: $place->label,
                wholeAsOne: $place->wholeAsOne,
            );
            $this->puzzleBoxRepository->saveItem($item);
        }

        $this->decisionLog->record(
            PuzzleModerationAction::BoxConfirmed,
            $moderator,
            PuzzleBoxDecisionLog::idsOf($content->puzzles),
            PuzzleBoxDecisionLog::snapshot($box, $items),
        );
    }

    /**
     * Two moderators on the same group at once, or a group linked long ago: all of these puzzles are together already.
     *
     * @param list<Puzzle> $puzzles
     *
     * @throws InvalidPuzzleBox
     */
    private function refuseABoxThatExists(array $puzzles): void
    {
        $together = [];

        foreach ($this->puzzleBoxRepository->itemsOfPuzzles($puzzles) as $item) {
            $boxId = $item->puzzleBox->id->toString();
            $together[$boxId] = ($together[$boxId] ?? 0) + 1;

            if ($together[$boxId] === count($puzzles)) {
                throw new InvalidPuzzleBox(sprintf('These puzzles are in one box already: "%s".', $item->puzzleBox->name));
            }
        }
    }
}
