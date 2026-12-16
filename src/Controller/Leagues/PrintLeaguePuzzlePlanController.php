<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The puzzle plan on paper: a page per night - team and puzzle with its picture - or the season on one page
 * (`part=season`). `week` = one week only; without it the nights still to come, `all` = every night.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PrintLeaguePuzzlePlanController extends AbstractController
{
    public function __construct(
        private readonly LeaguePuzzlePlanPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/tisk',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/print',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/print',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/print',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/print',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/print',
        ],
        name: 'league_puzzle_plan_print',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->plan($leagueId);
        $weekId = strtolower($request->query->getString('week'));

        return LeaguePuzzlePlanPages::private($this->render('league_manage/puzzle_plan_print.html.twig', [
            'plan' => $plan,
            'blocks' => $plan->blocks(),
            'season' => $request->query->getString('part') === 'season',
            'all' => $request->query->getBoolean('all'),
            'week_id' => isset($plan->weeks[$weekId]) ? $weekId : null,
        ]));
    }
}
