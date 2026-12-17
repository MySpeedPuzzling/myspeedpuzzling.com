<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\RankingListsChanged;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportDraft;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add these points": the lines of the preview, in place of the ones it replaces.
 */
final class RankingImportApplyController extends RankingController
{
    public function __construct(
        private readonly RankingImportDraft $draft,
        private readonly ParticipantImportStash $stash,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/{token}/pridat',
            'en' => '/en/manage-ranking/{leagueId}/points/{token}/apply',
            'es' => '/es/manage-ranking/{leagueId}/points/{token}/apply',
            'ja' => '/ja/manage-ranking/{leagueId}/points/{token}/apply',
            'fr' => '/fr/manage-ranking/{leagueId}/points/{token}/apply',
            'de' => '/de/manage-ranking/{leagueId}/points/{token}/apply',
        ],
        name: 'ranking_import_apply',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $league = $this->posted($request, $leagueId);
        $draft = $this->draft->of($league, $token);

        if ($draft === null) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.import.gone'));

            return $this->to('ranking_import', $leagueId);
        }

        $preview = $draft['preview'];

        // Nothing to add, or the lists are not the ones the page was about - the preview shows how it stands now
        if ($preview === null || $preview->canBeApplied() === false || $request->request->getString('replaces') !== ($preview->replaces?->import->id->toString() ?? '')) {
            return $this->to('ranking_import_preview', $leagueId, ['token' => $token]);
        }

        try {
            $this->change(new ImportRankingPoints(
                $leagueId,
                $preview->replaces?->import->id->toString() ?? $draft['import_id'],
                $preview->replaces !== null,
                $draft['file_name'],
                array_values($preview->lines),
                $request->request->getBoolean('names_may_be_shown'),
                $this->retrieveLoggedUserProfile->getProfile()?->playerId,
                $request->request->getString('seen'),
            ), $leagueId, null);
        } catch (RankingListsChanged) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.errors.lists_changed'));

            return $this->to('ranking_import_preview', $leagueId, ['token' => $token]);
        }

        $scope = ParticipantImportStash::leagueScope($leagueId);
        $this->stash->markApplied($token, $scope);
        $this->stash->discard($token, $scope);
        $this->addFlash('success', $this->translator->trans('league_ranking.flash.imported', ['%count%' => count($preview->lines)]));

        return $this->to('ranking_manage', $leagueId);
    }
}
