<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenuePasscodes;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Turns an organisation's online venue on (docs/features/online-competitions/venue.md §3): the address from the
 * organisation's address (cut to OnlineVenue::SLUG_MAX_LENGTH; `-2`, `-3`… while taken), a passcode of six easy
 * characters, closed. An organisation that has one keeps it as it is.
 */
#[AsMessageHandler]
readonly final class SetUpOnlineVenueHandler
{
    public function __construct(
        private OnlineVenueRepository $venueRepository,
        private OrganizationRepository $organizationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SetUpOnlineVenue $message): void
    {
        if ($this->venueRepository->findOfOrganization($message->organizationId) !== null) {
            return;
        }

        $organization = $this->organizationRepository->get($message->organizationId);
        $now = $this->clock->now();

        $this->venueRepository->save(new OnlineVenue(
            id: Uuid::fromString($message->venueId),
            organization: $organization,
            slug: $this->freeSlug(OnlineVenue::cleanSlug($organization->slug) ?? OnlineVenue::cleanSlug($organization->name) ?? 'venue'),
            passcode: OnlineVenuePasscodes::generate(),
            createdAt: $now,
            passcodeChangedAt: $now,
        ));
    }

    private function freeSlug(string $base): string
    {
        $slug = $base;

        for ($number = 2; $this->venueRepository->findBySlug($slug) !== null; $number++) {
            $suffix = '-' . $number;
            $slug = OnlineVenue::shortenSlug($base, OnlineVenue::SLUG_MAX_LENGTH - strlen($suffix)) . $suffix;
        }

        return $slug;
    }
}
