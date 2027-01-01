<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\JoinStopwatch;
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
 * "Join" of somebody the owner put on the list
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class JoinStopwatchFromListController extends AbstractController
{
    public function __construct(
        private readonly StopwatchPeopleWindow $window,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-join/{stopwatchId}',
        name: 'stopwatch_join_from_list',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $stopwatchId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        // With an old token nothing happens, the page still has its "Join"
        if ($this->window->isTokenValid($request)) {
            try {
                $this->messageBus->dispatch(new JoinStopwatch(Uuid::fromString($stopwatchId), $user->getUserIdentifier()));
            } catch (StopwatchNotFound) {
                // It started, or they were taken off, in this very moment: its address decides what they see
            }
        }

        return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatchId], Response::HTTP_SEE_OTHER);
    }
}
