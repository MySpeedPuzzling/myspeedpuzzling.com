<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Takes a whole list of brought points back.
 */
final class RankingImportRemoveController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{importId}/odebrat',
            'en' => '/en/manage-ranking/{leagueId}/points/{importId}/remove',
            'es' => '/es/manage-ranking/{leagueId}/points/{importId}/remove',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{importId}/remove',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{importId}/remove',
            'de' => '/de/manage-ranking/{leagueId}/points/{importId}/remove',
        ],
        name: 'ranking_import_remove',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'importId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $importId): Response
    {
        $this->posted($request, $leagueId);
        $this->change(new RemoveRankingImport($leagueId, $importId), $leagueId, 'league_ranking.flash.import_removed');

        return $this->to('ranking_import', $leagueId);
    }
}
