<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Message\DeleteRegistrationQuestion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DeleteRegistrationQuestionController extends AbstractRegistrationQuestionsController
{
    #[Route(path: self::PATH . '/{questionId}/delete', name: 'delete_registration_question', requirements: self::OF_A_QUESTION, methods: ['POST'])]
    public function __invoke(Request $request, string $competitionId, string $questionId): Response
    {
        $event = $this->event($competitionId);
        $this->checkToken($request);
        $isRefused = $this->problemsOf(new DeleteRegistrationQuestion($event->id, $questionId)) !== [];

        // Asked again in another tab meanwhile
        $this->addFlash($isRefused ? 'warning' : 'success', $this->translator->trans($isRefused ? 'registration_question.problem.still_asked' : 'registration_question.flash.deleted'));

        return $this->backToTheList($event->id);
    }
}
