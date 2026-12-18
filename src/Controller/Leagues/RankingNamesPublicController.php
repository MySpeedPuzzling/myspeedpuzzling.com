<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "These names may be shown", said of one list: its people join the public table - or leave it again.
 */
final class RankingNamesPublicController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{importId}/jmena',
            'en' => '/en/manage-ranking/{leagueId}/points/{importId}/names',
            'es' => '/es/manage-ranking/{leagueId}/points/{importId}/names',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{importId}/names',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{importId}/names',
            'de' => '/de/manage-ranking/{leagueId}/points/{importId}/names',
        ],
        name: 'ranking_names_public',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'importId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $importId): Response
    {
        $this->posted($request, $leagueId);
        $shown = $request->request->getBoolean('shown');
        $this->change(new ShowRankingImportedNames($leagueId, $importId, $shown), $leagueId, 'league_ranking.flash.' . ($shown ? 'names_public' : 'names_hidden'));

        // Back to the page it was switched on
        return $this->to($request->request->getString('back') === 'settings' ? 'ranking_settings' : 'ranking_import', $leagueId);
    }
}
