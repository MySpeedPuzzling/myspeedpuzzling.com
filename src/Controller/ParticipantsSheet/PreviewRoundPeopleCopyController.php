<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\RoundPeopleNotCopied;
use SpeedPuzzling\Web\Message\CopyRoundPeople;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RoundPeople\CopiedRoundPeople;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\ParticipantsSheet\CopiedRoundPeopleJson;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whom copying a round's people to the event's other rounds of its category would add, and whom not and why -
 * `{"roundId", "participantIds": null | [...]}` → CopiedRoundPeopleJson. Always a dry run of CopyRoundPeople: the sheet
 * sends what the organiser confirmed as its own change set (`place` changes), so undo, conflicts and the save state work
 * like for any other change. Rules of access: OfficialResultsApi. docs/features/competitions-management/
 * participants-spreadsheet.md "People to other rounds".
 */
final class PreviewRoundPeopleCopyController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly OfficialResultsApi $api,
        private readonly CopiedRoundPeopleJson $json,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/participants-sheet-api/{competitionId}/copy-people',
        name: 'participants_sheet_copy_people',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        try {
            $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        } catch (CompetitionNotFound) {
            return OfficialResultsApi::error('competition_not_found', JsonResponse::HTTP_NOT_FOUND, [
                'message' => $this->translator->trans('official_results.reason.competition_not_found'),
            ]);
        }

        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $roundId = $body['roundId'] ?? null;
        $participantIds = $body['participantIds'] ?? null;

        if (!is_string($roundId) || ($participantIds !== null && !is_array($participantIds))) {
            return OfficialResultsApi::error('invalid_json', JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $copied = $this->messageBus->dispatch(new CopyRoundPeople(
                competitionId: $competitionId,
                roundId: $roundId,
                targetRoundIds: null,
                actingPlayerId: $playerId,
                dryRun: true,
                onlyParticipantIds: $participantIds !== null ? array_values(array_filter($participantIds, is_string(...))) : null,
            ))->last(HandledStamp::class)?->getResult();
        } catch (RoundPeopleNotCopied $exception) {
            // The round went away (or changed its category) while the page was open
            return OfficialResultsApi::error($exception->internalApiErrorCode(), $exception->getStatusCode(), [
                'message' => $this->translator->trans('participants_sheet_server.changed_meanwhile'),
            ]);
        }

        assert($copied instanceof CopiedRoundPeople);

        return OfficialResultsApi::json($this->json->of($copied));
    }
}
