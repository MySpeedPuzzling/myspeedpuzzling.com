<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RefuseAnswerReminders;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "No more reminders from this event" (AnswerRemindersRefusalUrl), as ParticipantClaimInvitationsRefuseController: GET only shows the
 * page, mail scanners open links; the mail client's one-click POST gets a plain 200, the page's button a 303. It names the event,
 * never the person.
 */
final class RefuseAnswerRemindersController extends AbstractController
{
    public function __construct(
        private readonly UriSigner $uriSigner,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/registration-reminders/no-more/{participantId}',
        name: 'answer_reminders_refuse',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $participantId): Response
    {
        if ($this->uriSigner->checkRequest($request) === false) {
            throw $this->createNotFoundException();
        }

        $participant = $this->participantRepository->get($participantId);

        if ($request->isMethod('POST')) {
            $this->messageBus->dispatch(new RefuseAnswerReminders($participant->competition->id->toString(), $participant->id->toString()));

            return $request->request->getString('List-Unsubscribe') === 'One-Click'
                ? new Response('Unsubscribed.', Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8'])
                : $this->redirect($request->getUri(), Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('registration_questions/reminders_refuse.html.twig', [
            'refused' => $participant->answerRemindersRefusedAt !== null,
            'event_name' => $participant->competition->name,
            'action_url' => $request->getUri(),
        ]);
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
