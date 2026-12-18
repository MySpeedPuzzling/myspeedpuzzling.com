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

        foreach ($this->getRoundsWithOnlineTiming->ofCompetition($competitionId) as $roundId) {
            try {
                $round = $this->competitionRoundRepository->get($roundId);
            } catch (CompetitionRoundNotFound) {
                continue;
            }

            $byScope[LiveVideoScope::hall($round)->value][] = $round;
        }

        $now = $this->clock->now();
        $days = [];

        foreach ($byScope as $scope => $rounds) {
            usort($rounds, static fn (CompetitionRound $a, CompetitionRound $b): int => $a->startsAt <=> $b->startsAt);
            $opensAt = null;
            $lastEndsAt = null;

            foreach ($rounds as $round) {
                $clock = RoundClock::fromRound($round, $now);
                $startsAt = $clock->startedAtMs !== null ? self::moment($clock->startedAtMs) : $round->startsAt;
                $endsAt = $clock->endsAtMs !== null ? self::moment($clock->endsAtMs) : $round->startsAt->modify('+' . ($round->minutesLimit ?? 0) . ' minutes');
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
            );
        }

        uasort($days, static fn (LoungeDay $a, LoungeDay $b): int => $a->opensAt <=> $b->opensAt);

        return $days;
    }

    private static function moment(int $milliseconds): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . intdiv($milliseconds, 1000));
    }
}
