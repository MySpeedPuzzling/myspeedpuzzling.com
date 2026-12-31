<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\HiddenResultFailure;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * A row of the "Hidden for now" block (docs/features/hidden-results.md §6) - its tracker's (actions) or one a
 * registered co-puzzler is in (read-only). Named fields only: no custom value, no photo key, nothing of the payload a
 * co-puzzler would not see on the result itself.
 */
readonly final class HiddenResultRow
{
    public function __construct(
        public string $id,
        public bool $isTracker,
        public string $trackerName,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $puzzleImage,
        public null|string $manufacturerName,
        public HiddenResultKind $kind,
        public null|string $time,
        public null|int $piecesPlaced,
        public bool $firstAttempt,
        public int $groupSize,
        // The moment it is shown: the round's start as stored now, else the time chosen
        public DateTimeImmutable $releaseAt,
        // The zone the moment is shown in: the round's own, else the one it was chosen in
        public string $timezone,
        public null|string $roundId,
        public null|string $roundName,
        public null|string $competitionName,
        public HiddenResultStatus $status,
        public null|HiddenResultFailure $failure,
        // A competition keeps the puzzle secret from the viewer now: no name, brand or picture
        public bool $secretPuzzle = false,
        // A secret puzzle the viewer sees (docs/features/hidden-results.md §8): shown no earlier than its reveal, which
        // comes after the moment chosen (or has no moment yet) - "Hidden until the puzzle is revealed"
        public bool $waitsForReveal = false,
        // That reveal's moment and the zone of its round - null for a manual or stopwatch reveal
        public null|DateTimeImmutable $revealsAt = null,
        public null|string $revealTimezone = null,
        // The day it was solved, as typed (read only for the puzzle page's "My attempts" row)
        public null|DateTimeImmutable $finishedAt = null,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $roundGeneratedName = null,
        // The time limit of an unfinished result, as typed
        public null|int $timeLimitSeconds = null,
    ) {
    }

    /**
     * The puzzle is still secret, and the viewer sees it: never for a row withSecretPuzzle() masked - the reveal's
     * moment would name the round.
     */
    public function withPendingReveal(PuzzleNotRevealedYet $reveal): self
    {
        if ($this->secretPuzzle || HiddenUntil::waitsForReveal($this->releaseAt, $reveal->revealsAt) === false) {
            return $this;
        }

        return new self(
            id: $this->id,
            isTracker: $this->isTracker,
            trackerName: $this->trackerName,
            puzzleId: $this->puzzleId,
            puzzleName: $this->puzzleName,
            piecesCount: $this->piecesCount,
            puzzleImage: $this->puzzleImage,
            manufacturerName: $this->manufacturerName,
            kind: $this->kind,
            time: $this->time,
            piecesPlaced: $this->piecesPlaced,
            firstAttempt: $this->firstAttempt,
            groupSize: $this->groupSize,
            releaseAt: $this->releaseAt,
            timezone: $this->timezone,
            roundId: $this->roundId,
            roundName: $this->roundName,
            roundGeneratedName: $this->roundGeneratedName,
            competitionName: $this->competitionName,
            status: $this->status,
            failure: $this->failure,
            secretPuzzle: false,
            waitsForReveal: true,
            revealsAt: $reveal->revealsAt,
            revealTimezone: $reveal->timezone,
            finishedAt: $this->finishedAt,
            timeLimitSeconds: $this->timeLimitSeconds,
        );
    }

    public function withSecretPuzzle(): self
    {
        return new self(
            id: $this->id,
            isTracker: $this->isTracker,
            trackerName: $this->trackerName,
            puzzleId: $this->puzzleId,
            puzzleName: '',
            piecesCount: $this->piecesCount,
            puzzleImage: null,
            manufacturerName: null,
            kind: $this->kind,
            time: $this->time,
            piecesPlaced: $this->piecesPlaced,
            firstAttempt: $this->firstAttempt,
            groupSize: $this->groupSize,
            releaseAt: $this->releaseAt,
            timezone: $this->timezone,
            roundId: $this->roundId,
            roundName: $this->roundName,
            roundGeneratedName: $this->roundGeneratedName,
            competitionName: $this->competitionName,
            status: $this->status,
            failure: $this->failure,
            secretPuzzle: true,
            finishedAt: $this->finishedAt,
            timeLimitSeconds: $this->timeLimitSeconds,
        );
    }

    /**
     * @param array{id: string, player_id: string, tracker_name: null|string, tracker_code: string, tracker_private: bool, puzzle_id: string, puzzle_name: string, pieces_count: int, puzzle_image: null|string, manufacturer_name: null|string, kind: string, time: null|string, pieces_placed: null|int|string, time_limit_minutes: null|int|string, first_attempt: null|bool, group_size: int|string, release_at: string, timezone: null|string, round_id: null|string, round_name: null|string, round_generated_name?: null|string, competition_name: null|string, round_timezone: null|string, status: string, failure: null|string, finished_at?: null|string, ...} $row
     */
    public static function fromDatabaseRow(array $row, string $viewerPlayerId): self
    {
        $isTracker = strtolower($row['player_id']) === strtolower($viewerPlayerId);
        $roundZone = $row['round_timezone'];

        return new self(
            id: $row['id'],
            isTracker: $isTracker,
            trackerName: $row['tracker_private'] && $isTracker === false ? '' : PlayerDisplayName::of($row['tracker_name'], $row['tracker_code']),
            puzzleId: $row['puzzle_id'],
            puzzleName: $row['puzzle_name'],
            piecesCount: $row['pieces_count'],
            puzzleImage: $row['puzzle_image'],
            manufacturerName: $row['manufacturer_name'],
            kind: HiddenResultKind::from($row['kind']),
            time: $row['time'],
            piecesPlaced: $row['pieces_placed'] !== null ? (int) $row['pieces_placed'] : null,
            firstAttempt: $row['first_attempt'] === true,
            groupSize: (int) $row['group_size'],
            releaseAt: new DateTimeImmutable($row['release_at'], new DateTimeZone('UTC')),
            timezone: $roundZone ?? $row['timezone'] ?? 'UTC',
            roundId: $row['round_id'],
            roundName: $row['round_name'],
            roundGeneratedName: GeneratedRoundName::fromJson($row['round_generated_name'] ?? null),
            competitionName: $row['competition_name'],
            status: HiddenResultStatus::from($row['status']),
            failure: $row['failure'] !== null ? HiddenResultFailure::tryFrom($row['failure']) : null,
            finishedAt: self::dayOf($row['finished_at'] ?? null),
            timeLimitSeconds: $row['time_limit_minutes'] !== null ? (int) $row['time_limit_minutes'] * 60 : null,
        );
    }

    /**
     * The stored day (DATE_ATOM) - null when absent or not readable (a row is never broken by it)
     */
    private static function dayOf(null|string $value): null|DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The stored time in seconds ("1:02:03" / "02:03") - null for none, or a shape it can not read
     */
    public function seconds(): null|int
    {
        $seconds = HiddenResultPayload::secondsOf($this->time);

        return $seconds !== null && $seconds > 0 ? $seconds : null;
    }

    /**
     * A time, not an unfinished result or a relax solve
     */
    public function hasTime(): bool
    {
        return $this->kind === HiddenResultKind::Finished && $this->seconds() !== null;
    }

    public function needsAttention(): bool
    {
        return $this->status === HiddenResultStatus::NeedsAttention;
    }

    public function firstTryTaken(): bool
    {
        return $this->failure === HiddenResultFailure::FirstTryTaken;
    }
}
