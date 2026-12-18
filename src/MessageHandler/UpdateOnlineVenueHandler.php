<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Exceptions\OnlineVenueNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineVenuePasscodeInvalid;
use SpeedPuzzling\Web\Exceptions\OnlineVenueSlugInvalid;
use SpeedPuzzling\Web\Exceptions\OnlineVenueSlugTaken;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The venue's address and passcode (docs/features/online-competitions/venue.md §3): an address of the shape
 * OnlineVenue::isValidSlug() (typed in any case - stored in lower case) no other venue holds, a passcode of
 * OnlineVenue::PASSCODE_MIN_LENGTH-PASSCODE_MAX_LENGTH characters. Both work from the next request on.
 */
#[AsMessageHandler]
readonly final class UpdateOnlineVenueHandler
{
    public function __construct(
        private OnlineVenueRepository $venueRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineVenueNotFound
     * @throws OnlineVenueSlugInvalid
     * @throws OnlineVenueSlugTaken
     * @throws OnlineVenuePasscodeInvalid
     */
    public function __invoke(UpdateOnlineVenue $message): void
    {
        $venue = $this->venueRepository->findOfOrganization($message->organizationId) ?? throw new OnlineVenueNotFound();
        $slug = strtolower(trim($message->slug));

        if (OnlineVenue::isValidSlug($slug) === false) {
            throw new OnlineVenueSlugInvalid();
        }

        $holder = $this->venueRepository->findBySlug($slug);

        if ($holder !== null && $holder->id->equals($venue->id) === false) {
            throw new OnlineVenueSlugTaken();
        }

        $passcode = OnlineVenue::cleanPasscode($message->passcode) ?? throw new OnlineVenuePasscodeInvalid();

        $venue->changeSlug($slug);
        $venue->changePasscode($passcode, $this->clock->now());
    }
}
