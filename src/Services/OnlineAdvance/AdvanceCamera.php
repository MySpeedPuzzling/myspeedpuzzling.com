<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Clock\ClockInterface;

/**
 * The one rule about the camera of somebody who solves a round in advance (docs/features/online-competitions/
 * venue-parts.md §7 "The camera"): from "Show my code" until that round has ended by its clock **nobody but the hosts sees
 * it** - in no lounge, on no strip, no Puzzle wall, no studio and no stage. It hangs on that person alone, never on who
 * looks, so two viewers have nothing to compare. Every place that lists cameras asks here - and shows the person as it shows
 * anybody whose camera is off: a list they are missing from would say what nobody is to know.
 *
 * The rule is one of reading. A camera that is on when somebody comes under it is switched off for good by AdvanceCameraOff,
 * so it never comes back by itself.
 *
 * - a code nobody used counts for as long as it can be used (half an hour), then nothing is on their table;
 * - sent, accepted, refused and left behind count alike - the puzzle was on it;
 * - the same account's runs in other events count too; one of a round that never ran there only until a week after its plan;
 * - dropped, or made official by a host's hand: nothing to wait for.
 *
 * The hosts' evidence camera in a live round is no part of it.
 *
 * @phpstan-import-type OnlineAheadRow from GetOnlinePeople
 * @phpstan-import-type OnlinePersonRow from GetOnlinePeople
 */
final readonly class AdvanceCamera
{
    private const int NEVER_RAN_ELSEWHERE_SECONDS = 7 * 24 * 3600;

    public function __construct(
        private GetOnlinePeople $getOnlinePeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The round until whose end the camera of the directory's person stays off - null: nothing keeps it off
     *
     * @param OnlinePersonRow $person
     */
    public function staysOffFor(array $person): null|string
    {
        return $this->roundOf($person['ahead']);
    }

    /**
     * The same as the database has it now - for a write
     */
    public function staysOffNowFor(string $participantId): null|string
    {
        return $this->roundOf($this->getOnlinePeople->aheadOf($participantId));
    }

    /**
     * @param list<OnlineAheadRow> $ahead
     */
    private function roundOf(array $ahead): null|string
    {
        $now = $this->clock->now();

        foreach ($ahead as $run) {
            if ($this->holds($run, $now)) {
                return $run['event'] === null ? $run['name'] : $run['event'] . ' – ' . $run['name'];
            }
        }

        return null;
    }

    /**
     * @param OnlineAheadRow $run
     */
    private function holds(array $run, DateTimeImmutable $now): bool
    {
        if ($run['status'] === OnlineAdvanceRunStatus::Prepared->value && $run['code_made_at'] + OnlineAdvanceRun::CODE_VALID_SECONDS <= $now->getTimestamp()) {
            return false;
        }

        $clock = RoundClock::fromStopwatch($run['stopwatch'], self::moment($run['stopwatch_started_at']), self::moment($run['stopwatch_stopped_at']), $run['minutes'] ?? 0, $now);

        if ($clock->status === RoundClock::ENDED) {
            return false;
        }

        return $run['event'] === null
            || $clock->status !== RoundClock::WAITING
            || $run['planned_at'] === null
            || $run['planned_at'] + self::NEVER_RAN_ELSEWHERE_SECONDS > $now->getTimestamp();
    }

    private static function moment(null|int $seconds): null|DateTimeImmutable
    {
        return $seconds === null ? null : new DateTimeImmutable('@' . $seconds);
    }
}
