<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\DropVoicesOfBeforeTheRound;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetRoundStopwatchState;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\RoundStopwatchState;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCameraOff;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Tells every open page of a round what its stopwatch does now - a public Mercure update on `/round-stopwatch/{roundId}`
 * (topic()) carrying the whole state (RoundStopwatchState: the projector page, the stopwatch control page, the live
 * entry, the participants' pages of online rounds).
 *
 * Called by the controllers after the dispatch returned, i.e. after the commit - never from a handler: a start
 * announced from inside the transaction would start every phone even when the commit then fails. The state is read
 * back from the database, so it is what was committed. A Mercure failure never fails the write: it is logged
 * (warning) and the pages catch up on their next state fetch. The phones of online rounds do not depend on the push
 * alone: their next heartbeat carries the new clock (OnlineAccessLight::roundClockChanged(), told first).
 *
 * The round's lounge is told too (LoungeSignal::clockChanged(): its shared answer forgotten, the pages read it again): who
 * may be in it changes with the clock - a camera of somebody whose round just started leaves it at once, not after a
 * cached answer's second (venue-parts.md §4 "As built: F2").
 */
final readonly class RoundStopwatchLiveUpdates
{
    public function __construct(
        private HubInterface $hub,
        private GetRoundStopwatchState $getRoundStopwatchState,
        private LoggerInterface $logger,
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineAccessLight $onlineAccessLight,
        private LoungeDays $loungeDays,
        private LoungeSignal $loungeSignal,
        private OnlineVenueLiveUpdates $onlineVenueLiveUpdates,
        private GetEventsOfAdvanceRun $getEventsOfAdvanceRun,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private AdvanceCameraOff $advanceCameraOff,
        private NextRoundTaps $nextRoundTaps,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private StageMeetingRemoval $stageMeetingRemoval,
    ) {
    }

    public static function topic(string $roundId): string
    {
        return OfficialResultsSubscription::stopwatchTopic($roundId);
    }

    /**
     * Just before a round's clock is dispatched to move: a start that is called off, moved or reset leaves no trace on the
     * round, so the lounge microphones it had switched off go now (LoungeAccess::openedBeforeTheirRound()). Nothing for a
     * clock without a start - a first countdown. Never fails the clock, never makes it wait for the lounge.
     */
    public function clockWillMove(string $roundId): void
    {
        try {
            $round = $this->competitionRoundRepository->get($roundId);

            if ($round->stopwatchStartedAt === null || $this->loungeDays->ofRound($round) === null) {
                return;
            }

            $this->messageBus->dispatch(new DropVoicesOfBeforeTheRound($round->competition->id->toString()));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not delete the lounge voices of before a round', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * @return null|RoundStopwatchState what was published - null when nothing could be (logged)
     */
    public function stopwatchChanged(string $roundId): null|RoundStopwatchState
    {
        $this->tellHeartbeats($roundId);

        try {
            $state = $this->getRoundStopwatchState->forRound($roundId);

            $this->hub->publish(new Update(
                self::topic($roundId),
                json_encode($state, JSON_THROW_ON_ERROR),
                private: false,
            ));

            return $state;
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish a round stopwatch update', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * The hosts' attendance page: the pairs and teams nobody confirmed of a round that starts are urgent now, those of one
     * that ended go (venue-parts.md §9). The start itself comes seconds after a scheduling, the time limit without any write:
     * the list says when (GetVenueAttendance changesAtMs) and the page reads again then. Only called for an event with online timing
     */
    private function attendanceChanged(CompetitionRound $round): void
    {
        if ($round->category !== RoundCategory::Solo) {
            $this->onlineVenueLiveUpdates->attendanceChanged($round->competition->id->toString());
        }
    }

    /**
     * A countdown takes every page of the round along, also from the result of an earlier one (README §5.4 "After a round") -
     * called off or reset it must not send them back there. A clock that waits only renews what a start wrote: a Cancel or a
     * Reset that changed nothing brings nobody here.
     */
    private function everybodyIsHere(CompetitionRound $round): void
    {
        $now = $this->clock->now();
        $clock = RoundClock::fromRound($round, $now);

        if ($clock->hasEnded()) {
            return;
        }

        try {
            $this->nextRoundTaps->recordForEverybody($round->id->toString(), RoundClock::milliseconds($now) + NextRoundTaps::END_ROUNDED_UP_MS, onlyIfKnown: $clock->isWaiting());
        } catch (\Throwable $exception) {
            $this->logger->warning('That everybody is at a round now was not stored - a start called off may show some the round before again', [
                'round_id' => $round->id->toString(),
                'exception' => $exception,
            ]);
        }
    }

    private function tellHeartbeats(string $roundId): void
    {
        try {
            $round = $this->competitionRoundRepository->get($roundId);
            // Before any page is told: its next read knows that everybody is at this round now
            $this->everybodyIsHere($round);
            $this->onlineAccessLight->roundClockChanged($round->id->toString(), $round->competition->id->toString());
            // Whose camera stays off until this round has ended (AdvanceCamera), also in other events of theirs - before anybody
            // is told
            foreach ($this->getEventsOfAdvanceRun->ofRound($round->id->toString()) as $competitionId) {
                $this->onlinePeopleDirectory->forget($competitionId);
            }

            // A round that had ended runs or waits again: a camera turned on since the end goes off for good
            $this->advanceCameraOff->inEvent($round->competition->id->toString());

            $day = $this->loungeDays->ofRound($round);

            if ($day !== null) {
                $this->loungeSignal->clockChanged($day);
                $this->attendanceChanged($round);
                // Whose round begins stands on the Stage no more: out of the public stage meeting now, or at the
                // moment the countdown makes them solving (StageMeetingRemoval - never left to their page)
                $this->stageMeetingRemoval->clockMoved($round);
            }
        } catch (\Throwable $exception) {
            // Never fails the write nor the push - the cached clock turns over by itself (ROUND_HASH_TTL_SECONDS)
            $this->logger->warning('Could not tell the online heartbeats about a round stopwatch change', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }
    }
}
