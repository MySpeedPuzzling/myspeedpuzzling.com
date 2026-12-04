<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One part of a league (docs/features/internal-api.md "Leagues") - what the matching PUT / POST takes back:
 * `divisions`, `groups` (sides), `weeks` (+ `weeksVersion`), `entrants` (teams with tickets, removed ones too), `links`
 * (stored participant links, linked and refused), `entry-links` (overrides of single entries).
 */
final class GetLeaguePartController extends AbstractController
{
    public function __construct(
        private readonly LeagueApiReader $reader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/{part}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'part' => 'divisions|groups|weeks|entrants|links|entry-links'],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId, string $part): JsonResponse
    {
        $league = $this->reader->get($leagueId);

        return new JsonResponse(['leagueId' => $league->id->toString()] + match ($part) {
            'divisions' => ['divisions' => $this->reader->divisions($league)],
            'groups' => ['groups' => $this->reader->groups($league)],
            'weeks' => $this->reader->weeks($league),
            'entrants' => ['entrants' => $this->reader->entrants($league)],
            'links' => ['links' => $this->reader->links($league)],
            default => ['entryLinks' => $this->reader->entryLinks($league)],
        });
    }
}
