<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OrganizationNotEmpty;
use SpeedPuzzling\Web\Message\DeleteOrganization;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only an empty organization goes (docs/features/organizations/README.md, P4) - nothing is detached by accident, and
 * no league loses its home (docs/features/leagues/README.md "Home"). Its team rows, follows and redirect rows cascade.
 */
#[AsMessageHandler]
readonly final class DeleteOrganizationHandler
{
    public function __construct(
        private OrganizationRepository $organizationRepository,
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws OrganizationNotEmpty
     */
    public function __invoke(DeleteOrganization $message): void
    {
        $organization = $this->organizationRepository->get($message->organizationId);
        $items = $this->organizationRepository->countItems($organization);
        $leagues = $this->leagueRepository->countOfOrganization($organization);

        if ($items['series'] > 0 || $items['events'] > 0 || $leagues > 0 || $items['collections'] > 0) {
            throw new OrganizationNotEmpty($items['series'], $items['events'], $leagues, $items['collections']);
        }

        $this->organizationRepository->delete($organization);
    }
}
