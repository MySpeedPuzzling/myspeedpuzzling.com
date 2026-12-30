<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PutRegistrationQuestionAsideController extends AbstractRegistrationQuestionsController
{
    #[Route(path: self::PATH . '/{questionId}/aside', name: 'put_registration_question_aside', requirements: self::OF_A_QUESTION, methods: ['POST'])]
    public function __invoke(Request $request, string $competitionId, string $questionId): Response
    {
        $event = $this->event($competitionId);
        $this->checkToken($request);
        $aside = $request->request->getString('aside') === '1';
        $isRefused = $this->problemsOf(new PutRegistrationQuestionAside($event->id, $questionId, $aside)) !== [];

        $this->addFlash($isRefused ? 'warning' : 'success', $this->translator->trans(match (true) {
            $isRefused => 'registration_question.problem.too_many_questions',
            $aside => 'registration_question.flash.aside',
            default => 'registration_question.flash.asked_again',
        }, ['%limit%' => RegistrationQuestion::MAX_IN_USE]));

        return $this->backToTheList($event->id);
    }
}
