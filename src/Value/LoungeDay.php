<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineLounge;

/**
 * The lounge of one event day (docs/features/online-competitions/venue-parts.md §4 "Who gets in"): the day's online
 * rounds (by start) and when it is open - from the first round's start until CLOSES_AFTER past the last round's end;
 * a host may close it sooner, or keep it open (reopened) until the venue's window ends, KEPT_OPEN_UNTIL past it.
 * `eventRoundIds` is every online round of the event, whatever the day - whose topics the open pages follow (LoungeSignal).
 * `scope` is the day's hall (LiveVideoScope::hall()): the voices, hands, chat and switches of the lounge are all keyed by it.
 */
final readonly class LoungeDay
{
    public const string CLOSES_AFTER = '+2 hours';
    public const string KEPT_OPEN_UNTIL = '+6 hours';

    /**
     * @param non-empty-list<CompetitionRound> $rounds the day's online rounds, by start
     * @param list<string> $eventRoundIds
     */
    public function __construct(
        public string $scope,
        public string $competitionId,
        public array $rounds,
        public DateTimeImmutable $opensAt,
        public DateTimeImmutable $lastEndsAt,
        public null|OnlineLounge $lounge,
        public array $eventRoundIds = [],
    ) {
    }

    public function firstRound(): CompetitionRound
    {
        return $this->rounds[0];
    }

    /**
     * @return list<string>
     */
    public function roundIds(): array
    {
        return array_map(static fn (CompetitionRound $round): string => strtolower($round->id->toString()), $this->rounds);
    }

    public function closesAt(): DateTimeImmutable
    {
        return $this->lastEndsAt->modify($this->lounge?->keptOpen === true ? self::KEPT_OPEN_UNTIL : self::CLOSES_AFTER);
    }

    public function isOpenAt(DateTimeImmutable $now): bool
    {
        return $this->lounge?->closedAt === null && $now >= $this->opensAt && $now < $this->closesAt();
    }

    public function chat(): OnlineLoungeChat
    {
        return $this->lounge === null ? OnlineLoungeChat::Open : $this->lounge->chat;
    }

    public function handsForced(): bool
    {
        return $this->lounge?->handsForced === true;
    }
}
