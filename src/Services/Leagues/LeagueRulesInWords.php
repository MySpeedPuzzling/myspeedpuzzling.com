<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRule;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Results\League\LeagueWeekLimit;
use SpeedPuzzling\Web\Results\StandingRoundScore;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;
use SpeedPuzzling\Web\Value\StandingScoreStatus;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A league's rules in words: the choice of each family in a few of them (settings), and what they mean together - the
 * settings, the wizard's review and the public page say it the same way. What a missed week does depends on three families
 * at once (scoring, count, missed week), so no strategy can say it alone: missedWeek() asks the strategies what they do
 * (J20 - never a strategy key), and LeagueRulesInWordsTest holds every combination against LeagueCalculator.
 */
readonly final class LeagueRulesInWords
{
    public const string MIN_WEEKS = 'league.rules.together.min_weeks';

    public function __construct(
        private LeagueRulesResolver $leagueRulesResolver,
    ) {
    }

    /**
     * What a puzzle not finished in time is worth, in a sentence - the settings' "Unfinished puzzles" line. Nothing when
     * a time league adds no seconds for the missing pieces.
     */
    public function unfinishedPuzzle(LeagueRules $rules): null|TranslatableMessage
    {
        return self::unfinished($this->leagueRulesResolver->resolve($rules))[0] ?? null;
    }

    /**
     * @param int $weeks the weeks of the league that count
     *
     * @return array<string, list<TranslatableMessage>> family => its choice - nothing for a list family with none on
     */
    public function choices(LeagueRules $rules, int $weeks): array
    {
        $resolved = $this->leagueRulesResolver->resolve($rules);
        $name = static fn (LeagueResolvedRule $rule): TranslatableMessage => new TranslatableMessage($rule->rule->nameKey());

        return [
            LeagueRules::SCORING => [$name($resolved->scoring), ...match (true) {
                $resolved->scoresWholeRound() => [new TranslatableMessage('league_manage.rules.division_scoring.whole_now')],
                $resolved->scoresPerDivision() => [new TranslatableMessage('league_manage.rules.division_scoring.now')],
                default => [],
            }],
            LeagueRules::COUNT => [$weeks > 0 ? $resolved->count->rule->summary($resolved->count->params, $weeks) : $resolved->count->rule->explain($resolved->count->params), ...self::substitute($resolved)],
            LeagueRules::MISSED_WEEK => [$name($resolved->missedWeek)],
            LeagueRules::SIDES => [$name($resolved->sides)],
            LeagueRules::TIE_BREAKS => array_map($name, $resolved->tieBreaks),
            LeagueRules::AWARDS => array_map($name, $resolved->awards),
            LeagueRules::OVERALL => $resolved->overall !== null ? [$name($resolved->overall)] : [],
            LeagueRules::EVERYBODY => $resolved->everybody !== null ? [$name($resolved->everybody)] : [],
        ];
    }

    /**
     * @param int $weeks the weeks of the league that count (0 = none yet)
     * @param RoundCategory $category who plays - "a pair that missed a week", never "anyone" for a pair
     * @param array<string, string> $divisionNames the league's divisions, id => name, in their order - with points per
     *     division a line for each ("Gold: Points by place: …")
     *
     * @return list<TranslatableMessage> what decides the places
     */
    public function together(LeagueRules $rules, int $weeks, RoundCategory $category, int $sides = 0, array $divisionNames = []): array
    {
        $resolved = $this->leagueRulesResolver->resolve($rules, $divisionNames !== [] ? array_map(strval(...), array_keys($divisionNames)) : null);
        $explain = static fn (LeagueResolvedRule $rule): TranslatableMessage => $rule->rule->explain($rule->params);

        return [
            ...self::scoring($resolved, $divisionNames),
            self::count($resolved, $weeks),
            ...self::missedWeek($resolved, $weeks, $category),
            ...self::substitute($resolved),
            ...self::divisions($resolved, $category),
            ...array_map($explain, $resolved->tieBreaks),
            // Each side ranked on its own: nothing compares the sides then - only the table of everybody may
            ...match (true) {
                $sides >= 2 && $rules->sideTables === LeagueSideTables::Own => [new TranslatableMessage('league.rules.together.sides_own')],
                $sides > 0 => [$explain($resolved->sides)],
                default => [],
            },
            ...self::overall($resolved, $divisionNames),
            ...$resolved->everybody !== null && $resolved->everybody->rule->makesTable($resolved->everybody->params) && LeagueRuleFamilies::isOffered(LeagueRules::EVERYBODY, count($divisionNames), $sides) ? [$explain($resolved->everybody)] : [],
            ...self::unfinished($resolved),
        ];
    }

    /**
     * The table across the divisions (moving-divisions.md Part 3) - its name and which weeks count there; nothing when
     * the league has none, or fewer than 2 divisions (no table is made then).
     *
     * @param array<string, string> $divisionNames id => name (empty = not known here: said when the rule is on)
     *
     * @return list<TranslatableMessage> none or one
     */
    public static function overall(LeagueResolvedRules $rules, array $divisionNames = []): array
    {
        if ($rules->overall === null || !$rules->hasOverall() || ($divisionNames !== [] && count($divisionNames) < 2)) {
            return [];
        }

        return [$rules->overall->rule->explain($rules->overall->params)];
    }

    /**
     * How a week is scored - with points per division (moving-divisions.md Part 2) one line for each division, named; with
     * points by the place in the whole round (Part 7) one more line that says so.
     *
     * @param array<string, string> $divisionNames id => name
     *
     * @return non-empty-list<TranslatableMessage>
     */
    public static function scoring(LeagueResolvedRules $rules, array $divisionNames): array
    {
        if ($rules->scoresPerDivision() === false || $divisionNames === []) {
            return [
                $rules->scoring->rule->explain($rules->scoring->params),
                ...$rules->scoresWholeRound() && count($divisionNames) >= 2 ? [new TranslatableMessage('league.rules.together.points_whole_round')] : [],
            ];
        }

        $lines = [];

        foreach ($divisionNames as $divisionId => $name) {
            $scoring = $rules->scoringFor((string) $divisionId);
            $lines[] = new TranslatableMessage('league.rules.together.division_scoring', ['%division%' => $name, '%rule%' => $scoring->rule->explain($scoring->params)]);
        }

        return $lines;
    }

    /**
     * How many weeks count - "Best 8 weeks" of a season of six is every week.
     */
    private static function count(LeagueResolvedRules $rules, int $weeks): TranslatableMessage
    {
        $count = $rules->count;

        if ($weeks === 0) {
            return $count->rule->explain($count->params);
        }

        return self::needed($rules, $weeks) >= $weeks && self::needed($rules, League::MAX_WEEKS) < League::MAX_WEEKS
            ? $count->rule->summary($count->params, $weeks)
            : $count->rule->explainSeason($count->params, $weeks);
    }

    /**
     * What missing a week does, and having fewer weeks than count - who did it named by the league's category (a pair,
     * a team, anyone of the players).
     *
     * @param int $weeks the weeks that count (0 = none yet)
     *
     * @return non-empty-list<TranslatableMessage>
     */
    public static function missedWeek(LeagueResolvedRules $rules, int $weeks, RoundCategory $category): array
    {
        $weeks = $weeks > 0 ? $weeks : League::MAX_WEEKS;
        $needed = self::needed($rules, $weeks);
        $everyWeek = $needed >= $weeks;
        $mode = $rules->scoring;
        $missedWeek = $rules->missedWeek;
        // A week somebody played, with a time limit - where a rule that gives a missed week a score has what it needs
        $field = [new StandingRoundScore(roundId: '', status: StandingScoreStatus::Finished, scoreSeconds: 3600, timeSeconds: 3600)];
        $missed = $missedWeek->rule->missedScore($field, new LeagueWeekLimit(60, 500), $missedWeek->params);
        $value = $mode->rule->missedWeekValue($missed, $field, $mode->params);
        $minWeeks = $rules->count->rule->minWeeksToRank($rules->count->params);
        $own = $missedWeek->rule->explain($missedWeek->params);
        $aside = new TranslatableMessage('league.rules.together.set_aside');

        // No value at all, and only complete teams have a place: the weeks that count are the weeks a team needs
        if ($value === null && $mode->rule->ranksOnlyComplete($mode->params)) {
            if ($everyWeek) {
                return [new TranslatableMessage('league.rules.together.no_place.' . $category->value)];
            }

            $untilTheEnd = $rules->count->rule->required($weeks - 1, $weeks, $rules->count->params) === $weeks - 1;
            return [$aside, new TranslatableMessage('league.rules.together.' . ($untilTheEnd ? 'weeks_needed_until_end.' . $category->value : 'weeks_needed'), ['%count%' => max($needed, $minWeeks)])];
        }

        $lines = match (true) {
            // Whatever the missed-week rule says: a mode that compares teams gives nothing for a week not played
            $value === 0 && $everyWeek => [new TranslatableMessage('league.rules.together.zero')],
            $value === 0 && $needed > 1 => [$aside, new TranslatableMessage('league.rules.together.zero_missing', ['%count%' => $needed])],
            $value === 0 => [$aside],
            default => [$own],
        };

        if ($minWeeks > 1) {
            $lines[] = new TranslatableMessage(self::MIN_WEEKS, ['%count%' => $minWeeks]);
        }

        return $lines;
    }

    /**
     * A night played with a substitute, when the league does not count it (README "Who played") - nothing when it counts
     * like any other night (the default: nothing to say). Asked from the count policy, never a key.
     *
     * @return list<TranslatableMessage> at most one
     */
    public static function substitute(LeagueResolvedRules $rules): array
    {
        $count = $rules->count;

        return $count->rule->substituteNightCounts($count->params)
            ? []
            : [new TranslatableMessage('league.rules.together.substitute_not_counted')];
    }

    /**
     * Divisions from the event (docs/features/leagues/moving-divisions.md Part 1): a night counts in the division it was
     * played in, and what each division's table shows (`divisionTables`) - nothing when divisions come from the team (the
     * default: nothing to say).
     *
     * @return list<TranslatableMessage> none or two
     */
    public static function divisions(LeagueResolvedRules $rules, RoundCategory $category): array
    {
        if ($rules->divisionsFromEvent() === false) {
            return [];
        }

        return [
            new TranslatableMessage('league.rules.together.divisions_from_event.' . $category->value),
            new TranslatableMessage('league.rules.together.division_tables.' . $rules->divisionTables->value . '.' . $category->value),
        ];
    }

    /**
     * What a puzzle not finished in time is worth: the penalty per missing piece is a matter of the modes that add up
     * times - a mode that compares teams gives nothing, or a place by the pieces placed. Asked from the mode with two
     * unfinished puzzles of one night, as missedWeek() does.
     *
     * @return list<TranslatableMessage> at most one
     */
    private static function unfinished(LeagueResolvedRules $rules): array
    {
        $night = new StandingRoundInput('', 60, true, []);
        $score = static fn (int $placed): StandingRoundScore => StandingCalculator::scoreOf(
            $rules->roundRules,
            $night,
            new StandingEntryInput('', RoundEntryResult::unfinished($placed), null, 500, ''),
        );
        $better = $score(400);
        $mode = $rules->scoring;

        if ($mode->rule->comparesInField($mode->params) === false) {
            $penalty = $rules->roundRules->penaltySecondsPerPiece;

            return $penalty > 0 && $mode->rule->weekValue($better, [], $mode->params) === $better->scoreSeconds
                ? [new TranslatableMessage('league.rules.together.unfinished_limit', ['%count%' => $penalty])]
                : [];
        }

        return [new TranslatableMessage('league.rules.together.' . ($mode->rule->weekValue($better, [$better, $score(300)], $mode->params) === 0 ? 'unfinished_zero' : 'unfinished_by_pieces'))];
    }

    /**
     * The weeks a team needs to be complete at the end of the season
     */
    private static function needed(LeagueResolvedRules $rules, int $weeks): int
    {
        return $rules->count->rule->required($weeks, $weeks, $rules->count->params);
    }
}
