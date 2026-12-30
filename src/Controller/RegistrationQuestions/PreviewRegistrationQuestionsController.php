<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The questions as the people who register meet them: the same template, with every round ticked
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PreviewRegistrationQuestionsController extends AbstractRegistrationQuestionsController
{
    #[Route(path: self::PATH . '/preview', name: 'preview_registration_questions', requirements: self::OF_AN_EVENT, methods: ['GET'])]
    public function __invoke(string $competitionId, GetRegistrationQuestions $getRegistrationQuestions, GetRegistrationRounds $getRegistrationRounds): Response
    {
        $event = $this->event($competitionId);
        $roundIds = $event->registrationByRound ? array_keys($getRegistrationRounds->ofCompetition($event->id)) : [];

        return $this->render('registration_questions/preview.html.twig', [
            'competition' => $event,
            'questions' => RegistrationQuestionForm::ofRegistration(
                $getRegistrationQuestions->forSomebodyNew($event),
                new RegistrationOwnAnswers(),
                listedRoundIds: $roundIds,
                tickedRoundIds: $roundIds,
                choosesRounds: $event->registrationByRound,
            ),
        ]);
    }
}
