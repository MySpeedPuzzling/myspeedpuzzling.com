<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Query\GetEventGetReadyFacts;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\EventGetReadyChecklist;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

/**
 * The round whose control room "Control room" of an event leads to - one choice for every place that names it once for the
 * whole event: the Overview's card (OnlineEventHostCards), "On the day" on More and the event's ⋯ menu. Only rounds that
 * use online timing, and only for a viewer who may open the control room (OnlineRoundTools: ONLINE_ROUNDS_MANAGE, what
 * OnlineControlRoomController asks).
 */
readonly final class OnlineRoundToRun
{
    public function __construct(
        private OnlineRoundTools $onlineRoundTools,
        private EventRounds $eventRounds,
        private GetEventGetReadyFacts $getEventGetReadyFacts,
    ) {
    }

    /**
     * For a page that has not read the event's rounds: null = no round with online timing the viewer may run, or the event
     * is over and nothing waits. The caller asks for online events only. Without online timing it costs the rounds' own
     * statements and OnlineRoundTools' one, else two more for whether the event is over.
     */
    public function ofEvent(string $competitionId): null|EventRound
    {
        $rounds = $this->eventRounds->of($competitionId);

        if ($this->withOnlineTiming($rounds) === []) {
            return null;
        }

        return $this->among($rounds, LeagueNightsNow::of($rounds), EventGetReadyChecklist::over($this->getEventGetReadyFacts->of($competitionId, false)));
    }

    /**
     * @param list<EventRound> $rounds every round of the event, by start
     * @param LeagueNightsNow<EventRound> $now
     * @param bool $over the event is over (it has no "Get ready" anymore)
     */
    public function among(array $rounds, LeagueNightsNow $now, bool $over): null|EventRound
    {
        return self::choose($this->withOnlineTiming($rounds), $now->main, $over === false || $now->main !== null);
    }

    /**
     * @param list<EventRound> $rounds
     *
     * @return list<EventRound> those whose control room the viewer may open
     */
    public function withOnlineTiming(array $rounds): array
    {
        return array_values(array_filter($rounds, fn (EventRound $round): bool => $this->onlineRoundTools->forRound($round->round->id) !== null));
    }

    /**
     * Today's, still to come or running, or its results are not all in
     */
    public static function toPlayToday(EventRound $round): bool
    {
        return $round->today && !in_array($round->state, [LeagueNightState::Entered, LeagueNightState::Incomplete, LeagueNightState::Published], true);
    }

    /**
     * Today's round still to be played, else today's whose results wait to be published, else the next one to come, else
     * the one that waits longest (its row has no button of its own then), else today's published one, else ($withPlayed)
     * the last one played
     *
     * @param list<EventRound> $rounds by start
     */
    private static function choose(array $rounds, null|EventRound $main, bool $withPlayed): null|EventRound
    {
        $todayToPublish = $toCome = $todayPublished = $played = null;

        foreach ($rounds as $round) {
            if ($round->today === false) {
                if ($round->toCome) {
                    $toCome ??= $round;
                } else {
                    $played = $round;
                }
            } elseif (self::toPlayToday($round)) {
                return $round;
            } elseif ($round->state === LeagueNightState::Entered) {
                $todayToPublish ??= $round;
            } else {
                $todayPublished = $round;
            }
        }

        $waiting = in_array($main, $rounds, true) ? $main : null;

        return $todayToPublish ?? $toCome ?? $waiting ?? $todayPublished ?? ($withPlayed ? $played : null);
    }
}
