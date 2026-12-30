<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What the clock on the hosts' Stage page polls (online_stage/_clock.html.twig, OnlineLiveState::forClock()): the round's
 * clock and how many phones hold the start - numbers, never a person. Hosts share that page on a screen; the control room's
 * `online_live` says who solved in advance (venue-parts.md §7 "The secret") and stays with the control room.
 */
final class EventRoundClockController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly OnlineLiveState $onlineLiveState,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/clock.json',
            'en' => '/en/online-rounds/{roundId}/clock.json',
            'es' => '/es/online-rounds/{roundId}/clock.json',
            'ja' => '/ja/online-rounds/{roundId}/clock.json',
            'fr' => '/fr/online-rounds/{roundId}/clock.json',
            'de' => '/de/online-rounds/{roundId}/clock.json',
        ],
        name: 'event_round_clock',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        return OfficialResultsApi::json($this->onlineLiveState->forClock($access['round'], $access['onlineRound']));
    }
}
