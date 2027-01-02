<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeInterface;

/**
 * What the people of a stopwatch have to do with its clock
 */
enum StopwatchKind: string
{
    // One clock on one phone, the people are names for the result
    case Own = 'own';
    // The same start, and everybody stops their own clock
    case Each = 'each';
    // One clock on several phones. Nobody chooses it: one phone's becomes it when the first other person joins (Stopwatch::becomesTogether())
    case Together = 'together';

    public const int HOURS_TO_JOIN = 12;

    /**
     * Do the people of the list share one result? The one question before anything that is true of a pair or team only: who the
     * save form opens with, and that no solo time is shown to beat. Where everybody has a time of their own the list is no group
     */
    public function isOneResult(): bool
    {
        return $this !== self::Each;
    }

    /**
     * Time for every phone to hear of the start: "Get ready", then 3, 2, 1
     */
    public function countdownSeconds(): int
    {
        return $this === self::Each ? 4 : 0;
    }

    /**
     * What was chosen in the window of the people: "Together" is one thing there, on one phone or on several
     */
    public function asChosen(): self
    {
        return $this === self::Together ? self::Own : $this;
    }

    /**
     * With a clock for each also after the owner saved their time: that ends only their own clock. With one clock until its result is
     * saved, on another day too. StopwatchJoinRules asks the same in SQL
     */
    public function canBeJoined(StopwatchStatus $status, null|DateTimeInterface $startedAt, DateTimeInterface $now): bool
    {
        if ($this !== self::Each) {
            return $status !== StopwatchStatus::Finished;
        }

        return $status === StopwatchStatus::NotStarted
            || ($startedAt !== null && $now->getTimestamp() - $startedAt->getTimestamp() < self::HOURS_TO_JOIN * 3600);
    }
}
