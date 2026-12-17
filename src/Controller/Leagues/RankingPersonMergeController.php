<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "This is the same person": the lines of the other one move here.
 */
final class RankingPersonMergeController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/sloucit',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/merge',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/merge',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/merge',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/merge',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/merge',
        ],
        name: 'ranking_person_merge',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);

        try {
            $this->change(new MergeRankingPeople($leagueId, $personId, $request->request->getString('other')), $leagueId, 'league_ranking.flash.merged');
        } catch (RankingPeopleNotOne $refused) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.errors.' . $refused->reason));
        }

        return $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
