<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Message\MoveRegistrationQuestion;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MoveRegistrationQuestionController extends AbstractRegistrationQuestionsController
{
    #[Route(path: self::PATH . '/{questionId}/move', name: 'move_registration_question', requirements: self::OF_A_QUESTION, methods: ['POST'])]
    public function __invoke(Request $request, string $competitionId, string $questionId): Response
    {
        $event = $this->event($competitionId);
        $this->checkToken($request);
        $this->messageBus->dispatch(new MoveRegistrationQuestion($event->id, $questionId, up: $request->request->getString('direction') === 'up'));

        return $this->backToTheList($event->id);
    }
}
