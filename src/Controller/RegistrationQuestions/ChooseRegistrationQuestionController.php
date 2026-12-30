<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionIdea;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "What do you want to ask?": the questions many events ask, and one in the organiser's own words
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChooseRegistrationQuestionController extends AbstractRegistrationQuestionsController
{
    #[Route(path: self::PATH . '/new', name: 'choose_registration_question', requirements: self::OF_AN_EVENT, methods: ['GET'])]
    public function __invoke(string $competitionId, GetRegistrationQuestions $getRegistrationQuestions): Response
    {
        $event = $this->event($competitionId);
        $questions = $getRegistrationQuestions->ofCompetition($event->id);
        $asked = array_filter($questions, static fn (RegistrationQuestionAsked $one): bool => $one->question->isAside === false);
        // Where people choose a pairs or teams round, that round is asked instead of the whole event in one line of text
        $pairsAndTeams = $event->registrationByRound ? $getRegistrationQuestions->pairAndTeamRounds($event->id) : [];
        $usual = array_filter(RegistrationQuestionIdea::cases(), static fn (RegistrationQuestionIdea $idea): bool => $idea->isUsual() && ($idea !== RegistrationQuestionIdea::TeamOrPartner || $pairsAndTeams === []));

        return $this->render('registration_questions/choose.html.twig', [
            'competition' => $event,
            'usual' => array_values($usual),
            'asks_pairs_and_teams' => $pairsAndTeams !== [] && $getRegistrationQuestions->pairAndTeamRoundsNotAsked($event->id) !== [],
            'more' => array_values(array_filter(RegistrationQuestionIdea::cases(), static fn (RegistrationQuestionIdea $idea): bool => $idea->isUsual() === false)),
            'too_many' => match (true) {
                count($asked) >= RegistrationQuestion::MAX_IN_USE => $this->translator->trans('registration_question.problem.too_many_questions', ['%limit%' => RegistrationQuestion::MAX_IN_USE]),
                count($questions) >= RegistrationQuestion::MAX_KEPT => $this->translator->trans('registration_question.problem.too_many_kept', ['%limit%' => RegistrationQuestion::MAX_KEPT]),
                default => null,
            },
        ]);
    }
}
