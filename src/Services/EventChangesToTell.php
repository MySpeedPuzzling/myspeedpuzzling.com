<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\EventComparison;
use SpeedPuzzling\Web\Results\EventOfPersonNow;
use SpeedPuzzling\Web\Results\RoundOfPersonNow;
use SpeedPuzzling\Web\Value\EventAsKnown;
use SpeedPuzzling\Web\Value\EventChange;
use SpeedPuzzling\Web\Value\EventChangeKind;
use SpeedPuzzling\Web\Value\RoundAsKnown;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * What of an event is news for somebody going to it (docs/features/event-changed.md "What is news"). Everything else they
 * are taken to know from now on without a word. Something that is not known any more changes nothing: what they knew stays,
 * and is compared again once it is known.
 */
final readonly class EventChangesToTell
{
    /** Travel, a day off and somebody for the children are arranged by then; earlier organisers still draft */
    public const string NEAR = '+30 days';

    /** Nobody learns their table weeks ahead, and organisers seat people anew until the day: from the reminder of the day before on */
    public const string TABLE_IS_NEAR = '+36 hours';

    /** A start moved by less is no reason to buzz a phone */
    public const int MOVED_BY_MINUTES = 5;

    public static function compare(EventOfPersonNow $event, EventAsKnown $known, DateTimeImmutable $at): EventComparison
    {
        $now = $event->now;

        // Moved online or out of it: another event than the one they knew, in another clock
        if ($known->isOnline !== $now->isOnline) {
            return self::nothingNew($now);
        }

        $changes = [];
        $said = [];
        $soonest = [];
        $meanwhile = [];
        $afterwards = [];

        foreach ($event->rounds as $id => $round) {
            $before = $known->rounds[$id] ?? $round->now;
            $after = self::stillKnown($before, $round->now);
            $isAhead = self::isAhead($round, $event->zone, $at);
            $told = $after;

            if (self::startIsNews($before, $round, $event->zone, $at) && $isAhead) {
                $changes[] = new EventChange(EventChangeKind::Start, $id, onAnotherDay: $before->day !== $after->day);
                $said[] = [$id, $after->day, $after->time];
                $told = new RoundAsKnown($before->day, $before->time, $told->table);
                $soonest[] = $before->startsAt($event->zone);
                $soonest[] = $after->startsAt($event->zone);
            }

            if ($isAhead && $before->table !== null && $after->table !== $before->table && $round->justReminded === false && $after->startsAt($event->zone) <= $at->modify(self::TABLE_IS_NEAR)) {
                $changes[] = new EventChange(EventChangeKind::Table, $id);
                $said[] = [$id, $after->table];
                $told = new RoundAsKnown($told->day, $told->time, $before->table);
                $soonest[] = $after->startsAt($event->zone);
            }

            $meanwhile[$id] = $told;
            $afterwards[$id] = $after;
        }

        $day = $now->day !== null || $now->rounds !== [] ? $now->day : $known->day;
        $dayTold = $day;
        $today = $at->setTimezone($event->zone)->format('Y-m-d');

        if ($known->day !== null && $day !== null && $day !== $known->day && $day >= $today && self::isNear(self::startOf($known->day, $event->zone), $at, self::startOf($day, $event->zone))) {
            $changes[] = new EventChange(EventChangeKind::Day);
            $said[] = $day;
            $dayTold = $known->day;
            $soonest[] = self::startOf($known->day, $event->zone);
            $soonest[] = self::startOf($day, $event->zone);
        }

        $place = self::moreExactPlace($known->place, $now->place);
        $placeTold = $place;
        $next = self::nextOf($event, $at);

        if ($known->place !== null && $place !== null && $next !== null && $next <= $at->modify(self::NEAR) && self::isAnotherPlace($known->place, $place)) {
            $changes[] = new EventChange(EventChangeKind::Place);
            $said[] = $place;
            $placeTold = $known->place;
            $soonest[] = $next;
        }

        // What has begun is no reason to hurry
        $soonest = array_filter($soonest, static fn (null|DateTimeImmutable $moment): bool => $moment !== null && $moment > $at);

        return new EventComparison(
            changes: $changes,
            meanwhile: new EventAsKnown($now->isOnline, $dayTold, $placeTold, $meanwhile),
            afterwards: new EventAsKnown($now->isOnline, $day, $place, $afterwards),
            fingerprint: md5(json_encode($said, JSON_THROW_ON_ERROR)),
            soonest: $soonest === [] ? null : min($soonest),
        );
    }

    private static function nothingNew(EventAsKnown $now): EventComparison
    {
        return new EventComparison([], $now, $now, '', null);
    }

    private static function stillKnown(RoundAsKnown $before, RoundAsKnown $now): RoundAsKnown
    {
        return new RoundAsKnown(
            day: $now->day ?? $before->day,
            // The time of another day is not the time of this one
            time: $now->time ?? ($now->day === null || $now->day === $before->day ? $before->time : null),
            table: $now->table ?? $before->table,
        );
    }

    private static function startIsNews(RoundAsKnown $before, RoundOfPersonNow $round, DateTimeZone $zone, DateTimeImmutable $at): bool
    {
        $now = $round->now;

        if ($round->justReminded || $before->day === null || $now->day === null) {
            return false;
        }

        $was = $before->startsAt($zone);
        $is = $now->startsAt($zone);

        if ($was === null || $is === null || self::isNear($was, $at, $is) === false) {
            return false;
        }

        if ($before->day !== $now->day) {
            return true;
        }

        return $before->time !== null && $now->time !== null && abs($was->getTimestamp() - $is->getTimestamp()) >= self::MOVED_BY_MINUTES * 60;
    }

    /**
     * Put off by months it was near as well
     */
    private static function isNear(DateTimeImmutable $was, DateTimeImmutable $at, DateTimeImmutable $is): bool
    {
        $near = $at->modify(self::NEAR);

        return $is <= $near || ($was <= $near && $was > $at);
    }

    private static function isAhead(RoundOfPersonNow $round, DateTimeZone $zone, DateTimeImmutable $at): bool
    {
        $startsAt = $round->now->startsAt($zone);

        return $round->clockIsSet === false && $startsAt !== null && $startsAt > $at;
    }

    /**
     * "Hall 3, Brno" for "Brno", or the other way round, is the same place written more or less exactly
     */
    private static function isAnotherPlace(string $before, string $now): bool
    {
        $before = SearchText::fold($before);
        $now = SearchText::fold($now);

        return !str_contains($now, $before) && !str_contains($before, $now);
    }

    private static function moreExactPlace(null|string $before, null|string $now): null|string
    {
        if ($before === null || $now === null) {
            return $now ?? $before;
        }

        return str_contains(SearchText::fold($before), SearchText::fold($now)) ? $before : $now;
    }

    /**
     * The next thing of the event for them: the next of their rounds, the day of the event when they are in none
     */
    private static function nextOf(EventOfPersonNow $event, DateTimeImmutable $at): null|DateTimeImmutable
    {
        foreach ($event->rounds as $round) {
            if (self::isAhead($round, $event->zone, $at)) {
                return $round->now->startsAt($event->zone);
            }
        }

        $day = $event->now->day;

        return $day !== null && $day >= $at->setTimezone($event->zone)->format('Y-m-d') ? self::startOf($day, $event->zone) : null;
    }

    private static function startOf(string $day, DateTimeZone $zone): DateTimeImmutable
    {
        return new DateTimeImmutable($day, $zone);
    }
}
