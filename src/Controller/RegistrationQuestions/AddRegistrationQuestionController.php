<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\FormData\RegistrationQuestionFormData;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionIdea;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddRegistrationQuestionController extends AbstractRegistrationQuestionFormController
{
    #[Route(path: self::PATH . '/add', name: 'add_registration_question', requirements: self::OF_AN_EVENT, methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $event = $this->event($competitionId);
        $data = new RegistrationQuestionFormData();
        $idea = RegistrationQuestionIdea::tryFrom($request->query->getString('idea'));

        if ($idea !== null) {
            $data->kind = $idea->kind();
            $data->label = $this->translator->trans($idea->labelKey());
            $data->help = $idea->helpKey() !== null ? $this->translator->trans($idea->helpKey()) : null;
        }

        $form = $this->form($event, $data, isNew: true);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            assert($data->kind !== null);
            $problems = $this->problemsOf(new AddRegistrationQuestion($event->id, Uuid::uuid7(), $data->kind, $data->draft()));

            if ($problems === []) {
                $this->addFlash('success', $this->translator->trans('registration_question.flash.added'));

                return $this->backToTheList($event->id);
            }

            $this->say($form, $problems);
        }

        // A refused form answers 422 (render() sets it when handed the form itself)
        return $this->render('registration_questions/form.html.twig', [
            'competition' => $event,
            'form' => $form,
            'question' => null,
            'answers' => 0,
        ]);
    }
}
