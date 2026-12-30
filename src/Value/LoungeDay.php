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
 * `eventRounds` is every online round of the event, whatever the day: whose topics the open pages follow (LoungeSignal), and
 * where somebody of this lounge may be solving now (LoungeAccess::solvingRoundsOf() - a round after midnight is another
 * day's).
 * `extraMinutes` (round id, lowercase => minutes) is the extra time after the limit of the event's rounds that have it
 * (extra-time.md): who keeps going in it is still solving - clockOf() is every clock of the lounge's rules.
 * `withoutBoxPicture` (round ids, lowercase) are the event's rounds without the box picture (Unboxed, the round or one of its
 * puzzles): nobody's table of such a round is shown before it is over (LoungeAccess::roundsKeepingCameras()).
 * `scope` is the day's hall (LiveVideoScope::hall()): the voices, hands, chat and switches of the lounge are all keyed by it.
 */
final readonly class LoungeDay
{
    public const string CLOSES_AFTER = '+2 hours';
    public const string KEPT_OPEN_UNTIL = '+6 hours';

    /**
     * @param non-empty-list<CompetitionRound> $rounds the day's online rounds, by start
     * @param list<CompetitionRound> $eventRounds
     * @param array<string, int> $extraMinutes
     * @param list<string> $withoutBoxPicture
     */
    public function __construct(
        public string $scope,
        public string $competitionId,
        public array $rounds,
        public DateTimeImmutable $opensAt,
        public DateTimeImmutable $lastEndsAt,
        public null|OnlineLounge $lounge,
        public array $eventRounds = [],
        public array $extraMinutes = [],
        public LoungeOpens $opens = LoungeOpens::FirstStart,
        public array $withoutBoxPicture = [],
    ) {
    }

    /**
     * The same day by another choice of the event (ChangeLoungeOpensHandler: before it is stored)
     */
    public function opening(LoungeOpens $opens): self
    {
        return new self($this->scope, $this->competitionId, $this->rounds, $this->opensAt, $this->lastEndsAt, $this->lounge, $this->eventRounds, $this->extraMinutes, $opens, $this->withoutBoxPicture);
    }

    /**
     * The round's clock with its extra time (extra-time.md): ended stays the limit, `isInExtraTime()` while it runs
     */
    public function clockOf(CompetitionRound $round, DateTimeImmutable $now): RoundClock
    {
        return RoundClock::fromRound($round, $now, $this->extraMinutes[strtolower($round->id->toString())] ?? null);
    }

    public function firstRound(): CompetitionRound
    {
        return $this->rounds[0];
    }

    /**
     * The round a host's page of the whole day is about: the one running, else the last started, else the first
     */
    public function roundNow(DateTimeImmutable $now): CompetitionRound
    {
        $started = null;

        foreach ($this->rounds as $round) {
            $clock = $this->clockOf($round, $now);

            if ($clock->status === RoundClock::RUNNING || $clock->isInExtraTime()) {
                return $round;
            }

            if ($clock->startedAtMs !== null) {
                $started = $round;
            }
        }

        return $started ?? $this->firstRound();
    }

    /**
     * The round whose clock a host's page shows with its start: the one running (its extra time too), else the next one to
     * start, else the last - once a round is over the next one waits for its host.
     */
    public function roundToStart(DateTimeImmutable $now): CompetitionRound
    {
        $next = null;

        foreach ($this->rounds as $round) {
            $clock = $this->clockOf($round, $now);

            if ($clock->status === RoundClock::RUNNING || $clock->isInExtraTime()) {
                return $round;
            }

            if ($clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED) {
                $next ??= $round;
            }
        }

        return $next ?? $this->rounds[count($this->rounds) - 1];
    }

    /**
     * @return list<string>
     */
    public function roundIds(): array
    {
        return array_map(static fn (CompetitionRound $round): string => strtolower($round->id->toString()), $this->rounds);
    }

    /**
     * @return list<string>
     */
    public function eventRoundIds(): array
    {
        return array_map(static fn (CompetitionRound $round): string => strtolower($round->id->toString()), $this->eventRounds);
    }

    /**
     * The scopes of every lounge day of the event, this one's too
     *
     * @return list<string>
     */
    public function eventScopes(): array
    {
        return array_values(array_unique([
            $this->scope,
            ...array_map(static fn (CompetitionRound $round): string => LiveVideoScope::hall($round)->value, $this->eventRounds),
        ]));
    }

    /**
     * What the answers of the day are worked out from, of the stored values only (the moment does not change it): its and the
     * event's rounds with their clocks, the lounge's switches. Part of their key (SharedAnswers) - two requests that read the
     * day differently never share an answer
     */
    public function stateHash(): string
    {
        $now = new DateTimeImmutable('@0');
        $stateOf = static fn (CompetitionRound $round): string => implode(' ', [
            strtolower($round->id->toString()),
            (string) RoundClock::milliseconds($round->startsAt),
            RoundClock::fromRound($round, $now)->stateHash(),
        ]);

        return substr(sha1(json_encode([
            array_map($stateOf, $this->rounds),
            array_map($stateOf, $this->eventRounds),
            $this->lounge === null ? null : [$this->lounge->chat->value, $this->lounge->handsForced, $this->lounge->closedAt !== null, $this->lounge->keptOpen],
            // Only with extra time (extra-time.md) - every other day keeps its hash
            ...($this->extraMinutes === [] ? [] : [$this->extraMinutes]),
            // Only where an event chose another rule - the same
            ...($this->opens === LoungeOpens::FirstStart ? [] : [$this->opens->value]),
            // Only with such a round - the same
            ...($this->withoutBoxPicture === [] ? [] : [['withoutBoxPicture' => $this->withoutBoxPicture]]),
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }

    public function closesAt(): DateTimeImmutable
    {
        return $this->lastEndsAt->modify($this->lounge?->keptOpen === true ? self::KEPT_OPEN_UNTIL : self::CLOSES_AFTER);
    }

    /**
     * From the first round that really started - a late start keeps it closed past the planned one, a start taken back (Reset)
     * closes it again. Whom an open lounge lets in: LoungeAccess.
     */
    public function isOpenAt(DateTimeImmutable $now): bool
    {
        return $this->lounge?->closedAt === null && $this->opens !== LoungeOpens::Nobody && $this->hasStartedAt($now) && $now < $this->closesAt();
    }

    public function hasStartedAt(DateTimeImmutable $now): bool
    {
        return array_any($this->rounds, static fn (CompetitionRound $round): bool => RoundStopwatchStatus::hasStarted($round->stopwatchStatus, $round->stopwatchStartedAt, $now));
    }

    /**
     * Why it is not open, for its hosts - null: it is. `nobody` = the event has none, `kept_closed` = one of them closed it
     * before the day began, `host` = later, `not_started` = no round of the day has started yet, `over` = the day's end.
     *
     * @return null|'nobody'|'kept_closed'|'host'|'not_started'|'over'
     */
    public function closedBecause(DateTimeImmutable $now): null|string
    {
        return match (true) {
            $this->isOpenAt($now) => null,
            $this->opens === LoungeOpens::Nobody => 'nobody',
            $this->wasClosedBeforehand() && $now < $this->closesAt() => 'kept_closed',
            $this->lounge?->closedAt !== null => 'host',
            $this->hasStartedAt($now) === false => 'not_started',
            default => 'over',
        };
    }

    /**
     * The hours of the day - from its first start, planned while nothing started ($opensAt), until its end: whether or not
     * anybody is let into the lounge
     */
    public function isUnderWayAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->opensAt && $now < $this->closesAt();
    }

    /**
     * Closed by a host before any round of the day had begun: a lounge they did not want at all - closed later, it was the
     * end of that evening. "Duplicate" takes only the first along (OnlineLounge::copyTo()).
     */
    public function wasClosedBeforehand(): bool
    {
        $closedAt = $this->lounge?->closedAt;

        return $closedAt !== null && array_all($this->rounds, static function (CompetitionRound $round) use ($closedAt): bool {
            $startedAt = $round->stopwatchOriginalStartAt();

            return $startedAt === null || $startedAt > $closedAt;
        });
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
