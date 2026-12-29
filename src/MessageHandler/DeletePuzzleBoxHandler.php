<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxContents;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Takes a box apart. The log keeps what it was; an older answer "separate boxes" about its puzzles counts again.
 */
#[AsMessageHandler]
readonly final class DeletePuzzleBoxHandler
{
    public function __construct(
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxContents $contents,
        private PlayerRepository $playerRepository,
        private PuzzleBoxDecisionLog $decisionLog,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private MessageBusInterface $messageBus,
        private PuzzleBoxChangeRequests $changeRequests,
        private PuzzleBoxChangeRequestRepository $changeRequestRepository,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(DeletePuzzleBox $message): void
    {
        $box = $this->puzzleBoxRepository->get($message->boxId);
        $moderator = $this->playerRepository->get($message->moderatorId);
        $this->contents->lock($box);
        $items = $this->puzzleBoxRepository->itemsOf($box);

        $this->decisionLog->record(
            PuzzleModerationAction::BoxDeleted,
            $moderator,
            PuzzleBoxDecisionLog::idsOf(array_map(static fn (PuzzleBoxItem $item) => $item->puzzle, $items)),
            PuzzleBoxDecisionLog::snapshot($box, $items),
        );

        $this->changeRequests->afterBoxUndone($box, $moderator);
        $this->puzzleBoxRepository->delete($box);

        // Whoever suggested it, or a change of it, loses the karma for it (docs/features/karma.md)
        $this->messageBus->dispatch(new RecalculateKarma(array_values(array_unique([
            ...$this->getPuzzleBoxAnswers->suggestersOf(array_map(static fn (PuzzleBoxItem $item): string => $item->puzzle->id->toString(), $items)),
            ...array_filter(array_map(
                static fn (PuzzleBoxChangeRequest $request): null|string => $request->reporter?->id->toString(),
                $this->changeRequestRepository->approvedOf($box->id),
            )),
        ]))));
    }
}
