<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapsesOfRound;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\MessageHandler\PlanOnlineTimelapseRenderHandler;
use SpeedPuzzling\Web\MessageHandler\PublishOnlineRoundWhenDoneHandler;
use SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The round-end safety net of the automatic confirmation (docs/features/online-competitions/join-link.md §3.2): an
 * AutoConfirmOnlineRound for the moment the round's clock ends plus OnlineAutoConfirmTiming::DELAY_MS (the last tap's
 * undo window), on the async transport with a delay, after the commit.
 *
 * Why this trigger: the round's end is known the moment its clock is set - a start ("Start in 10 s", "Start at", Start)
 * ends at the time limit, "End now" at once - so the handlers that set it queue one delayed message, and nothing has to
 * watch the clock (no cron, no sweep, no new consumer). A moved start, a Reset or a second End queue another one; an
 * early or stale one is harmless - only settled finishes without a result are ever confirmed, under the lock. An
 * organiser switching a started round to automatic queues one too (UpdateOnlineRoundSettingsHandler): the taps made
 * before the switch had no message of their own.
 *
 * A round with extra time (docs/features/online-competitions/extra-time.md) gets a second AutoConfirmOnlineRound at the
 * end of the extra time, and its publishing and time-lapses count from there; the release of solves in advance stays at
 * the limit.
 *
 * The same end plans the round's publishing by itself (planPublishing(), venue-parts.md §2 "Publishing"): the first
 * PublishOnlineRoundWhenDone, with the end it is for - a later Start, End or Reset plans a chain of its own and the old
 * one stops at its next ask.
 */
readonly final class OnlineRoundEndSafetyNet
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private GetOnlineAdvanceRounds $getOnlineAdvanceRounds,
    ) {
    }

    public function plan(OnlineRound $onlineRound, DateTimeImmutable $now): void
    {
        $this->planTimelapses($onlineRound, $now);

        if ($this->getOnlineAdvanceRounds->hasRuns($onlineRound->round->id->toString())) {
            $this->planAdvanceRelease($onlineRound, $now);
        }

        if ($onlineRound->confirmsAutomatically() === false) {
            return;
        }

        $round = $onlineRound->round;
        $clock = RoundClock::ofOnlineRound($onlineRound, $now);

        if ($clock->endsAtMs === null) {
            return;
        }

        // At the limit (or the stop) as ever, and in a round with extra time once more at its end
        // (docs/features/online-competitions/extra-time.md): nobody has to keep a page open for it
        foreach (array_unique([$clock->endsAtMs, $clock->finalEndsAtMs() ?? $clock->endsAtMs]) as $endMs) {
            $this->messageBus->dispatch(
                new AutoConfirmOnlineRound($round->competition->id->toString(), $round->id->toString()),
                [new DelayStamp(max(0, $endMs - RoundClock::milliseconds($now)) + OnlineAutoConfirmTiming::DELAY_MS), new DispatchAfterCurrentBusStamp()],
            );
        }

        $this->planPublishing($onlineRound, $now);
    }

    /**
     * The accepted solves recorded in advance become official (venue-parts.md §7) - a little after the end, before the
     * round publishes itself, whatever its confirmation. Also asked by an accept while the round runs or after its end;
     * nothing for a round that has not started (its start asks again).
     */
    public function planAdvanceRelease(OnlineRound $onlineRound, DateTimeImmutable $now): void
    {
        $round = $onlineRound->round;
        $clock = RoundClock::fromRound($round, $now);

        if ($clock->endsAtMs === null || $clock->isWaiting()) {
            return;
        }

        $this->messageBus->dispatch(
            new ReleaseAdvanceRuns($round->competition->id->toString(), $round->id->toString(), $clock->endsAtMs),
            [new DelayStamp(max(0, $clock->endsAtMs + ReleaseAdvanceRuns::AFTER_END_MS - RoundClock::milliseconds($now))), new DispatchAfterCurrentBusStamp()],
        );
    }

    /**
     * The time-lapse videos of everybody who has none yet, 3 minutes after the round's end (venue.md §5) - also those who
     * never tapped Done; in a camera round with the time-lapse on, whatever the round's confirmation
     */
    private function planTimelapses(OnlineRound $onlineRound, DateTimeImmutable $now): void
    {
        if ($onlineRound->usesCamera() === false || $this->onlineTimelapseSettings->isOn() === false) {
            return;
        }

        // After the extra time too, if the round has one (extra-time.md)
        $clock = RoundClock::ofOnlineRound($onlineRound, $now);
        $endMs = $clock->finalEndsAtMs();

        if ($endMs === null || $clock->startedAtMs === null) {
            return;
        }

        $delayMs = max(0, $endMs - RoundClock::milliseconds($now)) + PlanOnlineTimelapseRenderHandler::AFTER_DONE_MS;

        $this->messageBus->dispatch(
            new PlanOnlineTimelapsesOfRound($onlineRound->round->id->toString(), $clock->startedAtMs),
            [new DelayStamp($delayMs), new DispatchAfterCurrentBusStamp()],
        );
    }

    /**
     * The first ask of the round's publishing by itself (venue-parts.md §2 "Publishing", PublishOnlineRoundWhenDone):
     * after the safety net had its turn - also when the switch is turned on after the end (UpdateOnlineRoundSettingsHandler).
     * Nothing for a round that does not publish itself, has no end yet or was published before.
     */
    public function planPublishing(OnlineRound $onlineRound, DateTimeImmutable $now): void
    {
        $round = $onlineRound->round;

        if ($onlineRound->publishesItselfNow() === false || $round->resultsFirstPublishedAt !== null) {
            return;
        }

        // The end of the extra time in a round with it (extra-time.md) - else the limit or the stop, as ever
        $endMs = RoundClock::ofOnlineRound($onlineRound, $now)->finalEndsAtMs();

        if ($endMs === null) {
            return;
        }

        // The first ask once the time-up questions had their time - nothing is published before (venue-parts.md §2)
        $delayMs = max(0, $endMs + PublishOnlineRoundWhenDoneHandler::TIME_UP_QUESTIONS_MS - RoundClock::milliseconds($now));

        $this->messageBus->dispatch(
            new PublishOnlineRoundWhenDone($round->competition->id->toString(), $round->id->toString(), $endMs),
            [new DelayStamp($delayMs), new DispatchAfterCurrentBusStamp()],
        );
    }
}
