<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ConfirmRankingPerson;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "All of these are one person": the lines joined by the name alone are the organiser's word from now on.
 */
final class RankingPersonConfirmController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/potvrdit',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/confirm',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/confirm',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/confirm',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/confirm',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/confirm',
        ],
        name: 'ranking_person_confirm',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);
        $this->change(new ConfirmRankingPerson($leagueId, $personId), $leagueId, 'league_ranking.flash.confirmed');

        return $request->request->getBoolean('to_who') ? $this->to('ranking_who', $leagueId) : $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
