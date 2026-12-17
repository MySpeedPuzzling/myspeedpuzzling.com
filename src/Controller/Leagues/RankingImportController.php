<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\LeagueRankingEventPair;
use SpeedPuzzling\Web\FormData\RankingImportFormData;
use SpeedPuzzling\Web\FormType\RankingImportFormType;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The points an organiser brings along: the lists already here, and the upload of another one.
 */
final class RankingImportController extends RankingController
{
    public function __construct(
        private readonly ParticipantImportStash $stash,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body',
            'en' => '/en/manage-ranking/{leagueId}/points',
            'es' => '/es/manage-ranking/{leagueId}/points',
            'ja' => '/ja/manage-ranking/{leagueId}/points',
            'fr' => '/fr/manage-ranking/{leagueId}/points',
            'de' => '/de/manage-ranking/{leagueId}/points',
        ],
        name: 'ranking_import',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $league = $this->editable($leagueId);
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $data = new RankingImportFormData();
        $form = $this->createForm(RankingImportFormType::class, $data, ['action' => $this->generateUrl('ranking_import', ['leagueId' => $leagueId])]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $data->file !== null) {
            $scope = ParticipantImportStash::leagueScope($leagueId);
            $stashed = ParticipantFileFormat::fromFileName($data->file->getClientOriginalName()) !== null ? $this->stash->keep($data->file, $scope, $player->playerId) : null;

            if ($stashed !== null) {
                // The list keeps one id from here on - a second tap on "Add these points" adds nothing twice
                $this->stash->saveChoices($stashed->token, $scope, ['importId' => Uuid::uuid7()->toString()]);

                return $this->to('ranking_import_preview', $leagueId, ['token' => $stashed->token]);
            }

            $form->get('file')->addError(new FormError($this->translator->trans('league_ranking.import.not_read')));
        }

        return $this->page('import.html.twig', $league, [
            'form' => $form->createView(),
            'imports' => $this->rankings->imports($league),
            'pairs' => array_values(array_filter($this->rankings->eventPairs($league), static fn (LeagueRankingEventPair $pair): bool => $pair->people > 0)),
            'taken_out' => $this->rankings->takenOut($league),
        ], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }
}
