<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\AnswerRemindersNotAvailable;
use SpeedPuzzling\Web\Message\AskForMissingAnswers;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `participants_sheet_ask_for_answers` (docs/features/competitions-management/registration.md "Asking by e-mail"): POST
 * `{"participants": ["<id>", …]}` - the people the organiser saw in the window → `{"sent": N}`, which is fewer when somebody answered
 * or was asked meanwhile. 409 `not_available` with a translated `message` once nobody can answer any more.
 */
final class ParticipantsSheetAskForAnswersController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OfficialResultsApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/participants-sheet-api/{competitionId}/ask-for-answers',
        name: 'participants_sheet_ask_for_answers',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();
        $playerId = $this->api->authorise($request, $competitionId, write: true);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        $body = OfficialResultsApi::body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $participantIds = is_array($body['participants'] ?? null) ? array_values(array_filter($body['participants'], is_string(...))) : [];

        if ($participantIds === [] || count($participantIds) > ParticipantsSheetClaimInvitationsController::MAX_PEOPLE) {
            return OfficialResultsApi::error('invalid_request', JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $sent = $this->messageBus->dispatch(new AskForMissingAnswers($competitionId, $participantIds))->last(HandledStamp::class)?->getResult();
        } catch (AnswerRemindersNotAvailable) {
            return OfficialResultsApi::error('not_available', JsonResponse::HTTP_CONFLICT, [
                'message' => $this->translator->trans('registration_question.reminder.not_available'),
            ]);
        }

        assert(is_int($sent));

        if ($sent > 0) {
            $this->sheetLiveUpdates->changedAfterResponse($competitionId);
        }

        return OfficialResultsApi::json(['sent' => $sent]);
    }
}
