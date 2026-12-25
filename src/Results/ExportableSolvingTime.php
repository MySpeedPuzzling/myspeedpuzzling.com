<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\ResultRatingStatus;
use SpeedPuzzling\Web\Value\SolvingTime;

readonly final class ExportableSolvingTime
{
    /**
     * Pieces per minute per person, the same number the website shows; null when the time is not known.
     */
    public null|float $ppm;

    public function __construct(
        public string $timeId,
        public string $puzzleId,
        public string $puzzleName,
        public string $brandName,
        public int $piecesCount,
        public null|int $secondsToSolve,
        public string $timeFormatted,
        public null|DateTimeImmutable $finishedAt,
        public DateTimeImmutable $trackedAt,
        public string $type,
        public bool $firstAttempt,
        public bool $unboxed,
        public int $playersCount,
        public string $teamMembers,
        public null|string $finishedPuzzlePhotoUrl,
        public null|string $comment,
        public null|int $puzzleFastestTime,
        public string $puzzleFastestTimeFormatted,
        public null|int $puzzleAverageTime,
        public string $puzzleAverageTimeFormatted,
        public null|int $playerRank,
        public int $puzzleTotalSolved,
        // The one-time event or edition of the result, and its series - a series pick without an edition (series-level)
        // has the series only (docs/features/events-page/high-frequency-series.md P22)
        public null|string $eventId = null,
        public null|string $eventName = null,
        public null|string $eventSeriesId = null,
        public null|string $eventSeriesName = null,
        // Whether the result counts toward the MSP rating, and if not why (ResultRatingStatus); the puzzle's public
        // first-try solvers for a solo result of the rated piece count (a puzzle counts from 20)
        public string $mspRating = ResultRatingStatus::NOT_COUNTED,
        public null|string $mspRatingReason = null,
        public null|int $mspRatingPuzzleFirstTrySolvers = null,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // An unfinished competition result (docs/features/competitions-management/unfinished-results-plan.md): pieces
        // placed when the round's time ran out (no time - and no relax solve), and the later total when they kept going
        public null|int $piecesPlaced = null,
        public null|int $finishedLaterSeconds = null,
        // ... and the time limit the pieces were placed in (UnfinishedPace)
        public null|int $timeLimitSeconds = null,
        // Photos 2-5 of the result (docs/features/result-photos.md): their URLs in order, separated by a space - empty
        // without any
        public string $morePhotoUrls = '',
        // Kept going into the round's extra time: the seconds the pieces were placed in (their pace: pieces ÷ minutes)
        public null|int $keptGoingSeconds = null,
    ) {
        $this->ppm = $secondsToSolve !== null && $secondsToSolve > 0
            ? (new SolvingTime($secondsToSolve))->calculatePpm($piecesCount, $playersCount)
            : null;
    }

    /**
     * @param array{
     *     time_id: string,
     *     puzzle_id: string,
     *     puzzle_name: string,
     *     brand_name: string,
     *     pieces_count: int,
     *     seconds_to_solve: null|int,
     *     finished_at: null|string,
     *     finished_at_precision?: null|string,
     *     pieces_placed?: null|int,
     *     finished_later_seconds?: null|int,
     *     time_limit_seconds?: null|int,
     *     kept_going_seconds?: null|int,
     *     more_photos?: null|string,
     *     tracked_at: string,
     *     first_attempt: bool,
     *     unboxed: bool,
     *     finished_puzzle_photo: null|string,
     *     comment: null|string,
     *     solving_type: string,
     *     players_count: int,
     *     team_members: null|string,
     *     puzzle_fastest_time: null|int,
     *     puzzle_average_time: null|int,
     *     player_rank: null|int,
     *     puzzle_total_solved: int,
     *     event_id?: null|string,
     *     event_name?: null|string,
     *     event_series_id?: null|string,
     *     event_series_name?: null|string,
     *     suspicious?: bool,
     *     rating_player_private?: bool,
     *     rating_in_window?: null|bool,
     *     rating_candidate?: null|bool,
     *     rating_counts_first_attempt?: null|bool,
     *     rating_counts_best_time?: null|bool,
     *     rating_puzzle_qualifies?: null|bool,
     *     rating_puzzle_first_try_solvers?: null|int,
     * } $row
     */
    public static function fromDatabaseRow(array $row, string $baseUrl): self
    {
        $photoUrl = $row['finished_puzzle_photo'] !== null
            ? $baseUrl . '/' . $row['finished_puzzle_photo']
            : null;

        $puzzleFastestTime = $row['puzzle_fastest_time'];
        $puzzleAverageTime = $row['puzzle_average_time'];
        $solvers = $row['rating_puzzle_first_try_solvers'] ?? null;

        $rating = ResultRatingStatus::of(
            ratedPieceCount: in_array($row['pieces_count'], PuzzleIntelligenceRecalculator::RATING_PIECES_COUNTS, true),
            solo: $row['solving_type'] === 'solo',
            timed: $row['seconds_to_solve'] !== null,
            suspicious: $row['suspicious'] ?? false,
            playerPrivate: $row['rating_player_private'] ?? false,
            countsFirstAttempt: $row['rating_counts_first_attempt'] ?? null,
            countsBestTime: $row['rating_counts_best_time'] ?? null,
            puzzleQualifies: $row['rating_puzzle_qualifies'] ?? false,
            puzzleFirstTrySolvers: $solvers ?? 0,
            candidate: $row['rating_candidate'] ?? false,
            inWindow: $row['rating_in_window'] ?? false,
        );

        return new self(
            timeId: $row['time_id'],
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            brandName: $row['brand_name'],
            piecesCount: $row['pieces_count'],
            secondsToSolve: $row['seconds_to_solve'],
            timeFormatted: self::formatTime($row['seconds_to_solve']),
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            type: $row['solving_type'],
            firstAttempt: $row['first_attempt'],
            unboxed: $row['unboxed'],
            playersCount: $row['players_count'],
            teamMembers: $row['team_members'] ?? '',
            finishedPuzzlePhotoUrl: $photoUrl,
            comment: $row['comment'],
            puzzleFastestTime: $puzzleFastestTime,
            puzzleFastestTimeFormatted: self::formatTime($puzzleFastestTime),
            puzzleAverageTime: $puzzleAverageTime,
            puzzleAverageTimeFormatted: self::formatTime($puzzleAverageTime),
            playerRank: $row['player_rank'],
            puzzleTotalSolved: $row['puzzle_total_solved'],
            eventId: $row['event_id'] ?? null,
            eventName: $row['event_name'] ?? null,
            eventSeriesId: $row['event_series_id'] ?? null,
            eventSeriesName: $row['event_series_name'] ?? null,
            mspRating: $rating->status,
            mspRatingReason: $rating->reason,
            mspRatingPuzzleFirstTrySolvers: $solvers,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision'] ?? null),
            piecesPlaced: $row['pieces_placed'] ?? null,
            finishedLaterSeconds: $row['finished_later_seconds'] ?? null,
            timeLimitSeconds: $row['time_limit_seconds'] ?? null,
            keptGoingSeconds: $row['kept_going_seconds'] ?? null,
            morePhotoUrls: implode(' ', array_map(
                static fn (string $path): string => $baseUrl . '/' . $path,
                array_values(array_filter(explode(' ', $row['more_photos'] ?? ''), static fn (string $path): bool => $path !== '')),
            )),
        );
    }

    private static function formatTime(null|int $seconds): string
    {
        if ($seconds === null) {
            return '';
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'result_id' => $this->timeId,
            'puzzle_id' => $this->puzzleId,
            'puzzle_name' => $this->puzzleName,
            'brand_name' => $this->brandName,
            'pieces_count' => $this->piecesCount,
            'seconds_to_solve' => $this->secondsToSolve,
            'time_formatted' => $this->timeFormatted,
            'finished_at' => $this->finishedAt?->format('Y-m-d H:i:s'),
            'tracked_at' => $this->trackedAt->format('Y-m-d H:i:s'),
            'type' => $this->type,
            'first_attempt' => $this->firstAttempt,
            'unboxed' => $this->unboxed,
            'players_count' => $this->playersCount,
            'team_members' => $this->teamMembers,
            'finished_puzzle_photo_url' => $this->finishedPuzzlePhotoUrl,
            'comment' => $this->comment,
            'puzzle_fastest_time' => $this->puzzleFastestTime,
            'puzzle_fastest_time_formatted' => $this->puzzleFastestTimeFormatted,
            'puzzle_average_time' => $this->puzzleAverageTime,
            'puzzle_average_time_formatted' => $this->puzzleAverageTimeFormatted,
            'player_rank' => $this->playerRank,
            'puzzle_total_solved' => $this->puzzleTotalSolved,
            'ppm' => $this->ppm,
            'event_id' => $this->eventId,
            'event_name' => $this->eventName,
            'event_series_id' => $this->eventSeriesId,
            'event_series_name' => $this->eventSeriesName,
            'msp_rating' => $this->mspRating,
            'msp_rating_reason' => $this->mspRatingReason,
            'msp_rating_puzzle_first_try_solvers' => $this->mspRatingPuzzleFirstTrySolvers,
            // How exactly `finished_at` is known: day, or month / year - `finished_at` is then the first day of that
            // period (docs/features/data-import/date-precision.md). Empty without a `finished_at`
            'date_precision' => $this->finishedAt === null ? null : $this->datePrecision->value,
            // An unfinished competition result: the pieces placed (seconds_to_solve is then empty - no relax solve) and the
            // later total when they kept going (docs/features/competitions-management/unfinished-results-plan.md)
            'pieces_placed' => $this->piecesPlaced,
            'finished_later_seconds' => $this->finishedLaterSeconds,
            // ... and the round's time limit the pieces were placed in (their pace: pieces_placed ÷ minutes)
            'time_limit_seconds' => $this->timeLimitSeconds,
            'more_photo_urls' => $this->morePhotoUrls,
            // An unfinished result that kept going into the round's extra time: the seconds its pieces were placed in
            // (their pace: pieces_placed ÷ minutes of this, not of time_limit_seconds) - empty for every other result
            'kept_going_seconds' => $this->keptGoingSeconds,
        ];
    }
}
