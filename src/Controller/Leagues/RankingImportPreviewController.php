<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportDraft;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What a list of points would do, before anything is written: which column is what, the rows with a problem, whose each line
 * would be and what it replaces.
 */
final class RankingImportPreviewController extends RankingController
{
    public function __construct(
        private readonly RankingImportDraft $draft,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{token}',
            'en' => '/en/manage-ranking/{leagueId}/points/{token}',
            'es' => '/es/manage-ranking/{leagueId}/points/{token}',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{token}',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{token}',
            'de' => '/de/manage-ranking/{leagueId}/points/{token}',
        ],
        name: 'ranking_import_preview',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId, string $token): Response
    {
        $league = $this->editable($leagueId);
        $draft = $this->draft->of($league, $token);

        if ($draft === null) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.import.gone'));

            return $this->to('ranking_import', $leagueId);
        }

        return $this->page('import_preview.html.twig', $league, ['import_token' => $token, ...$draft]);
    }
}
