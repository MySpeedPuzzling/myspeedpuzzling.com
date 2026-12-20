<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateInterval;
use DateTimeImmutable;

/**
 * When a secret competition puzzle (CompetitionRoundPuzzle::$hideUntilRoundStarts) is revealed - the one moment
 * every surface obeys: the event pages, the API and, for a puzzle created for the round, the whole site
 * (puzzle.hide_until / hide_image_until - the latest reveal of the rounds keeping it secret, SecretPuzzleHides).
 *
 * - Automatic: the round's reveal delay (competition_round.reveal_delay_minutes, 10 unless the organiser set another)
 *   after the round starts - follows the round when its start or its delay changes.
 * - Scheduled: at the organiser's own moment (also what "Reveal now" leaves behind), never moved by the round.
 * - Manual: not before the organiser clicks "Reveal now" - no moment at all.
 * - Stopwatch: when the round's stopwatch starts with "Reveal the puzzles" ticked (StartRoundStopwatch /
 *   ScheduleRoundStart), plus the round's optional stopwatch reveal delay
 *   (competition_round.stopwatch_reveal_delay_minutes, 0 = at the start) - no moment until then, like a manual reveal;
 *   the start writes start + delay into reveal_at (stopwatchRevealAt() -> CompetitionRoundPuzzle::revealAtStopwatchStart()),
 *   and any cancel / stop / reset / new start while that moment is still ahead takes it back
 *   (withdrawStopwatchReveal()) - a puzzle then waits for the next start with the tick, never comes out earlier. A start without the tick (a test run) reveals nothing; a stopwatch never started with
 *   it keeps the puzzle hidden until "Reveal now" - no fallback, a late reveal is harmless, an early one is not
 *   (docs/features/competitions-management/toolkit/A-round-formats.md §4).
 *
 * PHP (revealAt(), automaticRevealAt()) and SQL (sqlRevealAt(), sqlHidden()) compute the same moment; nothing else may
 * (RoundRevealMomentComputedOnlyHereTest). An unboxed round keeps the pictures back longer - sqlImageHidden().
 */
enum RoundPuzzleReveal: string
{
    case Automatic = 'automatic';
    case Scheduled = 'scheduled';
    case Manual = 'manual';
    case Stopwatch = 'stopwatch';

    /**
     * A new round's delay - also the column's default, so a round inserted by code that does not know the delay (an
     * older release during a blue-green deploy) gets it too.
     */
    public const int DEFAULT_DELAY_MINUTES = 10;

    /**
     * A round's stopwatch reveal delay unless the organiser sets one: 0 = the puzzles come out at the stopwatch start, as
     * before the delay existed - also the column's default, so every round of before (and one inserted by an older
     * release) keeps revealing at the start. The same range as the automatic delay (isValidDelay()).
     */
    public const int DEFAULT_STOPWATCH_DELAY_MINUTES = 0;

    /**
     * The longest round on record (minutes_limit 240) - "secret until the round is over" stays automatic for every round
     * we know. A later reveal is not tied to the round's run any more: a scheduled one. Also the longest stopwatch reveal
     * delay.
     */
    public const int MAX_DELAY_MINUTES = 240;

    /**
     * Null = no moment yet (manual, or a stopwatch reveal before its start): hidden until the organiser reveals it.
     *
     * @param int $revealDelayMinutes the round's delay (CompetitionRound::$revealDelayMinutes) - only an automatic reveal
     *     reads it
     */
    public function revealAt(DateTimeImmutable $roundStartsAt, int $revealDelayMinutes, null|DateTimeImmutable $scheduledAt): null|DateTimeImmutable
    {
        return match ($this) {
            self::Automatic => self::automaticRevealAt($roundStartsAt, $revealDelayMinutes),
            self::Scheduled => $scheduledAt,
            self::Manual => null,
            // The moment the stopwatch start with the tick wrote - null until then
            self::Stopwatch => $scheduledAt,
        };
    }

    /**
     * The automatic reveal of a round starting at $roundStartsAt with this delay - what sqlRevealAt() computes in SQL.
     */
    public static function automaticRevealAt(DateTimeImmutable $roundStartsAt, int $revealDelayMinutes): DateTimeImmutable
    {
        if ($revealDelayMinutes < 0) {
            throw new \InvalidArgumentException(sprintf('A reveal delay cannot be negative, %d given.', $revealDelayMinutes));
        }

        return $roundStartsAt->add(new DateInterval(sprintf('PT%dM', $revealDelayMinutes)));
    }

    /**
     * The moment a stopwatch start with "Reveal the puzzles" ticked writes into reveal_at: the start (now, the end of a
     * countdown, or the resume moment) plus the round's stopwatch reveal delay
     * (CompetitionRound::$stopwatchRevealDelayMinutes, 0 = at the start). Stored as it is computed - a later change of
     * the delay never moves a moment already written (it is for the next start).
     */
    public static function stopwatchRevealAt(DateTimeImmutable $stopwatchStartsAt, int $stopwatchRevealDelayMinutes): DateTimeImmutable
    {
        if ($stopwatchRevealDelayMinutes < 0) {
            throw new \InvalidArgumentException(sprintf('A reveal delay cannot be negative, %d given.', $stopwatchRevealDelayMinutes));
        }

        return $stopwatchStartsAt->add(new DateInterval(sprintf('PT%dM', $stopwatchRevealDelayMinutes)));
    }

