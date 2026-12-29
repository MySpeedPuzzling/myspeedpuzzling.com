<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetLoungeModeration;
use SpeedPuzzling\Web\Query\GetOnlineHostMessages;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Everything the moderation page shows of one lounge day (venue-parts.md §4 "Moderation"), by the organiser's names
 * (OnlinePeople::forOrganiser() - the hosts see everybody, as in the control room): the day picked (`?day=` a scope of
 * the event, else the open one, else the next, else the last), its round for the messages box (`?round=`, else the one
 * running, else the last started, else the first), the switches, hands in line, open microphones, cameras shown and stopped
 * (the section only where a round of the day has video), reports, the chat,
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
        private OnlineRoundRepository $onlineRoundRepository,
        private LiveVideoSettings $liveVideoSettings,
        private ClockInterface $clock,
        private LoungeTables $loungeTables,
    ) {
    }

    /**
     * @return null|array<string, mixed> null: the event has no online round
     */
    public function of(string $competitionId, null|string $scope, null|string $roundId, null|string $hostPlayerId = null): null|array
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
        $stoppedCameras = $this->loungeVenue->stoppedCameras($day->scope);
        // F3: the table this host visits (one at a time) - its chat is shown with the tables
        $visiting = $hostPlayerId === null ? null : $this->visitedBy($day, $hostPlayerId);

        return [
            'days' => $days,
            'day' => $day,
            'round' => $round,
            'venue' => $venue,
            // What a host reads beside "Close the lounge" while nobody gets in (LoungeDay::closedBecause())
            'closedBecause' => $day->closedBecause($this->clock->now()),
            // Cameras a host stopped (F2) - Allow camera
            'stoppedCameras' => $stoppedCameras,
            // The Cameras section only where a camera can be (a round of the day with video), or one is there anyway
            'showsCameras' => $venue['cameras'] !== [] || $stoppedCameras !== [] || $this->hasVideo($day),
            // "Listen to the lounge": the hall's keys are made for the day's first round (online_video_token)
            'canListen' => $this->liveVideoSettings->isAvailable() && $this->roundHasVideo($day->firstRound()),
            'names' => $names,
            'people' => $dayPeople,
            'reports' => $this->getLoungeModeration->openReports($day->scope),
            'chat' => $this->getLoungeModeration->chat($day->scope),
            'log' => $this->getLoungeModeration->log($day->scope),
            // F3: the open tables (the venue's list, unfiltered: hosts see everybody), the visited one and its chat
            // `closing`: its 30 s countdown stands now - every table has a close time (the lounge's end at the latest)
            // and a countdown planned before it; the walk of 2026-12-20 showed "closing" on a table nobody called back
            'tables' => array_map(
                static fn (array $table): array => [
                    ...$table,
                    'closing' => $table['countdownFromMs'] !== null && $table['countdownFromMs'] <= $venue['builtAtMs'],
                ],
                $venue['tables'],
            ),
            'visiting' => $visiting,
            'tableChat' => $visiting === null ? [] : $this->getLoungeModeration->chat('table:' . $visiting),
            'messages' => $this->getOnlineHostMessages->ofRound($round->id->toString(), RoundClock::fromRound($round, $this->clock->now())->startedAtMs),
            'waiting' => array_map(
                static fn (CompetitionRound $dayRound): array => ['round' => $dayRound, 'toConfirm' => $waiting[strtolower($dayRound->id->toString())]['toConfirm'] ?? 0],
                $day->rounds,
            ),
        ];
    }

    /**
     * Whether a round of the day has a hall - without it nobody's camera can be in the lounge (a camera round with live
     * video off: `not_in_room`), so the page leaves the Cameras section out
     */
    private function hasVideo(LoungeDay $day): bool
    {
        foreach ($day->rounds as $dayRound) {
            if ($this->roundHasVideo($dayRound)) {
                return true;
            }
        }

        return false;
    }

    private function visitedBy(LoungeDay $day, string $hostPlayerId): null|string
    {
        foreach ($this->loungeTables->of($day) as $open) {
            foreach ($open['visits'] as $seat) {
                if ($seat->host !== null && $seat->host->id->toString() === strtolower($hostPlayerId)) {
                    return $open['table']->id->toString();
                }
            }
        }

        return null;
    }

    /**
     * A hall for its people: puzzle cameras, or a simple timer's talking cameras (OnlineRound::hasHall(), venue-parts.md
     * §3 "As built: A4") - the Lounge's cameras, listening and "Ask to the stage" are there on both
     */
    private function roundHasVideo(CompetitionRound $round): bool
    {
        return $this->onlineRoundRepository->ofRound($round->id->toString())?->hasHall() === true;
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
            if ($day->isUnderWayAt($now)) {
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
        foreach ($day->rounds as $round) {
            if ($roundId !== null && strtolower($round->id->toString()) === strtolower($roundId)) {
                return $round;
            }
        }

        return $day->roundNow($this->clock->now());
    }
}
