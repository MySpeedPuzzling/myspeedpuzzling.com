<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Query\GetStopwatchJoinNonce;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The code the others scan. Showing it makes it valid for half an hour, so that is a POST: the page sends it by itself
 * (stopwatch_code_controller.js). GET is the window for who comes late. Only the picture: its address is no link, a long press in the
 * apps would share it
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class StopwatchCodeController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly StopwatchTogether $stopwatchTogether,
        private readonly StopwatchPeopleWindow $window,
        private readonly GetStopwatchJoinNonce $getStopwatchJoinNonce,
        private readonly StopwatchJoinCode $stopwatchJoinCode,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/stopwatch-people/{stopwatchId}/code',
        name: 'stopwatch_code',
        requirements: ['stopwatchId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(string $stopwatchId, Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->stopwatchTogether->isOn() === false) {
            throw new StopwatchNotFound();
        }

        $this->window->assertCanChangePeople($stopwatchId, $player);

        $picture = null;

        if ($request->isMethod('POST') && $this->window->isTokenValid($request)) {
            $this->messageBus->dispatch(new ShowStopwatchJoinCode(Uuid::fromString($stopwatchId), $user->getUserIdentifier()));
            $nonce = $this->getStopwatchJoinNonce->ofOwner($stopwatchId, $player->playerId) ?? throw new StopwatchNotFound();
            $picture = NameTagQrCode::svgNotKept($this->generateUrl(
                'stopwatch_join',
                ['token' => $this->stopwatchJoinCode->fromNonce($nonce)],
                UrlGeneratorInterface::ABSOLUTE_URL,
            ));
        }

        $place = match (true) {
            StopwatchPeopleWindow::isInWindow($request) => 'window',
            $request->headers->has('Turbo-Frame') => 'frame',
            default => 'page',
        };

        // An old token: no code, and the script must not take it for one
        $status = $request->isMethod('POST') && $picture === null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        return StopwatchPeopleWindow::privately($this->render('stopwatch_people/code_' . $place . '.html.twig', [
            'stopwatch_id' => $stopwatchId,
            'picture' => $picture,
        ], new Response(status: $status)));
    }
}
