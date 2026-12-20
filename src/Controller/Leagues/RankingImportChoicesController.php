<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\StashedParticipantImportNotFound;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportDraft;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The organiser's corrections of how a list of points is read - back to its preview.
 */
final class RankingImportChoicesController extends RankingController
{
    public function __construct(
        private readonly RankingImportDraft $draft,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{token}/sloupce',
            'en' => '/en/manage-ranking/{leagueId}/points/{token}/columns',
            'es' => '/es/manage-ranking/{leagueId}/points/{token}/columns',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{token}/columns',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{token}/columns',
            'de' => '/de/manage-ranking/{leagueId}/points/{token}/columns',
        ],
        name: 'ranking_import_choices',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $league = $this->posted($request, $leagueId);

        try {
            $this->draft->choose($league, $token, $request->request->all());
        } catch (StashedParticipantImportNotFound) {
            // The preview says that it is gone
        }

        return $this->to('ranking_import_preview', $leagueId, ['token' => $token]);
    }
}
