<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\StopwatchTap;
use SpeedPuzzling\Web\Value\StopwatchTapAction;

/**
 * The owner's page was opened before somebody joined, and a tap of it may have waited for a signal since: it sends the Start, Stop and
 * Continue of a stopwatch of one phone. On a clock several phones share they are written as taps. One that does not fit any more
 * changes nothing and is no error, the page would send it again and again
 */
readonly final class StopwatchOldPage
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param Stopwatch $stopwatch its row is taken already (StopwatchRepository::getForPeople())
     */
    public function start(Stopwatch $stopwatch, DateTimeImmutable $tappedAt): void
    {
        $this->tap($stopwatch, StopwatchTapAction::Start, self::milliseconds($tappedAt));
    }

    /**
     * @param null|int $lap the lap it was tapped on, as on any stopwatch
     */
    public function stop(Stopwatch $stopwatch, null|int $shownTotalMs, null|int $lap): void
    {
        $stopwatch = $this->asItIsNow($stopwatch);

        if ($stopwatch->status !== StopwatchStatus::Running || ($lap !== null && $lap !== $stopwatch->lapCount())) {
            return;
        }

        // It says what it showed and not when
        $clock = $stopwatch->sharedClock();
        $atMs = $shownTotalMs === null ? self::milliseconds($this->clock->now()) : (int) $clock->runningSinceMs() + max(0, $shownTotalMs - $clock->totalMs());

        $this->tap($stopwatch, StopwatchTapAction::Stop, $atMs, $shownTotalMs);
    }

    /**
     * After somebody else's tap the owner has not seen what they would go on from
     */
    public function resume(Stopwatch $stopwatch, DateTimeImmutable $tappedAt, null|int $lap): void
    {
        $stopwatch = $this->asItIsNow($stopwatch);

        if ($stopwatch->tappedBy?->id->equals($stopwatch->player->id) !== true || ($lap !== null && $lap !== $stopwatch->lapCount())) {
            return;
        }

        $this->tap($stopwatch, StopwatchTapAction::Continue, self::milliseconds($tappedAt));
    }

    private function asItIsNow(Stopwatch $stopwatch): Stopwatch
    {
        return $this->stopwatchRepository->getForPeople($stopwatch->id->toString());
    }

    private function tap(Stopwatch $stopwatch, StopwatchTapAction $action, int $atMs, null|int $shownTotalMs = null): void
    {
        $stopwatch->tap(new StopwatchTap(Uuid::uuid7(), $stopwatch->tapId, $action, $atMs, $shownTotalMs), $stopwatch->player, $this->clock->now());
    }

    private static function milliseconds(DateTimeImmutable $moment): int
    {
        return (int) $moment->format('Uv');
    }
}
