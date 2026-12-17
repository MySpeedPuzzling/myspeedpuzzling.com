<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeaguePlanVisibility;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Who sees the plan" of the puzzle plan. No live signal goes out: what every open page shares never tells the setting.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SetLeaguePlanVisibilityController extends AbstractController
{
    public const string ROW = 'plan-visibility';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanPages $pages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/kdo-vidi-plan',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/who-sees-it',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/who-sees-it',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/who-sees-it',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/who-sees-it',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/who-sees-it',
        ],
        name: 'league_puzzle_plan_visibility',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->planForChange($request, $leagueId);
        $visibility = LeaguePlanVisibility::tryFrom($request->request->getString('plan_visibility'));

        if ($visibility === null) {
            return $this->pages->page($plan, $this->translator->trans('league_manage.puzzle_plan.error.changed'));
        }

        $this->messageBus->dispatch(new SetLeaguePlanVisibility($plan->leagueId, $visibility));
        $this->addFlash('success', $this->translator->trans('league_manage.flash.saved'));
        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, self::ROW);

        return $this->pages->back($plan->leagueId);
    }
}
