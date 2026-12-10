<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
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
 */
readonly final class OnlineRoundEndSafetyNet
{
    public function __construct(
        private MessageBusInterface $messageBus,
    ) {
    }

    public function plan(OnlineRound $onlineRound, DateTimeImmutable $now): void
    {
        if ($onlineRound->confirmsAutomatically() === false) {
            return;
        }

        $round = $onlineRound->round;
        $clock = RoundClock::fromRound($round, $now);

        if ($clock->endsAtMs === null) {
            return;
        }

        $delayMs = max(0, $clock->endsAtMs - RoundClock::milliseconds($now)) + OnlineAutoConfirmTiming::DELAY_MS;

        $this->messageBus->dispatch(
            new AutoConfirmOnlineRound($round->competition->id->toString(), $round->id->toString()),
            [new DelayStamp($delayMs), new DispatchAfterCurrentBusStamp()],
        );
    }
}
