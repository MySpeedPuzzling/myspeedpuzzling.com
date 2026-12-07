<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\Puzzler;

readonly final class PuzzleSolversGroup
{
    public function __construct(
        public string $timeId,
        // Whoever tracked the time - the only player allowed to edit or delete it
        // (EditTimeController, EditPuzzleSolvingTimeHandler), even though every
        // member of the group sees it among their own attempts. Null for an imported event result nobody has
        // claimed yet (docs/features/event-results-import/README.md)
        public null|string $addedByPlayerId,
        public null|string $teamId,
        public null|int $time,
        /** @var array<Puzzler> */
        public array $players,
        public null|DateTimeImmutable $finishedAt,
        public DateTimeImmutable $trackedAt,
        public bool $firstAttempt,
        public bool $unboxed,
        public null|string $competitionId,
        public null|string $competitionShortcut,
        public null|string $competitionName,
        public null|string $competitionSlug,
        public null|string $competitionSeriesName = null,
        public null|string $competitionSeriesShortcut = null,
        public null|string $competitionSeriesSlug = null,
        // Name of the pair/team ($teamId), when its members gave it one
        public null|string $teamName = null,
        // An imported event result (docs/features/event-results-import/README.md "Gates"): the event's - nobody edits or
        // deletes it, its claimers release their spot instead
        public bool $importedFromEvent = false,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // A cover photo is stored: only such a row may get the leaderboard's camera (docs/features/result-photos.md "As
        // built: phase 3" - whether the viewer sees it is asked for the rows shown, GetResultPhotoCounts)
        public bool $hasCover = false,
    ) {
    }

    /**
     * @param array{
     *     time_id: string,
     *     player_id: null|string,
     *     puzzle_id: string,
     *     time: int,
     *     comment: null|string,
     *     team_id: null|string,
     *     players: string,
     *     finished_at: null|string,
     *     finished_at_precision: null|string,
     *     tracked_at: string,
     *     first_attempt: bool,
     *     unboxed: bool,
     *     competition_id: null|string,
     *     competition_shortcut: null|string,
     *     competition_name: null|string,
     *     competition_slug: null|string,
     *     competition_series_name: null|string,
     *     competition_series_shortcut: null|string,
     *     competition_series_slug: null|string,
     *     team_name?: null|string,
     *     imported_from_event?: null|bool,
     *     has_cover?: bool,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $players = Puzzler::createPuzzlersFromJson($row['players']);

        return new self(
            timeId: $row['time_id'],
            addedByPlayerId: $row['player_id'],
            teamId: $row['team_id'],
            time: $row['time'],
            players: $players,
            finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
            trackedAt: new DateTimeImmutable($row['tracked_at']),
            firstAttempt: $row['first_attempt'],
            unboxed: $row['unboxed'],
            competitionId: $row['competition_id'],
            competitionShortcut: $row['competition_shortcut'],
            competitionName: $row['competition_name'],
            competitionSlug: $row['competition_slug'],
            competitionSeriesName: $row['competition_series_name'],
            competitionSeriesShortcut: $row['competition_series_shortcut'],
            competitionSeriesSlug: $row['competition_series_slug'],
            teamName: $row['team_name'] ?? null,
            importedFromEvent: ($row['imported_from_event'] ?? false) === true,
            datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
            hasCover: ($row['has_cover'] ?? false) === true,
        );
    }

    public function containsPlayer(null|string $playerId): bool
    {
        if ($playerId !== null) {
            foreach ($this->players as $puzzler) {
                if ($puzzler->playerId === $playerId) {
                    return true;
                }
            }
        }

        return false;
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

        return $playerId === $this->addedByPlayerId || $this->containsPlayer($playerId);
    }
}
