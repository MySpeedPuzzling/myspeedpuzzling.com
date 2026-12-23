<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetLeagueNightFacts;
use SpeedPuzzling\Web\Query\RoundPuzzlesVisibleNow;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundDecided;
use SpeedPuzzling\Web\Value\EventTime;
use SpeedPuzzling\Web\Value\League\LeagueNightState;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundDay;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The nights of a league for its manage pages (overview, weeks): day, place to enter times, how many results are in.
 * Counts and state only for nights of events the viewer may edit (LeagueHomeAccess - the rule of the results entry);
 * puzzles by the site's own rule for everybody (RoundPuzzlesVisibleNow), so a secret one is only counted.
 * A night of an event the viewer neither works with nor could open (somebody else's draft) keeps its day, never its name.
 */
readonly final class LeagueNights
{
    public function __construct(
        private GetLeagueNightFacts $getLeagueNightFacts,
        private RoundPuzzlesVisibleNow $roundPuzzlesVisibleNow,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueRoundRights $leagueRoundRights,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundDecided $onlineRoundDecided,
    ) {
    }

    /**
     * @param array<string, list<string>> $shownBeside round id => what the page shows next to the night (week, place, divisions, side)
     * @param list<string> $alsoRoundIds nights to describe that are not in the league
     *
     * @return array<string, LeagueNight> by round id, by start
     */
    public function of(string $leagueId, string $viewerPlayerId, array $shownBeside = [], array $alsoRoundIds = []): array
    {
        $now = $this->clock->now();
        $facts = $this->getLeagueNightFacts->ofLeague($leagueId, $alsoRoundIds);
        $puzzles = $this->roundPuzzlesVisibleNow->forRounds(array_map(strval(...), array_keys($facts)), $now);
        $mayEdit = [];
        $nights = [];

        foreach ($facts as $roundId => $fact) {
            $mayEdit[$fact['competition_id']] ??= $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $fact['competition_id']);
            $editable = $mayEdit[$fact['competition_id']];
            $works = $editable || $this->leagueRoundRights->mayWorkWithResults($viewerPlayerId, $leagueId, (string) $roundId, $fact['competition_id']);
            // An event the viewer neither works with nor could open is not named, as in the puzzle plan - it may be a draft
            $named = $works || $fact['public'];
            $timezone = new DateTimeZone($fact['timezone']);
            $day = new DateTimeImmutable($fact['starts_at']->setTimezone($timezone)->format('Y-m-d'), new DateTimeZone('UTC'));
            $today = $now->setTimezone($timezone)->format('Y-m-d');
            $dayKnown = $fact['day_known'];
            // A night whose day is not known yet may be on any day of its week (RoundDay)
            $lastDay = $dayKnown ? $day : $day->modify(sprintf('+%d days', RoundDay::DAYS_OF_WEEK - 1));

            $nights[$roundId] = new LeagueNight(
                roundId: $roundId,
                competitionId: $fact['competition_id'],
                competitionName: $named ? $fact['competition_name'] : $this->translator->trans('league_manage.night.event_not_public'),
                roundName: $named ? $fact['round_name'] : '',
                place: $fact['place'],
                ownName: $named === false ? '' : LeagueNightName::beyond($fact['round_name'], $day, [$fact['competition_name'], ...$shownBeside[$roundId] ?? []]),
                startsAt: $fact['starts_at'],
                day: $day,
                time: $fact['time_known'] ? new EventTime($fact['starts_at'], $fact['timezone']) : null,
                today: $dayKnown && $day->format('Y-m-d') === $today,
                toCome: $dayKnown ? $day->format('Y-m-d') > $today : $lastDay->format('Y-m-d') >= $today,
                mayEdit: $editable,
                mayEnterResults: $works,
                state: $works ? LeagueNightState::of($fact['published'], RoundDay::latestStart($fact['starts_at'], $dayKnown) <= $now, $fact['entries'], $fact['with_result'], $day->format('Y-m-d'), $today) : null,
                entries: $works ? $fact['entries'] : null,
                withResult: $works ? $fact['with_result'] : null,
                puzzles: $puzzles[$roundId],
                timezone: $fact['timezone'],
                dayKnown: $dayKnown,
                eventFrom: $fact['event_from'],
                eventTo: $fact['event_to'],
                category: RoundCategory::from($fact['category']),
                publishedBefore: $fact['published_before'],
                eventPublic: $fact['public'],
                // Asked only where the viewer would get "Publish results": a league's manager, with results in
                waitsForHosts: $fact['online'] && $works && $editable === false && $fact['published'] === false && $fact['with_result'] > 0
                    && $this->onlineRoundDecided->check($this->competitionRoundRepository->get((string) $roundId)) === false,
            );
        }

        return $nights;
    }
}
