<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;

readonly final class PuzzleSolver
{
    public function __construct(
        public string $timeId,
        public string $puzzleId,
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public null|CountryCode $playerCountry,
        public int $time,
        public null|DateTimeImmutable $finishedAt,
        public DateTimeImmutable $trackedAt,
        public bool $firstAttempt,
        public bool $unboxed,
        public bool $isPrivate,
        public null|string $competitionId,
        public null|string $competitionShortcut,
        public null|string $competitionName,
        public null|string $competitionSlug,
        public null|string $skillTierName = null,
        public bool $rankingOptedOut = false,
        public null|string $competitionSeriesName = null,
        public null|string $competitionSeriesShortcut = null,
        public null|string $competitionSeriesSlug = null,
        public null|string $playerAvatar = null,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // A single person's result imported from an event and claimed by this player (solo-and-relays.md §1): the
        // event's - released, never edited (PuzzleSolvingTime::canBeModifiedBy())
        public bool $importedFromEvent = false,
        // A cover photo is stored: only such a row may get the leaderboard's camera (docs/features/result-photos.md "As
        // built: phase 3" - whether the viewer sees it is asked for the rows shown, GetResultPhotoCounts)
        public bool $hasCover = false,
    ) {
    }

    /**
     * @param array{
     *     time_id: string,
     *     puzzle_id: string,
     *     player_id: string,
     *     player_name: null|string,
     *     player_code: string,
     *     player_country: null|string,
     *     time: int,
     *     finished_at: null|string,
     *     finished_at_precision: null|string,
     *     tracked_at: string,
     *     first_attempt: bool,
     *     unboxed: bool,
     *     is_private: bool,
     *     competition_id: null|string,
     *     competition_shortcut: null|string,
     *     competition_name: null|string,
     *     competition_slug: null|string,
     *     competition_series_name: null|string,
     *     competition_series_shortcut: null|string,
     *     competition_series_slug: null|string,
     *     skill_tier_name?: null|string,
     *     ranking_opted_out?: bool,
     *     player_avatar?: null|string,
     *     imported_from_event?: null|bool,
     *     has_cover?: bool,
     *     ...
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            timeId: $row['time_id'],
            puzzleId: $row['puzzle_id'],
            playerId: $row['player_id'],
            playerName: $row['player_name'],
            playerCode: strtoupper($row['player_code']),
            playerCountry: CountryCode::fromCode($row['player_country']),
            time: $row['time'],
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            firstAttempt: $row['first_attempt'],
            unboxed: $row['unboxed'],
            isPrivate: $row['is_private'],
            competitionId: $row['competition_id'],
            competitionShortcut: $row['competition_shortcut'],
            competitionName: $row['competition_name'],
            competitionSlug: $row['competition_slug'],
            competitionSeriesName: $row['competition_series_name'],
            competitionSeriesShortcut: $row['competition_series_shortcut'],
            competitionSeriesSlug: $row['competition_series_slug'],
            skillTierName: $row['skill_tier_name'] ?? null,
            rankingOptedOut: $row['ranking_opted_out'] ?? false,
            playerAvatar: $row['player_avatar'] ?? null,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
            importedFromEvent: ($row['imported_from_event'] ?? false) === true,
            hasCover: ($row['has_cover'] ?? false) === true,
        );
    }

    public function isEditableBy(null|string $playerId): bool
    {
        return $playerId !== null && $this->importedFromEvent === false && $playerId === $this->playerId;
    }
}
