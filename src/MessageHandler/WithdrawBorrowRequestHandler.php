<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Exceptions\BorrowRequestNotFound;
use SpeedPuzzling\Web\Exceptions\RequestAnsweredMeanwhile;
use SpeedPuzzling\Web\Message\WithdrawBorrowRequest;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only the asker may withdraw - anybody else gets the same 404 as for a request that does not exist. Closed puzzles
 * stay as they are; the owner is not told.
 */
#[AsMessageHandler]
readonly final class WithdrawBorrowRequestHandler
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> what waited for an answer and is withdrawn now: Undo brings back these
     *
     * @throws BorrowRequestNotFound
     * @throws RequestAnsweredMeanwhile
     */
    public function __invoke(WithdrawBorrowRequest $message): array
    {
        $request = $this->borrowRequestRepository->get($message->requestId);

        if ($request->asker->id->toString() !== strtolower($message->askerId)) {
            throw new BorrowRequestNotFound();
        }

        $now = $this->clock->now();
        $items = array_filter(
            $this->borrowRequestRepository->itemsOf($request),
            static fn (BorrowRequestItem $item): bool => $message->itemId === null || $item->id->toString() === strtolower($message->itemId),
        );

        if ($message->evenAfterYes === false && array_any($items, static fn (BorrowRequestItem $item): bool => $item->status === BorrowRequestItemStatus::Yes)) {
            throw new RequestAnsweredMeanwhile();
        }

        $waited = [];

        foreach ($items as $item) {
            $waits = $item->status === BorrowRequestItemStatus::Waiting;
            $item->withdraw($now);

            if ($waits) {
                $waited[] = $item->id->toString();
            }
        }

        return $waited;
    }
}
