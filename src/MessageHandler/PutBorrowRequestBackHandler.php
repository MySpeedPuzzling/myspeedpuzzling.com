<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Exceptions\BorrowRequestNotFound;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Message\PutBorrowRequestBack;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo of a withdrawn request (docs/features/undo.md "Requests, pairs and listings"): all of it or nothing. Not after its end, not
 * for a puzzle that was asked for again since, not to an owner the asker blocked since.
 */
#[AsMessageHandler]
readonly final class PutBorrowRequestBackHandler
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws BorrowRequestNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutBorrowRequestBack $message): void
    {
        $request = $this->borrowRequestRepository->get($message->requestId);
        $askerId = $request->asker->id->toString();

        if ($askerId !== strtolower($message->askerId)) {
            throw new BorrowRequestNotFound();
        }

        if (
            $request->expiresAt <= $this->clock->now()
            || ($request->owner !== null && $this->getUserBlocks->hasBlockedThemselves($askerId, $request->owner->id->toString()))
        ) {
            throw new CanNotBePutBack();
        }

        $named = array_map(strtolower(...), $message->itemIds);
        $back = [];

        foreach ($this->borrowRequestRepository->itemsOf($request) as $item) {
            // Open = Undo tapped twice
            if (in_array($item->id->toString(), $named, true) === false || $item->isOpen()) {
                continue;
            }

            if ($item->canWaitAgain() === false || $this->isAskedForAgain($item)) {
                throw new CanNotBePutBack();
            }

            $back[] = $item;
        }

        foreach ($back as $item) {
            $item->waitAgain();
        }
    }

    private function isAskedForAgain(BorrowRequestItem $item): bool
    {
        $askerId = $item->asker->id->toString();
        $puzzleId = $item->puzzle->id->toString();

        return match (true) {
            $item->organization !== null => $this->borrowRequestRepository->openItemsForOrganization($askerId, $item->organization->id->toString(), [$puzzleId]) !== [],
            $item->owner !== null => $this->borrowRequestRepository->openItemsFor($askerId, $item->owner->id->toString(), [$puzzleId]) !== [],
            default => false,
        };
    }
}
