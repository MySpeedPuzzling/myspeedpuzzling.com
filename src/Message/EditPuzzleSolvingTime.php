<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\FormData\EditPuzzleSolvingTimeFormData;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;

readonly final class EditPuzzleSolvingTime
{
    public function __construct(
        public string $currentUserId,
        public string $puzzleSolvingTimeId,
        public null|string $competitionId,
        public null|string $time,
        public null|string $comment,
        /** @var array<string> */
        public array $groupPlayers,
        public null|DateTimeImmutable $finishedAt,
        public null|UploadedFile $finishedPuzzlesPhoto,
        public bool $firstAttempt,
        public bool $unboxed,
        // Names the pair/team of $groupPlayers when it has no name yet
        public null|string $teamName = null,
        // Answer to a first try the group already has (docs/features/first-try-integrity.md)
        public FirstTryResolution $firstTryResolution = FirstTryResolution::None,
        // The player was told the same time from the same day is saved already and said it is another solve
        // (docs/features/duplicate-results.md, Layer 2) - recorded as `saved_anyway` with the edit
        public bool $duplicateConfirmed = false,
        // The puzzle the result belongs to - another one than now moves it there (tracker only,
        // docs/features/duplicate-results.md, Layer 4). Null = the puzzle stays
        public null|string $puzzleId = null,
        // The form asked about the time (far off the player's own times) and the player answered "Yes, it's right"
        // (docs/features/suspicious-time-review.md, "Catch it while typing"): the time the form compared it with -
        // stored with the edit as a SuspiciousTimeConfirmation. Null = not asked
        public null|int $paceConfirmedExpectedSeconds = null,
        // A series pick (docs/features/events-page/high-frequency-series.md): MySpeedPuzzling finds the edition again
        // on every save. Only when competitionId is null - an explicit link wins
        public null|string $seriesId = null,
        // What the browser read from the finish photo before it shrank it (BrowserImageSummary) - stored when the photo
        // that arrived has no EXIF of its own (docs/features/upload-image-metadata.md)
        public null|UploadedImageMetadata $finishedPuzzlesPhotoBrowserMetadata = null,
        // The result is unfinished and becomes a finished (or relax) one - its pieces placed go
        // (docs/features/competitions-management/unfinished-results-plan.md, step 3). Without it an unfinished result is
        // refused (UnfinishedResultNeedsItsOwnEdit): it is edited through EditUnfinishedPuzzleSolvingTime
        public bool $endsUnfinishedResult = false,
        // One of many results changed at once (ChangeWhoSolvedResults): whoever joins them is told once for all of them.
        // Only of a result nobody but the editor was on - the others are told about their own result as always
        public bool $othersToldTogether = false,
    ) {
    }

    /**
     * The stored result with other people on it - everything else exactly as it is saved.
     *
     * @param list<string> $groupPlayers
     */
    public static function whoSolvedStored(
        string $userId,
        SolvedPuzzleDetail $time,
        array $groupPlayers,
        null|string $teamName = null,
        bool $othersToldTogether = false,
    ): self {
        $competitionPick = CompetitionPick::ofTime($time->competitionId, $time->seriesPickId, $time->competitionIsEdition);

        return new self(
            currentUserId: $userId,
            puzzleSolvingTimeId: $time->timeId,
            competitionId: $competitionPick?->competitionId(),
            time: $time->time !== null ? new SolvingTime($time->time)->toTimeString() : null,
            comment: $time->comment,
            groupPlayers: $groupPlayers,
            finishedAt: $time->finishedAt,
            finishedPuzzlesPhoto: null,
            firstAttempt: $time->firstAttempt,
            unboxed: $time->unboxed,
            teamName: $teamName,
            puzzleId: $time->puzzleId,
            seriesId: $competitionPick?->seriesId(),
            othersToldTogether: $othersToldTogether,
        );
    }

    /**
     * @param array<string> $groupPlayers
     */
    public static function fromFormData(
        string $userId,
        string $timeId,
        array $groupPlayers,
        EditPuzzleSolvingTimeFormData $formData,
        null|string $teamName = null,
        FirstTryResolution $firstTryResolution = FirstTryResolution::None,
        bool $duplicateConfirmed = false,
        null|int $paceConfirmedExpectedSeconds = null,
        bool $endsUnfinishedResult = false,
    ): self {
        // `<uuid>` / `edition:<uuid>` link the competition explicitly, `series:<uuid>` is a series pick
        $competitionPick = CompetitionPick::tryFrom($formData->competition);

        return new self(
            currentUserId: $userId,
            puzzleSolvingTimeId: $timeId,
            competitionId: $competitionPick?->competitionId(),
            time: $formData->mode === PuzzleAddMode::Relax ? null : $formData->getTimeAsString(),
            comment: $formData->comment,
            groupPlayers: $groupPlayers,
            finishedAt: $formData->finishedAt,
            finishedPuzzlesPhoto: $formData->finishedPuzzlesPhoto,
            firstAttempt: $formData->firstAttempt,
            unboxed: $formData->unboxed,
            teamName: $teamName,
            firstTryResolution: $firstTryResolution,
            duplicateConfirmed: $duplicateConfirmed,
            puzzleId: $formData->puzzle,
            paceConfirmedExpectedSeconds: $paceConfirmedExpectedSeconds,
            seriesId: $competitionPick?->seriesId(),
            finishedPuzzlesPhotoBrowserMetadata: $formData->finishedPuzzlesPhotoBrowserMetadata,
            endsUnfinishedResult: $endsUnfinishedResult,
        );
    }
}
