<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Stopwatch;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\EventSubscriber\MercureSubscribeCookieListener;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Has it started? For every phone in it, with the live topic (which only says "ask now") or without one, every few seconds. So it
 * reads one row by its key and renders nothing. Who joined adds `?person=` and is led on after "Back to 0:00". Not in it, taken out,
 * deleted, never there: all the same 404
 */
final class ApiPartyController extends AbstractController
{
    public function __construct(
        private readonly GetStopwatchParty $getStopwatchParty,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/api/stopwatch/{stopwatchId}/party',
        name: 'api_stopwatch_party',
        defaults: [MercureSubscribeCookieListener::PAGE_KEEPS_ITS_COOKIE => true],
        methods: ['GET'],
    )]
    public function __invoke(#[CurrentUser] UserInterface $user, string $stopwatchId, Request $request): JsonResponse
    {
        $state = $this->getStopwatchParty->state($stopwatchId, $user->getUserIdentifier(), $request->query->has('person') ? $request->query->getString('person') : null);

        $response = $state === null
            ? new JsonResponse(['ok' => false], Response::HTTP_NOT_FOUND)
            : new JsonResponse([
                'stopwatchId' => $state->stopwatchId,
                'startsAtMs' => $state->startsAtMs,
                'ownStopwatchId' => $state->ownStopwatchId,
                'mark' => $state->mark,
                'serverNowMs' => (int) $this->clock->now()->format('Uv'),
            ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