    public static function isValidDelay(int $revealDelayMinutes): bool
    {
        return $revealDelayMinutes >= 0 && $revealDelayMinutes <= self::MAX_DELAY_MINUTES;
    }

    /**
     * The backstop of every writer (the entity, the handlers before they change anything) - the round form and the
     * internal API validate first.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertValidDelay(int $revealDelayMinutes): void
    {
        if (self::isValidDelay($revealDelayMinutes) === false) {
            throw new \InvalidArgumentException(sprintf(
                'A reveal delay is whole minutes from 0 to %d, %d given.',
                self::MAX_DELAY_MINUTES,
                $revealDelayMinutes,
            ));
        }
    }

    /**
     * The reveal moment of a round puzzle row as SQL - NULL for a manual reveal (and a stopwatch reveal before its start).
     *
     * $roundAlias must be a real competition_round row (the round of $roundPuzzleAlias): the automatic moment reads its
     * starts_at, day_known (RoundDay) and reveal_delay_minutes.
     */
    public static function sqlRevealAt(string $roundPuzzleAlias, string $roundAlias): string
    {
        $automatic = self::Automatic->value;
        $scheduled = self::Scheduled->value;
        $stopwatch = self::Stopwatch->value;

        return "(CASE {$roundPuzzleAlias}.reveal_mode"
            . " WHEN '{$automatic}' THEN " . RoundDay::sqlLatestStart($roundAlias) . " + make_interval(mins => {$roundAlias}.reveal_delay_minutes)"
            . " WHEN '{$scheduled}' THEN {$roundPuzzleAlias}.reveal_at"
            . " WHEN '{$stopwatch}' THEN {$roundPuzzleAlias}.reveal_at"
            . ' END)';
    }

    /**
     * True while the round still keeps the puzzle secret (entirely or its picture - see hide_mode) at :now.
     *
     * $roundAlias must be a real competition_round row - see sqlRevealAt().
     */
    public static function sqlHidden(string $roundPuzzleAlias, string $roundAlias, string $nowParameter = ':now'): string
    {
        $revealAt = self::sqlRevealAt($roundPuzzleAlias, $roundAlias);

        return "({$roundPuzzleAlias}.hide_until_round_starts"
            . " AND COALESCE({$revealAt}, 'infinity'::timestamp) > {$nowParameter}::timestamp)";
    }

    /**
     * True while the round keeps the puzzle's PICTURE back at :now: sqlHidden() (a secret not revealed yet, entirely or
     * its picture), or an unboxed round (competition_round.unboxed) or unboxed puzzle (competition_round_puzzle.unboxed,
     * spws-unboxed-per-puzzle.md) whose round's results were never published - the picture of every puzzle of such a
     * round (of such a puzzle), secret or not, stays back until the first publish
     * (docs/features/competitions-management/world-series-rules.md §7; RoundPuzzlesVisibleNow is the PHP twin).
     * Whether the NAME is hidden stays sqlHidden() + the hide mode - unboxed never hides a name.
     *
     * $roundAlias must be a real competition_round row - see sqlRevealAt().
     */
    public static function sqlImageHidden(string $roundPuzzleAlias, string $roundAlias, string $nowParameter = ':now'): string
    {
        $hidden = self::sqlHidden($roundPuzzleAlias, $roundAlias, $nowParameter);

        return "({$hidden} OR (({$roundAlias}.unboxed OR {$roundPuzzleAlias}.unboxed) AND {$roundAlias}.results_first_published_at IS NULL))";
    }

    /**
     * A LEFT JOIN LATERAL (evaluated once per row) whose `{$alias}.kept` is true while a round of one competition
     * ($competitionParameter, e.g. ':competitionId') keeps the picture of the puzzle $puzzleAlias back
     * (sqlImageHidden()) - for listings narrowed to one event (the marketplace at an event). Test it as
     * "{$alias}.kept IS TRUE"; :now must be bound.
     */
    public static function sqlCompetitionKeepsPictureJoin(string $puzzleAlias, string $competitionParameter, string $alias): string
    {
        $imageHidden = self::sqlImageHidden("{$alias}_crp", "{$alias}_cr");

        return "LEFT JOIN LATERAL (SELECT true AS kept FROM competition_round_puzzle {$alias}_crp"
            . " INNER JOIN competition_round {$alias}_cr ON {$alias}_cr.id = {$alias}_crp.round_id"
            . " WHERE {$alias}_crp.puzzle_id = {$puzzleAlias}.id AND {$alias}_cr.competition_id = {$competitionParameter}"
            . " AND {$imageHidden} LIMIT 1) {$alias} ON true";
    }
}
