<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchJoinAttempts;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Services\StopwatchPeopleWindow;
use SpeedPuzzling\Web\Services\StopwatchTogether;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Join" of somebody who came with a code. It leads to the stopwatch's own address, without the code
 */
final class JoinStopwatchByCodeController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetStopwatchToJoin $getStopwatchToJoin,
        private readonly StopwatchJoinAttempts $attempts,
        private readonly StopwatchPeopleWindow $window,
        private readonly StopwatchTogether $stopwatchTogether,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/s/{token}',
        name: 'stopwatch_join_by_code',
        requirements: ['token' => JoinStopwatchController::TOKEN],
        defaults: [NativeAuthPageSubscriber::ROUTE_DEFAULT => true, UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(string $token, Request $request): Response
    {
        // Whatever is in the way, the page of the code says it: sign in first, no longer valid, no room left
        $back = $this->redirectToRoute('stopwatch_join', ['token' => $token], Response::HTTP_SEE_OTHER);
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player?->userId === null || $this->stopwatchTogether->isOnForSomebody() === false || $this->window->isTokenValid($request) === false || $this->attempts->areUsedUp($request)) {
            return $back;
        }

        $codeHash = StopwatchJoinCode::hashOf($token);
        $stopwatch = $this->getStopwatchToJoin->byCode($codeHash, $player->playerId);

        if ($stopwatch === null) {
            // Here too, not only on the page it leads to: a script need not follow
            $this->attempts->countOne($request);

            return $back;
        }

        if ($stopwatch->isOwner === false) {
            try {
                $this->messageBus->dispatch(new JoinStopwatch(Uuid::fromString($stopwatch->stopwatchId), $player->userId, $codeHash));
            } catch (StopwatchNotFound) {
                // It started, or the code ended, in this very moment
                return $back;
            } catch (HandlerFailedException $exception) {
                if ($exception->getPrevious() instanceof TooManyStopwatchPeople) {
                    return $back;
                }

                throw $exception;
            }
        }

        return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatch->stopwatchId], Response::HTTP_SEE_OTHER);
    }
}
