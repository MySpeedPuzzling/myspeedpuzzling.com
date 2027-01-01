<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Not with me" and "Leave this stopwatch"
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeaveStopwatchController extends AbstractController
{
    public function __construct(
        private readonly StopwatchPeopleWindow $window,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-leave/{stopwatchId}',
        name: 'stopwatch_leave',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $stopwatchId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        if ($this->window->isTokenValid($request) === false) {
            return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatchId], Response::HTTP_SEE_OTHER);
        }

        try {
            $this->messageBus->dispatch(new LeaveStopwatch(Uuid::fromString($stopwatchId), $user->getUserIdentifier()));
        } catch (StopwatchNotFound) {
            // They are not on its list any more, which is what they wanted
        }

        // It is not theirs any more: their own stopwatch
        return $this->redirectToRoute('stopwatch', [], Response::HTTP_SEE_OTHER);
    }
}
