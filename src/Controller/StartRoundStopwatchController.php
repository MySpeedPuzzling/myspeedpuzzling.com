<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\ScheduledRoundStart;
use SpeedPuzzling\Web\Value\ScheduledStartKind;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Start" - now, or resume a stopped stopwatch; then the projector page (AbstractRoundStopwatchController). With
 * "Reveal the puzzles" ticked the round's puzzles waiting for the stopwatch start come out now.
 *
 * A round with online timing starts with a countdown instead (ONLINE_COUNTDOWN_SECONDS): its phones must hear of the
 * start before it comes. The pages offer such a round only the countdown - this is for a page opened before that, or
 * before online timing was turned on (docs/features/online-competitions/start-precision.md).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class StartRoundStopwatchController extends AbstractRoundStopwatchController
{
    public const int ONLINE_COUNTDOWN_SECONDS = 10;

    #[Route(
        path: [
            'cs' => '/spustit-stopky-kola/{roundId}',
            'en' => '/en/start-round-stopwatch/{roundId}',
            'es' => '/es/start-round-stopwatch/{roundId}',
            'ja' => '/ja/start-round-stopwatch/{roundId}',
            'fr' => '/fr/start-round-stopwatch/{roundId}',
            'de' => '/de/start-round-stopwatch/{roundId}',
        ],
        name: 'start_round_stopwatch',
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId, OnlineRoundRepository $onlineRoundRepository): Response
    {
        return $this->act(
            $request,
            $roundId,
            function (CompetitionRound $round) use ($request, $roundId, $onlineRoundRepository): StartRoundStopwatch|ScheduleRoundStart {
                $reveal = self::revealedFields($request);

                // Any other state is answered as ever: running = nothing to do, counting down or ended = refused
                if ($round->stopwatchStatusAt($this->now()) === null && $onlineRoundRepository->ofRound($round->id->toString()) !== null) {
                    return new ScheduleRoundStart(
                        roundId: $round->id->toString(),
                        startsAt: ScheduledRoundStart::inSecondsAfterClick((string) self::ONLINE_COUNTDOWN_SECONDS, $this->clickedAt($request)),
                        actingPlayerId: $this->actingPlayerId(),
                        revealPuzzles: $reveal['revealPuzzles'],
                        revealListHash: $reveal['revealListHash'],
                        kind: ScheduledStartKind::Countdown,
                    );
                }

                return new StartRoundStopwatch(
                    $roundId,
                    revealPuzzles: $reveal['revealPuzzles'],
                    revealListHash: $reveal['revealListHash'],
                    clickedAt: $this->clickedAt($request),
                );
            },
            // Started from the stopwatch's control page: back to it. The projector page (and a control page opened before
            // this field came) stays on the big clock
            $request->request->getString('stay') === '1' ? 'manage_round_stopwatch' : 'round_stopwatch',
        );
    }
}
