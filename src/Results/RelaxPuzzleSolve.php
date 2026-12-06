<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlingType;

/**
 * A relax solve on the puzzle page (docs/features/relax-solves.md "Puzzle page, who solved it relaxed"): solved, no time,
 * so never ranked - the "Solved in relax mode" list after the leaderboard. Its own type on purpose, like
 * UnfinishedPuzzleResult: it has no time, so it can never reach the ranked pipeline.
 *
 * The property names are the ones the leaderboard partials read (`players`, `teamId`, `teamName`, `timeId`). A solo solve
 * has its player as the one element of $players.
 */
readonly final class RelaxPuzzleSolve
{
    public function __construct(
        public string $timeId,
        public string $puzzleId,
        public PuzzlingType $puzzlingType,
        // Whoever tracked it; null for an imported event result nobody has claimed yet
        public null|string $addedByPlayerId,
        /** @var list<Puzzler> */
        public array $players,
        public null|DateTimeImmutable $finishedAt,
        public DateTimeImmutable $trackedAt,
        public bool $firstAttempt,
        public bool $unboxed,
        public bool $hasPhoto,
        public null|string $teamId = null,
        public null|string $teamName = null,
        public DatePrecision $datePrecision = DatePrecision::Day,
    ) {
    }

    /**
     * @param array{
     *     time_id: string,
     *     puzzle_id: string,
     *     puzzling_type: string,
     *     player_id: null|string,
     *     players: string,
     *     finished_at: null|string,
     *     finished_at_precision: null|string,
     *     tracked_at: string,
     *     first_attempt: bool,
     *     unboxed: bool,
     *     has_photo: bool,
     *     team_id: null|string,
     *     team_name: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            timeId: $row['time_id'],
            puzzleId: $row['puzzle_id'],
            puzzlingType: PuzzlingType::from($row['puzzling_type']),
            addedByPlayerId: $row['player_id'],
            players: array_values(Puzzler::createPuzzlersFromJson($row['players'])),
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            firstAttempt: $row['first_attempt'],
            unboxed: $row['unboxed'],
            hasPhoto: $row['has_photo'],
            teamId: $row['puzzling_type'] === PuzzlingType::Solo->value ? null : $row['team_id'],
            teamName: $row['team_name'],
            datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
        );
    }

    public function isSolo(): bool
    {
        return $this->puzzlingType === PuzzlingType::Solo;
    }

    public function containsPlayer(null|string $playerId): bool
    {
        return $playerId !== null && Puzzler::listContainsPlayer($this->players, $playerId);
    }

    /**
     * Nobody of an imported event result has claimed a spot yet - the people cell shows the team's name instead
     */
    public function nobodyClaimed(): bool
    {
        foreach ($this->players as $player) {
            if ($player->anonymousSlot === null) {
                return false;
            }
        }

        return $this->players !== [];
    }
}
