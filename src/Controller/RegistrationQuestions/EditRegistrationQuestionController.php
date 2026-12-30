<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\FormData\RegistrationQuestionFormData;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditRegistrationQuestionController extends AbstractRegistrationQuestionFormController
{
    #[Route(path: self::PATH . '/{questionId}', name: 'edit_registration_question', requirements: self::OF_A_QUESTION, methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        string $competitionId,
        string $questionId,
        GetRegistrationQuestions $getRegistrationQuestions,
        RegistrationAnswersForOrganisers $answersForOrganisers,
    ): Response {
        $event = $this->event($competitionId);
        $asked = $getRegistrationQuestions->ofCompetition($event->id)[strtolower($questionId)] ?? throw new RegistrationQuestionNotFound();

        // A kind this page cannot write would lose its options
        if (in_array($asked->question->kind, RegistrationQuestionFormData::KINDS, true) === false) {
            throw new RegistrationQuestionNotFound();
        }

        $data = RegistrationQuestionFormData::fromQuestion($asked->question);
        $form = $this->form($event, $data, isNew: false);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $problems = $this->problemsOf(new EditRegistrationQuestion($event->id, $asked->question->id, $data->draft()));

            if ($problems === []) {
                $this->addFlash('success', $this->translator->trans('registration_question.flash.saved'));

                return $this->backToTheList($event->id);
            }

            $this->say($form, $problems);
        }

        return $this->render('registration_questions/form.html.twig', [
            'competition' => $event,
            'form' => $form,
            'question' => $asked,
            'answers' => $answersForOrganisers->countAnswered($event->id)[$asked->question->id] ?? 0,
        ]);
    }
}
