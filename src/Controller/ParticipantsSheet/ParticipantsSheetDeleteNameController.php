<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\PlacesOfNameChangedMeanwhile;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Message\DeletePersonName;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Query\GetPlacesOfName;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\ParticipantsSheet\HiddenNamesLiveUpdates;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Deletes a person's name for good from the places the admin ticked (docs/features/competitions-management/hidden-names.md
 * "Deleting a name"): JSON `participant` and `places` (the `ref`s of ParticipantsSheetPlacesOfNameController). Never one of
 * the sheet's own changes: those can be undone and are kept in receipts.
 */
final class ParticipantsSheetDeleteNameController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly OfficialResultsApi $api,
        private readonly GetPlacesOfName $getPlacesOfName,
        private readonly DeletedNameKey $deletedNameKey,
        private readonly GetParticipantsSheetVersion $getVersion,
        private readonly MessageBusInterface $messageBus,
        private readonly ParticipantsSheetLiveUpdates $liveUpdates,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly HiddenNamesLiveUpdates $hiddenNamesLiveUpdates,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/participants-sheet-api/{competitionId}/delete-name',
        name: 'participants_sheet_delete_name',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $adminId = $this->api->authorise($request, $competitionId, write: true, attribute: AdminAccessVoter::ADMIN_ACCESS);

        if ($adminId instanceof JsonResponse) {
            return $adminId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $participantId = $body['participant'] ?? null;
        $references = $body['places'] ?? null;

        if (!is_string($participantId) || !is_array($references) || !array_all($references, static fn (mixed $reference): bool => is_string($reference))) {
            return OfficialResultsApi::error('invalid_request', JsonResponse::HTTP_BAD_REQUEST);
        }

        /** @var list<string> $references */
        $references = array_values($references);

        try {
            $participant = $this->participantRepository->getOfCompetition($competitionId, $participantId);
        } catch (CompetitionParticipantNotFound) {
            return OfficialResultsApi::error('participant_not_found', JsonResponse::HTTP_NOT_FOUND, [
                'message' => $this->translator->trans('participants_sheet_server.reason.participant_not_found'),
            ]);
        }

        // Whose locks the deletion needs - what it deletes is looked up again under them
        $ticked = $this->getPlacesOfName
            ->ofParticipant($participantId, $participant->deletedNameKey ?? $this->deletedNameKey->of($participant->name))
            ->ticked($references);

        $leagueIds = array_values(array_unique(array_filter(array_column($ticked, 'leagueId'))));

        try {
            $envelope = $this->messageBus->dispatch(new DeletePersonName(
                competitionId: $competitionId,
                participantId: $participantId,
                actingPlayerId: $adminId,
                places: $references,
                competitionIds: array_values(array_unique(array_filter(array_column($ticked, 'competitionId')))),
                leagueIds: $leagueIds,
            ));
        } catch (PlacesOfNameChangedMeanwhile) {
            return OfficialResultsApi::error('changed_meanwhile', JsonResponse::HTTP_CONFLICT, [
                'message' => $this->translator->trans('participants_sheet_server.changed_meanwhile'),
            ]);
        }

        /** @var list<string> $changedIds */
        $changedIds = $envelope->last(HandledStamp::class)?->getResult() ?? [];

        // Committed by now - as for a name hidden from the public (ApplyParticipantSheetChangesController)
        foreach ($changedIds as $changedId) {
            $this->liveUpdates->changed($changedId, $this->getVersion->ofCompetition($changedId));
            $this->displayLiveUpdates->resultsChangedInCompetition($changedId);
            $this->hiddenNamesLiveUpdates->changed($changedId);
        }

        // Also a league or a ranking that counts no round of these events: a team's name, a list somebody imported
        foreach ($leagueIds as $leagueId) {
            $this->leagueLiveUpdates->changed($leagueId);
        }

        return OfficialResultsApi::json(['deleted' => count($ticked)]);
    }
}
