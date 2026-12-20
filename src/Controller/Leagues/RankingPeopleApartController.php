<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\KeepRankingPeopleApart;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Two people": the two who looked like one stay apart, and nobody is asked again.
 */
final class RankingPeopleApartController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/jiny-clovek',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/apart',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/apart',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/apart',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/apart',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/apart',
        ],
        name: 'ranking_people_apart',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);
        $this->change(new KeepRankingPeopleApart($leagueId, $personId, $request->request->getString('other')), $leagueId, 'league_ranking.flash.answered');

        return $this->to('ranking_who', $leagueId);
    }
}
