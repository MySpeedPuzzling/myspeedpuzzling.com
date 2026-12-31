<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RemoveStopwatchPersonController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StopwatchPeopleWindow $window,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-people/{stopwatchId}/{personId}/remove',
        name: 'stopwatch_people_remove',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}', 'personId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $stopwatchId, string $personId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw new StopwatchNotFound();
        $this->window->assertCanChangePeople($stopwatchId, $player);

        // With an old token nothing happens, the list says so by still having everybody
        if ($this->window->isTokenValid($request)) {
            $this->messageBus->dispatch(new RemoveStopwatchPerson(Uuid::fromString($stopwatchId), $user->getUserIdentifier(), $personId));
        }

        return $this->window->afterRemoval($request, $player, $stopwatchId);
    }
}
