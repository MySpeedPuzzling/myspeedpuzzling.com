<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ParticipantsSheet;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\LookAtChangedRegistrationAnswers;
use SpeedPuzzling\Web\Query\GetChangedRegistrationAnswers;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An organiser looks at the answers people have changed (docs/features/competitions-management/registration.md "Own questions"): sent when
 * they open the list, and once by the sheet itself for somebody who never looked, which sets their start. Answers the list as it still is
 * for this visit (RegistrationLookTimes) - looking never empties it under their eyes.
 */
final class ParticipantsSheetChangedAnswersController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly GetChangedRegistrationAnswers $getChangedRegistrationAnswers,
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly OfficialResultsApi $api,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/participants-sheet-api/{competitionId}/changed-answers',
        name: 'participants_sheet_changed_answers',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): JsonResponse
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $actingPlayerId = $this->api->authorise($request, $competitionId, write: true);

        if ($actingPlayerId instanceof JsonResponse) {
            return $actingPlayerId;
        }

        if ($competition->registrationHasOwnQuestions === false && $this->roundRepository->registeringWholeTeams($competition) === []) {
            return OfficialResultsApi::error('no_own_questions', JsonResponse::HTTP_CONFLICT);
        }

        $this->messageBus->dispatch(new LookAtChangedRegistrationAnswers($competitionId, $actingPlayerId));

        return OfficialResultsApi::json(['changedAnswers' => $this->getChangedRegistrationAnswers->forOrganiser($competitionId, $actingPlayerId)]);
    }
}
