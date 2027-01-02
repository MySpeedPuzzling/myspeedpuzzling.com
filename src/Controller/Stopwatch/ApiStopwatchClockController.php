<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use SpeedPuzzling\Web\EventSubscriber\MercureSubscribeCookieListener;
use SpeedPuzzling\Web\Query\GetSharedStopwatch;
use SpeedPuzzling\Web\Services\SharedStopwatchAnswer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What does the clock say? For every phone in a stopwatch with one clock on several phones, as /party is for one with a clock each. Who
 * joined adds `?person=` and is led on after "Back to 0:00". The owner's page asks also before anybody has joined
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ApiStopwatchClockController extends AbstractController
{
    public function __construct(
        private readonly GetSharedStopwatch $getSharedStopwatch,
        private readonly SharedStopwatchAnswer $answer,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/clock',
        name: 'api_stopwatch_clock',
        defaults: [MercureSubscribeCookieListener::PAGE_KEEPS_ITS_COOKIE => true],
        methods: ['GET'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        $state = $this->getSharedStopwatch->state($stopwatchId, $user->getUserIdentifier(), $request->query->has('person') ? $request->query->getString('person') : null);

        if ($state === null && $this->getSharedStopwatch->isStillOfOnePhone($stopwatchId, $user->getUserIdentifier())) {
            // Nobody has joined yet: a 404 every minute would count against the phone that waits for it
            return $this->answer->privately($this->answer->stillOfOnePhone($stopwatchId));
        }

        return $state === null ? $this->answer->notThere() : $this->answer->privately($this->answer->clock($state));
    }
}
