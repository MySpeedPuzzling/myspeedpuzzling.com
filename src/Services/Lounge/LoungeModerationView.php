<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetLoungeModeration;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Everything the moderation page shows of one lounge day (venue-parts.md §4 "Moderation"), by the organiser's names
 * (OnlinePeople::forOrganiser() - the hosts see everybody, as in the control room): the day picked (`?day=` a scope of
 * the event, else the open one, else the next, else the last), its round for the messages box (`?round=`, else the one
 * running, else the last started, else the first), the switches, hands in line, open microphones, cameras shown and stopped, reports, the chat,
 * the people of the day and the log.
 */
final readonly class LoungeModerationView
{
    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeVenue $loungeVenue,
        private OnlinePeople $onlinePeople,
        private GetLoungeModeration $getLoungeModeration,
        private GetOnlineHostMessages $getOnlineHostMessages,
        private GetOnlineRoundsWaiting $getOnlineRoundsWaiting,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|array<string, mixed> null: the event has no online round
     */
    public function of(string $competitionId, null|string $scope, null|string $roundId): null|array
    {
        $days = $this->loungeDays->allOf($competitionId);

        if ($days === []) {
            return null;
        }

        $day = $this->pickDay($days, $scope);
        $round = $this->pickRound($day, $roundId);
        $venue = $this->loungeVenue->compute($day);
        $names = [];

        foreach ($this->onlinePeople->forOrganiser($round)['people'] as $person) {
            $names[$person['id']] = $person['name'];
        }

        $dayPeople = $names;
        asort($dayPeople, SORT_NATURAL | SORT_FLAG_CASE);
        $waiting = $this->getOnlineRoundsWaiting->ofCompetition($competitionId);

        return [
            'days' => $days,
            'day' => $day,
            'round' => $round,
            'venue' => $venue,
            // Cameras a host stopped (F2) - Allow camera
            'stoppedCameras' => $this->loungeVenue->stoppedCameras($day->scope),
            'names' => $names,
            'people' => $dayPeople,
            'reports' => $this->getLoungeModeration->openReports($day->scope),
            'chat' => $this->getLoungeModeration->chat($day->scope),
            'log' => $this->getLoungeModeration->log($day->scope),
            'messages' => $this->getOnlineHostMessages->ofRound($round->id->toString(), RoundClock::fromRound($round, $this->clock->now())->startedAtMs),
            'waiting' => array_map(
                static fn (CompetitionRound $dayRound): array => ['round' => $dayRound, 'toConfirm' => $waiting[strtolower($dayRound->id->toString())]['toConfirm'] ?? 0],
                $day->rounds,
            ),
        ];
    }

    /**
     * @param non-empty-array<string, LoungeDay> $days
     */
    private function pickDay(array $days, null|string $scope): LoungeDay
    {
        if ($scope !== null && isset($days[strtolower($scope)])) {
            return $days[strtolower($scope)];
        }

        $now = $this->clock->now();

        foreach ($days as $day) {
            if ($day->isOpenAt($now)) {
                return $day;
            }
        }

        foreach ($days as $day) {
            if ($day->opensAt > $now) {
                return $day;
            }
        }

        return $days[array_key_last($days)];
    }

    private function pickRound(LoungeDay $day, null|string $roundId): CompetitionRound
    {
        $now = $this->clock->now();
        $started = null;

        foreach ($day->rounds as $round) {
            if ($roundId !== null && strtolower($round->id->toString()) === strtolower($roundId)) {
                return $round;
            }
        }

        foreach ($day->rounds as $round) {
            $clock = RoundClock::fromRound($round, $now);

            if ($clock->status === RoundClock::RUNNING) {
                return $round;
            }

            if ($clock->startedAtMs !== null) {
                $started = $round;
            }
        }

        return $started ?? $day->firstRound();
    }
}
