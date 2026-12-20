<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunRelease;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Make them official" for a round that never ran, and "Try again" after a release that met another result
 * (venue-parts.md §7): the same release as after the round's end - in the worker, with its live updates.
 */
final class AdvanceReleaseController extends AbstractController
{
    public function __construct(
        private readonly AdvanceHostActions $actions,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/zverejnit',
            'en' => '/en/online-rounds/{roundId}/advance/release',
            'es' => '/es/online-rounds/{roundId}/advance/release',
            'ja' => '/ja/online-rounds/{roundId}/advance/release',
            'fr' => '/fr/online-rounds/{roundId}/advance/release',
            'de' => '/de/online-rounds/{roundId}/advance/release',
        ],
        name: 'online_advance_release',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        [$onlineRound, $playerId] = $this->actions->admit($request, $roundId);
        $round = $onlineRound->round;
        $now = $this->clock->now();

        if ($playerId !== null) {
            $hasEnded = RoundClock::fromRound($round, $now)->hasEnded();

            if ($hasEnded || AdvanceRunRelease::mayReleaseByHand($round, $now)) {
                $this->messageBus->dispatch(new ReleaseAdvanceRuns($round->competition->id->toString(), $round->id->toString(), byHand: $hasEnded === false));
                $this->actions->say('success', 'release');
            } else {
                $this->actions->say('warning', 'release_not_yet');
            }
        }

        return $this->redirectToRoute('online_advance_runs', ['roundId' => $round->id->toString()], Response::HTTP_SEE_OTHER);
    }
}
