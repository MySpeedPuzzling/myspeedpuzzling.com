<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Who is solving with you?" of a stopwatch that is there, running or not
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddStopwatchPeopleController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StopwatchTogether $stopwatchTogether,
        private readonly StopwatchPeopleWindow $window,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-people/{stopwatchId}/add',
        name: 'stopwatch_people_add',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $stopwatchId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->stopwatchTogether->isOn() === false) {
            throw new StopwatchNotFound();
        }

        $stopwatch = $this->window->assertCanChangePeople($stopwatchId, $player);
        $id = Uuid::fromString($stopwatchId);
        $userId = $user->getUserIdentifier();

        return $this->window->choose(
            $request,
            $player,
            $stopwatchId,
            url: $this->generateUrl('stopwatch_people_add', ['stopwatchId' => $stopwatchId]),
            backUrl: $this->generateUrl('stopwatch', ['stopwatchId' => $stopwatchId]),
            messages: static fn (array $people, StopwatchKind $kind, bool $isInviting): array => array_values(array_filter([
                $stopwatch->status === StopwatchStatus::NotStarted && $kind !== $stopwatch->kind->asChosen() ? new ChooseStopwatchKind($id, $userId, $kind) : null,
                $people !== [] ? new AddStopwatchPeople($id, $userId, $people, $isInviting) : null,
            ])),
            kind: $stopwatch->status === StopwatchStatus::NotStarted ? $stopwatch->kind->asChosen() : null,
            isEach: $stopwatch->status !== StopwatchStatus::NotStarted && $stopwatch->kind === StopwatchKind::Each,
        );
    }
}
