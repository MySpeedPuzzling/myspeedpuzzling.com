<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Who is solving with you?" of a stopwatch that is not there yet: with the people it is prepared, on the puzzle chosen by then
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PrepareStopwatchController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StopwatchTogether $stopwatchTogether,
        private readonly StopwatchPeopleWindow $window,
    ) {
    }

    #[Route(path: '/{_locale}/stopwatch-people/new', name: 'stopwatch_people_new', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->stopwatchTogether->isOn() === false) {
            throw new StopwatchNotFound();
        }

        $puzzleId = $request->query->getString('puzzle');
        $puzzleId = Uuid::isValid($puzzleId) ? $puzzleId : null;

        // The window makes the id, so what is sent twice prepares one
        $sentId = $request->request->getString('stopwatch');
        $stopwatchId = Uuid::isValid($sentId) ? Uuid::fromString($sentId) : Uuid::uuid7();

        return $this->window->choose(
            $request,
            $player,
            $stopwatchId->toString(),
            url: $this->generateUrl('stopwatch_people_new', array_filter(['puzzle' => $puzzleId])),
            backUrl: $puzzleId !== null ? $this->generateUrl('stopwatch_puzzle', ['puzzleId' => $puzzleId]) : $this->generateUrl('stopwatch'),
            messages: static fn (array $people, StopwatchKind $kind, bool $isInviting): array => [new PrepareStopwatch($stopwatchId, $user->getUserIdentifier(), $puzzleId, $people, $kind, $isInviting)],
            kind: StopwatchKind::Own,
        );
    }
}
