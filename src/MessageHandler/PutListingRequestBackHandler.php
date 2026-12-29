<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\ListingRequestItem;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\ListingRequestNotFound;
use SpeedPuzzling\Web\Message\PutListingRequestBack;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\ListingRequestRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo of a withdrawn request (docs/features/undo.md "Requests, pairs and listings"): all of it or nothing. Not after its end, not
 * for a listing that is gone or was asked for again since, not to a seller the buyer blocked since.
 */
#[AsMessageHandler]
readonly final class PutListingRequestBackHandler
{
    public function __construct(
        private ListingRequestRepository $listingRequestRepository,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ListingRequestNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutListingRequestBack $message): void
    {
        $request = $this->listingRequestRepository->get($message->requestId);

        if ($request->buyer->id->toString() !== strtolower($message->buyerId)) {
            throw new ListingRequestNotFound();
        }

        if ($request->expiresAt <= $this->clock->now() || $this->getUserBlocks->hasBlockedThemselves($request->buyer->id->toString(), $request->seller->id->toString())) {
            throw new CanNotBePutBack();
        }

        $named = array_map(strtolower(...), $message->itemIds);
        $back = [];

        foreach ($this->listingRequestRepository->itemsOf($request) as $item) {
            // Open = Undo tapped twice
            if (in_array($item->id->toString(), $named, true) === false || $item->isOpen()) {
                continue;
            }

            if ($item->listing === null || $item->canWaitAgain() === false || $this->isAskedForAgain($item)) {
                throw new CanNotBePutBack();
            }

            $back[] = $item;
        }

        foreach ($back as $item) {
            $item->waitAgain();
        }
    }

    private function isAskedForAgain(ListingRequestItem $item): bool
    {
        assert($item->listing !== null);

        return array_any(
            $this->listingRequestRepository->itemsForListings([$item->listing]),
            static fn (ListingRequestItem $other): bool => $other->isOpen() && $other->buyer->id->equals($item->buyer->id),
        );
    }
}
