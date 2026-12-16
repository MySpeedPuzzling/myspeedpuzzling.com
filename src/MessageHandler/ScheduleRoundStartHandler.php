<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Services\RoundStopwatchReveal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Value\RoundStopwatchRefusal;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\ScheduledRoundStart;
use SpeedPuzzling\Web\Value\ScheduledStartKind;

/**
 * A start at a moment ahead - "Start in 10 s", "Start at 19:00:00" (CompetitionRound::scheduleStopwatchStart(), the
 * countdown every device shows by itself). The caller checked the rights (COMPETITION_EDIT); the acting player is not
 * stored. A start too close for the phones of an online round moves later (startsAt()). A round with online timing that ended is told to be reset first (RoundStopwatchRefusal::EndedUseReset).
 * Publishes nothing: the controller tells the open pages once the dispatch returned, after the commit
 * (RoundStopwatchLiveUpdates).
 *
 * The reveal on the stopwatch start (RoundStopwatchReveal): a reveal still ahead from an earlier countdown is withdrawn
 * first - always, ticked or not, so moving a countdown never reveals at its old moment - then "Reveal the puzzles"
 * (ScheduleRoundStart::$revealPuzzles) sets the new start's moment (+ the round's stopwatch reveal delay): hidden until
 * the countdown ends and the delay has passed.
 */
#[AsMessageHandler]
readonly final class ScheduleRoundStartHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
        private RoundStopwatchReveal $roundStopwatchReveal,
        private OnlineRoundEndSafetyNet $onlineRoundEndSafetyNet,
    ) {
    }

    /**
     * @throws RoundStopwatchRefused
     */
    public function __invoke(ScheduleRoundStart $message): void
    {
        // First - it clears the entity manager when it locks
        $withReveal = $this->roundStopwatchReveal->lockIfNeeded($message->roundId, $message->revealPuzzles);
        $round = $this->competitionRoundRepository->get($message->roundId);
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        // Its lead is counted from here on - no wait for another press may eat it up
        if ($onlineRound !== null && $withReveal === false) {
            $this->competitionRoundRepository->lockForChange($round);
        }

        // After the lock - a wait for it never leaves the action at a moment already past
        $now = $this->clock->now();
        $startsAt = self::startsAt($message, $round, $onlineRound !== null, $now);

        // Every check before anything changes
        if ($withReveal && $message->revealPuzzles) {
            $this->roundStopwatchReveal->checkConfirmed($round, $now, $message->revealListHash, $startsAt);
        }

        $round->scheduleStopwatchStart(
            $startsAt,
            $now,
            onlineTiming: $onlineRound !== null,
        );

        // Automatic confirmation: the round's end at its time limit (join-link.md §3.2)
        if ($onlineRound !== null) {
            $this->onlineRoundEndSafetyNet->plan($onlineRound, $now);
        }

        if ($withReveal === false) {
            return;
        }

        $changed = $this->roundStopwatchReveal->withdrawFuture($round, $now);

        if ($message->revealPuzzles) {
            $changed += $this->roundStopwatchReveal->revealAt($round, $startsAt);
        }

        $this->roundStopwatchReveal->resync($changed);
    }

    /**
     * The start asked for - moved later when it leaves the phones of an online round less than MINIMUM_LEAD_SECONDS to
     * hear of it (a slow request, a wait for the lock, "Start at" pressed moments before): decided here, after the lock,
     * because only now nothing more can eat the time up. The countdown already set to that very moment stays as it is
     * (a second press never moves it).
     *
     * @throws RoundStopwatchRefused the countdown of an online round is in its last seconds - it is not moved any more
     */
    private static function startsAt(ScheduleRoundStart $message, CompetitionRound $round, bool $onlineTiming, DateTimeImmutable $now): DateTimeImmutable
    {
        $status = $round->stopwatchStatusAt($now);
        $sameAsSet = $status === RoundStopwatchStatus::SCHEDULED
            && $round->stopwatchStartedAt?->getTimestamp() === $message->startsAt->getTimestamp();

        $mayMove = match ($message->kind) {
            ScheduledStartKind::Countdown => true,
            // A moment already past is the organiser's mistake - refused (StartInThePast), never a start now
            ScheduledStartKind::Moment => $message->startsAt >= $now,
            ScheduledStartKind::ExactMoment => false,
        };

        if ($mayMove === false || $sameAsSet) {
            return $message->startsAt;
        }

        // Seconds before GO a phone may not hear in time that it moved - it would show GO and jump back. Cancel still works.
        if ($onlineTiming && $status === RoundStopwatchStatus::SCHEDULED && $round->stopwatchStartedAt < $now->modify('+' . ScheduledRoundStart::MINIMUM_LEAD_SECONDS . ' seconds')) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::StartScheduled);
        }

        return ScheduledRoundStart::withLead($message->startsAt, $now, $onlineTiming ? ScheduledRoundStart::MINIMUM_LEAD_SECONDS : 0);
    }
}
