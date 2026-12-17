<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OnlineVenueNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Opens or closes the organisation's online venue (docs/features/online-competitions/venue.md §3)
 */
#[AsMessageHandler]
readonly final class ChangeOnlineVenueOpeningHandler
{
    public function __construct(
        private OnlineVenueRepository $venueRepository,
    ) {
    }

    /**
     * @throws OnlineVenueNotFound
     */
    public function __invoke(ChangeOnlineVenueOpening $message): void
    {
        $venue = $this->venueRepository->findOfOrganization($message->organizationId) ?? throw new OnlineVenueNotFound();

        if ($message->open) {
            $venue->open();
        } else {
            $venue->close();
        }
    }
}
