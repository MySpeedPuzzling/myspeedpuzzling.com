<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Badges;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\PlayerStatsSnapshot;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The metrics of PlayerStatsSnapshot, grown one event at a time (AchievementFirstMetDates). Every metric only grows -
 * a best time only falls - so once a tier is met it stays met for the rest of the replay.
 *
 * @phpstan-type ReplayEvent array{
 *     kind: string,
 *     at: null|string,
 *     own: bool,
 *     puzzle: string,
 *     pieces: int,
 *     manufacturer: null|string,
 *     seconds: null|int,
 *     type: string,
 *     firstAttempt: bool,
 *     unboxed: bool,
 *     photo: bool,
 *     day: string,
 *     dow: int,
 *     dated: bool,
 *     quarter: int,
 *     exactDay: bool,
 *     quarterKnown: bool,
 *     nightOwl: bool,
 *     onlineCompetition: bool,
 *     competition: string,
 * }
 */
#[Exclude]
final class AchievementReplayState
{
    /** @var array<string, true> */
    private array $puzzles = [];

    private int $pieces = 0;

    private null|int $best500 = null;

    private null|int $best1000 = null;

    /** @var array<int, int> streak runs: first day → last day (day numbers) */
    private array $runEnds = [];

    /** @var array<int, int> streak runs: last day → first day */
    private array $runStarts = [];

    /** @var array<int, true> */
    private array $days = [];

    private int $longestStreak = 0;

    private int $teamSolves = 0;

    private int $zen = 0;

    private int $firstTry = 0;

    private int $unboxed = 0;

    /** @var array<string, true> */
    private array $manufacturers = [];

    private int $marathoner = 0;

    private int $photographer = 0;

    private int $weekend = 0;

    /** @var array<int, true> year * 4 + quarter */
    private array $quarters = [];

    private int $longestQuarters = 0;

    private int $librarian = 0;

    private int $cataloger = 0;

    /** @var array<string, int> own solo solves per 500-piece puzzle */
    private array $solo500Solves = [];

    /** @var array<string, int> own unboxed solo solves per 500-piece puzzle */
    private array $solo500UnboxedSolves = [];

    private int $muscleMemory = 0;

    private int $muscleMemoryUnboxed = 0;

    private int $nightOwl = 0;

    /** @var array<string, true> */
    private array $competitions = [];

    private int $onlineCompetition = 0;

    public function __construct(
        readonly private string $playerId,
    ) {
    }

    /**
     * A result row of AchievementFirstMetDates
     *
     * @param array<string, mixed> $row
     * @return ReplayEvent
     */
    public static function solve(array $row): array
    {
        return [
            'kind' => 'solve',
            'at' => is_string($row['at'] ?? null) ? $row['at'] : null,
            'own' => (bool) ($row['own'] ?? false),
            'puzzle' => is_string($row['puzzle_id'] ?? null) ? $row['puzzle_id'] : '',
            'pieces' => self::int($row['pieces_count'] ?? null) ?? 0,
            'manufacturer' => is_string($row['manufacturer_id'] ?? null) ? $row['manufacturer_id'] : null,
            'seconds' => self::int($row['seconds_to_solve'] ?? null),
            'type' => is_string($row['puzzling_type'] ?? null) ? $row['puzzling_type'] : '',
            'firstAttempt' => (bool) ($row['first_attempt'] ?? false),
            'unboxed' => (bool) ($row['unboxed'] ?? false),
            'photo' => (bool) ($row['photo'] ?? false),
            'day' => is_string($row['solve_day'] ?? null) ? $row['solve_day'] : '1970-01-01',
            'dow' => self::int($row['iso_dow'] ?? null) ?? 0,
            'dated' => (bool) ($row['dated'] ?? false),
            // How exactly the solve day is known (docs/features/data-import/date-precision.md): a result known to its
            // month or year only is on no day (streak, weekend), one known to its year only in no quarter
            'exactDay' => (bool) ($row['exact_day'] ?? true),
            'quarterKnown' => (bool) ($row['quarter_known'] ?? true),
            'quarter' => (self::int($row['solve_year'] ?? null) ?? 0) * 4 + (self::int($row['solve_quarter'] ?? null) ?? 0),
            'nightOwl' => (bool) ($row['night_owl'] ?? false),
            'onlineCompetition' => (bool) ($row['online_competition'] ?? false),
            'competition' => '',
        ];
    }

    /**
     * An accepted proposal (librarian), an approved puzzle (cataloger) or a competition taken part in (competitor,
     * with its id)
     *
     * @return ReplayEvent
     */
    public static function other(string $kind, mixed $at, string $competition = ''): array
    {
        return [
            'kind' => $kind,
            'at' => is_string($at) ? $at : null,
            'own' => false,
            'puzzle' => '',
            'pieces' => 0,
            'manufacturer' => null,
            'seconds' => null,
            'type' => '',
            'firstAttempt' => false,
            'unboxed' => false,
            'photo' => false,
            'day' => '1970-01-01',
            'dow' => 0,
            'dated' => false,
            'quarter' => 0,
            'exactDay' => true,
            'quarterKnown' => true,
            'nightOwl' => false,
            'onlineCompetition' => false,
            'competition' => $competition,
        ];
    }

