<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\FormData\PairOrTeamQuestionFormData;
use SpeedPuzzling\Web\FormType\PairOrTeamQuestionFormType;
use SpeedPuzzling\Web\Message\AddPairOrTeamQuestions;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Pair or team": what to know about them, in which rounds - a question for each
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddPairOrTeamQuestionsController extends AbstractRegistrationQuestionFormController
{
    #[Route(path: self::PATH . '/pair-or-team', name: 'add_pair_or_team_questions', requirements: self::OF_AN_EVENT, methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $competitionId, GetRegistrationQuestions $getRegistrationQuestions, RoundNames $roundNames): Response
    {
        $event = $this->event($competitionId);
        $rounds = $event->registrationByRound ? $getRegistrationQuestions->pairAndTeamRoundsNotAsked($event->id) : [];

        // Nothing left to ask about: the list of ideas does not lead here
        if ($rounds === []) {
            throw new RegistrationQuestionNotFound();
        }

        $data = new PairOrTeamQuestionFormData();
        $data->roundIds = array_keys($rounds);
        $form = $this->createForm(PairOrTeamQuestionFormType::class, $data, [
            'rounds' => array_map(static fn (RegistrationQuestionRound $round): string => $roundNames->shown($round->name, $round->generatedName), $rounds),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $problems = $this->problemsOf(new AddPairOrTeamQuestions($event->id, array_values($data->roundIds), $data->asksPeople, $data->asksTeamName));

            if ($problems === []) {
                $this->addFlash('success', $this->translator->trans('registration_question.flash.added'));

                return $this->backToTheList($event->id);
            }

            $this->say($form, $problems);
        }

        return $this->render('registration_questions/pair_or_team.html.twig', [
            'competition' => $event,
            'form' => $form,
            'rounds' => $rounds,
            'question' => null,
            'answers' => 0,
        ]);
    }
}
