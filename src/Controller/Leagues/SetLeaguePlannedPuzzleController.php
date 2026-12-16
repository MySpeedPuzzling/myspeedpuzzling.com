<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use SpeedPuzzling\Web\Value\League\LeaguePlannedPuzzleChoice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One place of the puzzle plan picked by hand: a team, its night and the puzzle's key - an empty one empties the place.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SetLeaguePlannedPuzzleController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanPages $pages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/misto',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/place',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/place',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/place',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/place',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/place',
        ],
        name: 'league_puzzle_plan_place',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->planForChange($request, $leagueId);
        $key = $request->request->getString('puzzle');
        $puzzleId = $key !== '' ? $plan->puzzleIdByKey($key) : null;

        if ($key !== '' && $puzzleId === null) {
            return $this->pages->page($plan, $this->translator->trans('league_manage.puzzle_plan.error.changed'));
        }

        try {
            $this->messageBus->dispatch(new SetLeaguePlannedPuzzles($plan->leagueId, [
                new LeaguePlannedPuzzleChoice($request->request->getString('team'), $request->request->getString('night'), $puzzleId),
            ]));
        } catch (LeagueInputRefused $refused) {
            return $this->pages->page($this->pages->plan($leagueId), $this->translator->trans(
                $refused->reason === LeagueInputRefused::ALREADY_PLAYED ? 'league_manage.puzzle_plan.error.already_played' : 'league_manage.puzzle_plan.error.changed',
            ));
        }

        return $this->pages->back($plan->leagueId);
    }
}
