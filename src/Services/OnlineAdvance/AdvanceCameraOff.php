<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Somebody came under AdvanceCamera's rule while their camera is on (docs/features/online-competitions/venue-parts.md §7 "The
 * camera"): it is switched off for good, as by their own tap - the rule alone only hides it, and it would show again by itself
 * when the round has ended. Off the air in a studio, too.
 *
 * The one call for every way there:
 * - into a pair or team with a recording, by a host, a link, an invitation or the venue's door - SignalOnlineEventPeopleChanged
 *   calls it for every change of an event's people, so a new way in has to send that signal and nothing else;
 * - an ended round that has not ended any more: its stopwatch (RoundStopwatchLiveUpdates), its start or time limit saved anew
 *   (the same signal).
 *
 * Safe to call at any time: whoever the rule does not keep off is left alone, and nobody is told when nobody has a camera on.
 */
final readonly class AdvanceCameraOff
{
    public function __construct(
        private GetEventsOfAdvanceRun $getEventsOfAdvanceRun,
        private AdvanceCamera $advanceCamera,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function inEvent(string $competitionId): void
    {
        $runs = [];

        foreach ($this->getEventsOfAdvanceRun->peopleSeenOfEvent($competitionId) as $person) {
            if (!isset($runs[$person['run_id']]) && $this->advanceCamera->staysOffNowFor($person['participant_id']) !== null) {
                $runs[$person['run_id']] = true;
            }
        }

        foreach (array_keys($runs) as $runId) {
            $this->messageBus->dispatch(new SignalAdvanceRunMoved($runId, cameraGoes: true), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
