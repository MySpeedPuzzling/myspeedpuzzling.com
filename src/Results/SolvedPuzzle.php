<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;

readonly final class SolvedPuzzle
{
    public function __construct(
        public string $timeId,
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public null|CountryCode $playerCountry,
        public string $puzzleId,
        public string $puzzleName,
        public PuzzleNames $puzzleAlternativeNames,
        public string $manufacturerName,
        public int $piecesCount,
        public null|int $time,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        public null|string $comment,
        public DateTimeImmutable $trackedAt,
        public null|string $finishedPuzzlePhoto,
        public null|string $teamId,
        /** @var null|array<Puzzler> */
        public null|array $players,
        public int $solvedTimes,
        public null|string $puzzleIdentificationNumber,
        public null|DateTimeImmutable $finishedAt,
        public bool $firstAttempt,
        public bool $unboxed,
        public bool $isPrivate,
        public null|string $competitionId,
        public null|string $competitionShortcut,
        public null|string $competitionName,
        public null|string $competitionSlug,
        public bool $suspicious = false,
        public null|string $skillTierName = null,
        public bool $rankingOptedOut = false,
        public null|string $competitionSeriesName = null,
        public null|string $competitionSeriesShortcut = null,
        public null|string $competitionSeriesSlug = null,
        // Name of the pair/team ($teamId), when its members gave it one
        public null|string $teamName = null,
        public null|string $playerAvatar = null,
        // What was predicted for this solo time when it was solved (docs/features/puzzle-intelligence/prediction-history.md),
        // null when it was not predicted - solo lists only
        public null|int $predictedSeconds = null,
        // An imported event result (docs/features/event-results-import/README.md "Gates"): the event's - nobody edits or
        // deletes it, its claimers release their spot instead
        public bool $importedFromEvent = false,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // An unfinished competition result: pieces placed when the round's time ran out, and the time spent - not a
        // solve (Query\CountsAsSolve), shown from step 2 of docs/features/competitions-management/unfinished-results-plan.md
        public null|int $piecesPlaced = null,
        public null|int $secondsSpent = null,
        // An unfinished result's total when they finished it afterwards - display only
        public null|int $finishedLaterSeconds = null,
        // People of an imported event result nobody has claimed yet - not in $players, shown as "+N"
        // (docs/features/event-results-import/README.md "Display"); pair/team lists only
        public int $anonymousCount = 0,
        // A relay team's result of this puzzle (docs/features/event-results-import/solo-and-relays.md §2): no time of its
        // own - the team's total of all the relay's puzzles, how many puzzles, and the round that ranks it
        public null|int $relayTotalSeconds = null,
        public int $relayPuzzleCount = 0,
        public null|string $relayRoundSlug = null,
        // An unfinished result's time limit (UnfinishedPace)
        public null|int $timeLimitSeconds = null,
        // Photos 2-5 of the result, in order (docs/features/result-photos.md) - shown only where the cover is: its owner
        /** @var list<string> */
        public array $extraPhotos = [],
        // Kept going into the round's extra time: the seconds the pieces were placed in (placedInSeconds())
        public null|int $keptGoingSeconds = null,
    ) {
    }

    /**
     * One of a relay team's results - shown as "Relay · N puzzles · total", linked to the event's round, never as relax
     */
    public function isRelay(): bool
    {
        return $this->relayTotalSeconds !== null;
    }

    /**
     * Pieces placed when a competition round's time ran out - shown with _unfinished_result_badge, never as relax
     */
    public function isUnfinished(): bool
    {
        return $this->piecesPlaced !== null;
    }

    /**
     * The seconds an unfinished result's pieces were placed in - its PPM and estimated finish: how long it kept going into
     * the extra time (docs/features/online-competitions/extra-time.md), else its time limit
     */
    public function placedInSeconds(): null|int
    {
        return $this->keptGoingSeconds ?? $this->timeLimitSeconds;
    }

    /**
     * A relax solve: no time, and no unfinished result either
     */
    public function isRelax(): bool
    {
        return $this->time === null && $this->piecesPlaced === null && $this->relayTotalSeconds === null;
    }

    /**
     * An unfinished result is not a solve (Query\CountsAsSolve).
     */
    public function isSolve(): bool
    {
        return $this->piecesPlaced === null;
    }

    /**
     * @param array{
     *     time_id: string,
     *     player_id: string,
     *     player_name: null|string,
     *     player_code: string,
     *     player_country: null|string,
     *     puzzle_id: string,
     *     puzzle_name: string,
     *     puzzle_alternative_names: string,
     *     manufacturer_name: string,
     *     puzzle_image: null|string,
     *     puzzle_image_ratio: null|string,
     *     time: null|int,
     *     pieces_count: int,
     *     comment: null|string,
     *     tracked_at: string,
     *     finished_puzzle_photo: null|string,
     *     puzzle_identification_number: null|string,
     *     team_id?: null|string,
     *     team_name?: null|string,
     *     player_avatar?: null|string,
     *     players?: null|string|array<Puzzler>,
     *     solved_times?: int,
     *     finished_at: null|string,
     *     finished_at_precision?: null|string,
     *     first_attempt: bool,
     *     unboxed: bool,
     *     is_private?: bool,
     *     competition_id: null|string,
     *     competition_name: null|string,
     *     competition_shortcut: null|string,
     *     competition_slug: null|string,
     *     competition_series_name: null|string,
     *     competition_series_shortcut: null|string,
     *     competition_series_slug: null|string,
     *     suspicious?: bool,
     *     skill_tier_name?: null|string,
     *     ranking_opted_out?: bool,
     *     predicted_seconds?: null|int,
     *     imported_from_event?: null|bool,
     *     pieces_placed?: null|int,
     *     seconds_spent?: null|int,
     *     finished_later_seconds?: null|int,
     *     time_limit_seconds?: null|int,
     *     kept_going_seconds?: null|int,
     *     anonymous_count?: null|int,
     *     relay_total_seconds?: null|int,
     *     relay_puzzle_count?: null|int,
     *     relay_round_slug?: null|string,
     *     extra_photos?: null|string,
     *     ...
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $players = null;

        if (is_array($row['players'] ?? null)) {
            $players = $row['players'];
        }

        if (is_string($row['players'] ?? null)) {
            $players = Puzzler::createPuzzlersFromJson($row['players']);
        }

        return new self(
            timeId: $row['time_id'],
            playerId: $row['player_id'],
            playerName: $row['player_name'],
            playerCode: strtoupper($row['player_code']),
            playerCountry: CountryCode::fromCode($row['player_country']),
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            puzzleAlternativeNames: PuzzleNames::fromJson($row['puzzle_alternative_names']),
            manufacturerName: $row['manufacturer_name'],
            piecesCount: $row['pieces_count'],
            time: $row['time'],
            puzzleImage: $row['puzzle_image'],
            puzzleImageRatio: $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
            comment: $row['comment'],
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            finishedPuzzlePhoto: $row['finished_puzzle_photo'],
            teamId: $row['team_id'] ?? null,
            players: $players,
            solvedTimes: $row['solved_times'] ?? 1,
            puzzleIdentificationNumber: $row['puzzle_identification_number'],
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            firstAttempt: $row['first_attempt'],
            unboxed: $row['unboxed'],
            isPrivate: $row['is_private'] ?? false,
            competitionId: $row['competition_id'],
            competitionShortcut: $row['competition_shortcut'],
            competitionName: $row['competition_name'],
            competitionSlug: $row['competition_slug'],
            competitionSeriesName: $row['competition_series_name'],
            competitionSeriesShortcut: $row['competition_series_shortcut'],
            competitionSeriesSlug: $row['competition_series_slug'],
            suspicious: $row['suspicious'] ?? false,
            skillTierName: $row['skill_tier_name'] ?? null,
            rankingOptedOut: $row['ranking_opted_out'] ?? false,
            teamName: $row['team_name'] ?? null,
            playerAvatar: $row['player_avatar'] ?? null,
            predictedSeconds: $row['predicted_seconds'] ?? null,
            importedFromEvent: ($row['imported_from_event'] ?? false) === true,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision'] ?? null),
            piecesPlaced: isset($row['pieces_placed']) ? (int) $row['pieces_placed'] : null,
            secondsSpent: isset($row['seconds_spent']) ? (int) $row['seconds_spent'] : null,
            finishedLaterSeconds: isset($row['finished_later_seconds']) ? (int) $row['finished_later_seconds'] : null,
            anonymousCount: isset($row['anonymous_count']) ? (int) $row['anonymous_count'] : 0,
            relayTotalSeconds: isset($row['relay_total_seconds']) ? (int) $row['relay_total_seconds'] : null,
            relayPuzzleCount: isset($row['relay_puzzle_count']) ? (int) $row['relay_puzzle_count'] : 0,
            relayRoundSlug: $row['relay_round_slug'] ?? null,
            timeLimitSeconds: isset($row['time_limit_seconds']) ? (int) $row['time_limit_seconds'] : null,
            extraPhotos: ResultPhotoPaths::fromJson($row['extra_photos'] ?? null),
            keptGoingSeconds: isset($row['kept_going_seconds']) ? (int) $row['kept_going_seconds'] : null,
        );
    }

    /**
     * An imported event result the player holds a spot of: "Remove from my profile" instead of Edit and Delete
     * (docs/features/event-results-import/README.md "Gates").
     */
    public function isReleasableBy(null|string $playerId): bool
    {
        if ($playerId === null || $this->importedFromEvent === false) {
            return false;
        }

        return $playerId === $this->playerId || Puzzler::listContainsPlayer($this->players, $playerId);
    }

    /**
     * Whoever tracked the time and every registered group member may edit it,
     * mirroring PuzzleSolvingTime::canBeModifiedBy().
     */
    public function isEditableBy(null|string $playerId): bool
    {
        if ($playerId === null || $this->importedFromEvent) {
            return false;
        }

        return $playerId === $this->playerId || Puzzler::listContainsPlayer($this->players, $playerId);
    }
}
