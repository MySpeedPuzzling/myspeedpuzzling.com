<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Controller\AbstractRoundStopwatchController;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Bring everyone to this round" (docs/features/online-competitions/README.md §5.4 "After a round"): the hosts of a round that
 * has not started end the stay of everybody who still looks at the result of an earlier one - one moment for the round
 * (NextRoundTaps::recordForEverybody()), the counterpart of each person's own tap. Nothing of the event changes. The pages
 * hear of it as of every change of a clock in the event (the round's clock is pushed again as it is, the next heartbeat names
 * the round) and read their state. Asked by script from the control room and the Round Stopwatch (staying_people.js):
 * `{"called": true}`, or `{"error": …}` - 403 `invalid_csrf`, 404 `round_not_online`, 503 `try_again`.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BringEveryoneToRoundController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly NextRoundTaps $nextRoundTaps,
        private readonly RoundStopwatchLiveUpdates $liveUpdates,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/privest-vsechny',
            'en' => '/en/online-rounds/{roundId}/bring-everyone',
            'es' => '/es/online-rounds/{roundId}/bring-everyone',
            'ja' => '/ja/online-rounds/{roundId}/bring-everyone',
            'fr' => '/fr/online-rounds/{roundId}/bring-everyone',
            'de' => '/de/online-rounds/{roundId}/bring-everyone',
        ],
        name: 'online_round_bring_everyone',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        if ($this->isCsrfTokenValid(AbstractRoundStopwatchController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return self::answer(['error' => 'invalid_csrf'], JsonResponse::HTTP_FORBIDDEN);
        }

        $roundId = $round->id->toString();

        if ($this->onlineRoundRepository->ofRound($roundId) === null) {
            return self::answer(['error' => 'round_not_online'], JsonResponse::HTTP_NOT_FOUND);
        }

        $now = $this->clock->now();

        // It counts down or runs: everybody is there already
        if (RoundClock::fromRound($round, $now)->isWaiting()) {
            try {
                $this->nextRoundTaps->recordForEverybody($roundId, RoundClock::milliseconds($now) + NextRoundTaps::END_ROUNDED_UP_MS);
            } catch (\Throwable $e) {
                $this->logger->warning('Bringing everybody to the next round was not stored', ['round_id' => $roundId, 'exception' => $e]);

                return self::answer(['error' => 'try_again'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
            }

            $this->liveUpdates->stopwatchChanged($roundId);
        }

        return self::answer(['called' => true]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function answer(array $data, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
