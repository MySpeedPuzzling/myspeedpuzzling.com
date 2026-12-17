<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "These names may be shown": the people of the imported lists join the public table.
 */
final class RankingNamesPublicController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/jmena-verejne',
            'en' => '/en/manage-ranking/{leagueId}/names-public',
            'es' => '/es/manage-ranking/{leagueId}/names-public',
            'ja' => '/ja/manage-ranking/{leagueId}/names-public',
            'fr' => '/fr/manage-ranking/{leagueId}/names-public',
            'de' => '/de/manage-ranking/{leagueId}/names-public',
        ],
        name: 'ranking_names_public',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $this->posted($request, $leagueId);
        $this->change(new ShowRankingImportedNames($leagueId), $leagueId, 'league_ranking.flash.names_public');

        return $this->to('ranking_manage', $leagueId);
    }
}