    /**
     * @param ReplayEvent $event
     */
    public function apply(array $event): void
    {
        if ($event['kind'] === 'librarian') {
            $this->librarian++;

            return;
        }

        if ($event['kind'] === 'cataloger') {
            $this->cataloger++;

            return;
        }

        if ($event['kind'] === 'competitor') {
            $this->competitions[$event['competition']] = true;

            return;
        }

        $pieces = $event['pieces'];
        // The class a rule names by its count: 504 pieces is a 500-piece puzzle (as in GetPlayerStatsSnapshot)
        $piecesClass = PiecesRange::classOf($pieces);
        $seconds = $event['seconds'];
        $type = $event['type'];

        // Participation: the player's own results and the pair/team results they were in
        $this->puzzles[$event['puzzle']] = true;
        $this->pieces += $pieces;
        if ($event['exactDay']) {
            $this->addDay($event['day']);
        }

        if ($type === 'duo' || $type === 'team') {
            $this->teamSolves++;
        }

        if ($event['dated'] && $event['quarterKnown']) {
            $this->addQuarter($event['quarter']);
        }

        if ($seconds === null) {
            $this->zen++;
        }

        if ($event['firstAttempt']) {
            $this->firstTry++;
        }

        if ($event['unboxed']) {
            $this->unboxed++;
        }

        if ($event['manufacturer'] !== null) {
            $this->manufacturers[$event['manufacturer']] = true;
        }

        if ($pieces >= 2000) {
            $this->marathoner++;
        }

        if ($event['photo']) {
            $this->photographer++;
        }

        if ($event['nightOwl']) {
            $this->nightOwl++;
        }

        if ($event['onlineCompetition']) {
            $this->onlineCompetition++;
        }

        if (($event['dow'] === 6 || $event['dow'] === 7) && $event['dated'] && $event['exactDay']) {
            $this->weekend++;
        }

        // Muscle Memory: the player's own solo results of one 500-piece puzzle, relaxed ones too
        if ($event['own'] && $type === 'solo' && $piecesClass === 500) {
            $puzzle = $event['puzzle'];
            $this->solo500Solves[$puzzle] = ($this->solo500Solves[$puzzle] ?? 0) + 1;
            $this->muscleMemory = max($this->muscleMemory, $this->solo500Solves[$puzzle]);

            if ($event['unboxed']) {
                $this->solo500UnboxedSolves[$puzzle] = ($this->solo500UnboxedSolves[$puzzle] ?? 0) + 1;
                $this->muscleMemoryUnboxed = max($this->muscleMemoryUnboxed, $this->solo500UnboxedSolves[$puzzle]);
            }
        }

        // Best solo times: the player's own solo results only
        if ($event['own'] && $type === 'solo' && $seconds !== null) {
            if ($piecesClass === 500) {
                $this->best500 = $this->best500 === null ? $seconds : min($this->best500, $seconds);
            }

            if ($piecesClass === 1000) {
                $this->best1000 = $this->best1000 === null ? $seconds : min($this->best1000, $seconds);
            }
        }
    }

    public function snapshot(): PlayerStatsSnapshot
    {
        return new PlayerStatsSnapshot(
            playerId: $this->playerId,
            distinctPuzzlesSolved: count($this->puzzles),
            totalPiecesSolved: $this->pieces,
            best500PieceSoloSeconds: $this->best500,
            allTimeLongestStreakDays: $this->longestStreak,
            teamSolvesCount: $this->teamSolves,
            zenPuzzlerSolves: $this->zen,
            firstTrySolves: $this->firstTry,
            unboxedSolves: $this->unboxed,
            brandExplorerManufacturers: count($this->manufacturers),
            marathonerSolves: $this->marathoner,
            photographerSolves: $this->photographer,
            steadyHandsQuarters: $this->longestQuarters,
            librarianApprovedRequests: $this->librarian,
            best1000PieceSoloSeconds: $this->best1000,
            weekendSolves: $this->weekend,
            catalogerApprovedPuzzles: $this->cataloger,
            muscleMemorySolves: $this->muscleMemory,
            muscleMemoryUnboxedSolves: $this->muscleMemoryUnboxed,
            nightOwlSolves: $this->nightOwl,
            competitorEvents: count($this->competitions),
            onlineCompetitorResults: $this->onlineCompetition,
        );
    }

    /**
     * Consecutive calendar days like ActivityCalendarStreakCalculator: a new day joins the run ending the day before
     * and the run starting the day after
     */
    private function addDay(string $day): void
    {
        $number = intdiv((new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp(), 86400);

        if (isset($this->days[$number])) {
            return;
        }

        $this->days[$number] = true;
        $first = $this->runStarts[$number - 1] ?? $number;
        $last = $this->runEnds[$number + 1] ?? $number;
        unset($this->runStarts[$number - 1], $this->runEnds[$number + 1]);
        $this->runEnds[$first] = $last;
        $this->runStarts[$last] = $first;
        $this->longestStreak = max($this->longestStreak, $last - $first + 1);
    }

    private function addQuarter(int $index): void
    {
        if (isset($this->quarters[$index])) {
            return;
        }

        $this->quarters[$index] = true;
        $indexes = array_keys($this->quarters);
        sort($indexes);
        $run = 0;
        $previous = null;

        foreach ($indexes as $quarter) {
            $run = $previous !== null && $quarter === $previous + 1 ? $run + 1 : 1;
            $this->longestQuarters = max($this->longestQuarters, $run);
            $previous = $quarter;
        }
    }

    private static function int(mixed $value): null|int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
