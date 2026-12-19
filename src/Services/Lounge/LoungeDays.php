<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Query\GetRoundsWithOnlineTiming;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Finds the lounge of an event day (LoungeDay): by one of its rounds (a personal link's), by its scope (a host's form),
 * or every day of the event (the moderation page's choice). A round's day is its hall's (LiveVideoScope::day()).
 * The end of a round = its clock's end once started (End now counts), else the planned start + limit.
 */
final readonly class LoungeDays
{
    public function __construct(
        private GetRoundsWithOnlineTiming $getRoundsWithOnlineTiming,
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineLoungeRepository $onlineLoungeRepository,
        private ClockInterface $clock,
    ) {
    }

    public function ofRound(CompetitionRound $round): null|LoungeDay
    {
        return $this->ofScope($round->competition->id->toString(), LiveVideoScope::hall($round)->value);
    }

    public function ofScope(string $competitionId, string $scope): null|LoungeDay
    {
        return $this->allOf($competitionId)[strtolower($scope)] ?? null;
    }

    /**
     * Every lounge day of the event, by scope, the earliest first
     *
     * @return array<string, LoungeDay>
     */
    public function allOf(string $competitionId): array
    {
        $byScope = [];
        $eventRoundIds = [];

        foreach ($this->getRoundsWithOnlineTiming->ofCompetition($competitionId) as $roundId) {
            try {
                $round = $this->competitionRoundRepository->get($roundId);
            } catch (CompetitionRoundNotFound) {
                continue;
            }

            $byScope[LiveVideoScope::hall($round)->value][] = $round;
            $eventRoundIds[] = strtolower($round->id->toString());
        }

        $now = $this->clock->now();
        $days = [];

        foreach ($byScope as $scope => $rounds) {
            usort($rounds, static fn (CompetitionRound $a, CompetitionRound $b): int => $a->startsAt <=> $b->startsAt);
            $opensAt = null;
            $lastEndsAt = null;

            foreach ($rounds as $round) {
                [$startsAt, $endsAt] = self::spanOf($round, $now);
                $opensAt = $opensAt === null || $startsAt < $opensAt ? $startsAt : $opensAt;
                $lastEndsAt = $lastEndsAt === null || $endsAt > $lastEndsAt ? $endsAt : $lastEndsAt;
            }

            $days[$scope] = new LoungeDay(
                scope: $scope,
                competitionId: strtolower($competitionId),
                rounds: $rounds,
                opensAt: $opensAt,
                lastEndsAt: $lastEndsAt,
                lounge: $this->onlineLoungeRepository->ofScope($scope),
                eventRoundIds: $eventRoundIds,
            );
        }

        uasort($days, static fn (LoungeDay $a, LoungeDay $b): int => $a->opensAt <=> $b->opensAt);

        return $days;
    }

    /**
     * When a round of the day began and ended for the lounge: its clock's start and end when it ran (a late start moves
     * both); a round without a time limit ends when its clock is stopped and, while it runs, is going on now - never
     * before its own start (a round started hours late keeps the lounge open while it runs and 2 h after); a round not
     * started yet counts with its planned start and limit.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    private static function spanOf(CompetitionRound $round, DateTimeImmutable $now): array
    {
        $clock = RoundClock::fromRound($round, $now);

        if ($clock->startedAtMs === null) {
            return [$round->startsAt, $round->startsAt->modify('+' . ($round->minutesLimit ?? 0) . ' minutes')];
        }

        $startsAt = self::moment($clock->startedAtMs);

        if ($round->minutesLimit === null) {
            $endsAt = $clock->stoppedAtMs !== null ? self::moment($clock->stoppedAtMs) : $now;

            return [$startsAt, max($startsAt, $endsAt)];
        }

        return [$startsAt, max($startsAt, self::moment($clock->endsAtMs ?? $clock->startedAtMs))];
    }

    private static function moment(int $milliseconds): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . intdiv($milliseconds, 1000));
    }
}
