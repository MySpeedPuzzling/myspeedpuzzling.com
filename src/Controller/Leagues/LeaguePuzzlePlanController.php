<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A league's puzzle plan (docs/features/leagues/puzzle-plan.md): who works on which puzzle on which night - the sets with
 * their copies, the plan, what does not fit. Every form of it has a controller of its own and comes back here.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeaguePuzzlePlanController extends AbstractController
{
    public function __construct(
        private readonly LeaguePuzzlePlanPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan',
        ],
        name: 'league_puzzle_plan',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        return $this->pages->page($this->pages->plan($leagueId));
    }
}
