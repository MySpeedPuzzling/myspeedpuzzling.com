<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The others under somebody's own clock, drawn again after a change (stopwatch_party_controller.js), and "Who is puzzling", the window
 * behind it. At any other time the address leads to their own clock
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class StopwatchPartyController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetStopwatchParty $getStopwatchParty,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-party/{stopwatchId}',
        name: 'stopwatch_party',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $stopwatchId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw new StopwatchNotFound();
        $isWindow = StopwatchPeopleWindow::isInWindow($request);

        if ($isWindow === false && $request->headers->has('Turbo-Frame') === false) {
            return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatchId]);
        }

        $party = $this->getStopwatchParty->ofPlayer($stopwatchId, $player->playerId, $user->getUserIdentifier());

        if ($isWindow && $party === null) {
            throw new StopwatchNotFound();
        }

        return StopwatchPeopleWindow::privately($this->render('stopwatch_people/' . ($isWindow ? 'party_window' : 'party_frame') . '.html.twig', [
            'party' => $party,
            'timezone' => $player->timezone,
            'saved' => $request->query->has('saved'),
        ]));
    }
}
