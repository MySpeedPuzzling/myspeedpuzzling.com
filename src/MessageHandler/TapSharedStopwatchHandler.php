<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchUsers;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchTap;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use SpeedPuzzling\Web\Value\StopwatchTapOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class TapSharedStopwatchHandler
{
    // A phone that kept a Start for longer is not trusted to know when it was, as on any stopwatch (ApiStartController). Stop and Continue
    // have the laps before them as a measure
    private const int OLDEST_START_MS = 86_400_000;

    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private PlayerRepository $playerRepository,
        private StopwatchUsers $stopwatchUsers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StopwatchNotFound for everybody who is not in it, whatever the reason
     */
    public function __invoke(TapSharedStopwatch $message): StopwatchTapOutcome
    {
        $player = $this->playerRepository->findByUserId($message->userId);
        // Two at once: the second one hears what the first has made of the clock
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($player === null || $stopwatch->kind !== StopwatchKind::Together || $this->stopwatchUsers->isUsedBy($stopwatch, $player) === false) {
            throw new StopwatchNotFound();
        }

        // Only now: it may have waited for the other one
        $now = $this->clock->now();
        $nowMs = (int) $now->format('Uv');
        $atMs = $message->atMs ?? $nowMs - $message->agoMs;

        if ($message->action === StopwatchTapAction::Start) {
            $atMs = max($atMs, $nowMs - self::OLDEST_START_MS);
        }

        return $stopwatch->tap(new StopwatchTap($message->tapId, $message->madeOn, $message->action, $atMs, $message->shownTotalMs), $player, $now);
    }
}
