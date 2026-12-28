<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\PartnerFinderNotAvailable;
use SpeedPuzzling\Web\Exceptions\PartnerListingInvalid;
use SpeedPuzzling\Web\Exceptions\PartnerListingNotFound;
use SpeedPuzzling\Web\Message\OpenPartnerListingAgain;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\PartnerListingRepository;
use SpeedPuzzling\Web\Services\PartnerFinder\PartnerListingRules;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The very same listing is open again (docs/features/undo.md "Requests, pairs and listings") - where "List me" would take it
 * today: the event still has its finder, the people named in it may still be named, the player is still going and has no other
 * open listing there.
 */
#[AsMessageHandler]
readonly final class OpenPartnerListingAgainHandler
{
    public function __construct(
        private PartnerListingRepository $listingRepository,
        private PartnerListingRules $rules,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PartnerListingNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(OpenPartnerListingAgain $message): void
    {
        $listing = $this->listingRepository->get($message->listingId);
        $playerId = $listing->player->id->toString();
        $competitionId = $listing->competition->id->toString();

        if ($playerId !== strtolower($message->playerId)) {
            throw new PartnerListingNotFound();
        }

        // Undo tapped twice
        if ($listing->isOpen()) {
            return;
        }

        $isGoing = $listing->competition->registrationManaged || $this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId) !== [];

        if ($listing->canOpenAgain() === false || $isGoing === false || $this->listingRepository->findOpenFor($competitionId, $playerId) !== null) {
            throw new CanNotBePutBack();
        }

        try {
            $this->rules->checkKinds($this->rules->offer($competitionId), $listing->lookingFor());
            $this->rules->coMembers($playerId, $listing->coMemberIds());
        } catch (PartnerFinderNotAvailable | PartnerListingInvalid) {
            throw new CanNotBePutBack();
        }

        $listing->openAgain($this->clock->now());
    }
}
