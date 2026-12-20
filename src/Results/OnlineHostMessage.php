<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\OnlineMessageKind;

/**
 * A puzzler's message to the hosts as the control room lists it (GetOnlineHostMessages, venue-parts.md §2): `name` is the
 * organiser's name of the participant (as typed in the event - never the player's profile, its code or id), `seconds`
 * the round's time at the claimed moment (null without a moment or a start before it), `late` = it arrived more than
 * OnlineLateReport's 15 s after its moment. "Use this time" leads to the review of `reviewParticipantId` when the entry
 * has a Finished tap (`hasFinish`), else to the results desk's editor of `deskRef`.
 */
final readonly class OnlineHostMessage
{
    public function __construct(
        public string $id,
        public OnlineMessageKind $kind,
        public null|string $text,
        public string $name,
        public null|int $claimedMs,
        public null|int $seconds,
        public DateTimeImmutable $receivedAt,
        public bool $late,
        public bool $read,
        public bool $handled,
        public bool $hasFinish,
        public null|string $reviewParticipantId,
        public null|string $deskRef,
    ) {
    }

    /**
     * "Use this time" has somewhere to go: a time, and an entry in the round
     */
    public function canUseTime(): bool
    {
        return $this->seconds !== null && $this->claimedMs !== null && ($this->hasFinish ? $this->reviewParticipantId !== null : $this->deskRef !== null);
    }

    public function claimedAt(): null|DateTimeImmutable
    {
        if ($this->claimedMs === null) {
            return null;
        }

        return DateTimeImmutable::createFromFormat('U', (string) intdiv($this->claimedMs, 1000)) ?: null;
    }
}
