<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Exceptions\OrganizationTeamFull;
use SpeedPuzzling\Web\Message\AddOrganizationMaintainer;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OrganizationCollections\CollectionLibrarians;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Idempotent: a player already on the team - its creator too (never a maintainer row) - changes nothing.
 */
#[AsMessageHandler]
readonly final class AddOrganizationMaintainerHandler
{
    public function __construct(
        private OrganizationRepository $organizationRepository,
        private PlayerRepository $playerRepository,
        private CollectionLibrarians $collectionLibrarians,
    ) {
    }

    public function __invoke(AddOrganizationMaintainer $message): void
    {
        $organization = $this->organizationRepository->get($message->organizationId);
        $player = $this->playerRepository->get($message->playerId);

        if ($organization->isOnTeam($player)) {
            return;
        }

        if ($organization->maintainers->count() >= Organization::MAX_MAINTAINERS) {
            throw new OrganizationTeamFull();
        }

        $organization->maintainers->add($player);
        $this->collectionLibrarians->teamChanged($organization);
    }
}
