<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A list of points that is not added after all.
 */
final class RankingImportDiscardController extends RankingController
{
    public function __construct(
        private readonly ParticipantImportStash $stash,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{token}/zahodit',
            'en' => '/en/manage-ranking/{leagueId}/points/{token}/discard',
            'es' => '/es/manage-ranking/{leagueId}/points/{token}/discard',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{token}/discard',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{token}/discard',
            'de' => '/de/manage-ranking/{leagueId}/points/{token}/discard',
        ],
        name: 'ranking_import_discard',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $this->posted($request, $leagueId);
        $this->stash->discard($token, ParticipantImportStash::leagueScope($leagueId));

        return $this->to('ranking_import', $leagueId);
    }
}
