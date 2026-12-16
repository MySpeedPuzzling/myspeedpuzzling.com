<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fills the empty places of the puzzle plan, or - `shuffle` - plans the nights to come anew, around the places picked by
 * hand unless `also_by_hand`.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MakeLeaguePuzzlePlanController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/sestavit',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/make',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/make',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/make',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/make',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/make',
        ],
        name: 'league_puzzle_plan_make',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->planForChange($request, $leagueId);
        $this->messageBus->dispatch(new PlanLeaguePuzzles(
            $plan->leagueId,
            random_int(1, PHP_INT_MAX),
            shuffle: $request->request->getBoolean('shuffle'),
            alsoByHand: $request->request->getBoolean('also_by_hand'),
        ));

        return $this->pages->back($plan->leagueId);
    }
}
