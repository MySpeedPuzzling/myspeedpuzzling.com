<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;

/**
 * Everything a hidden result is released with (docs/features/hidden-results.md §2, §15): the explicit fields of the add
 * message plus the form's "after the result" steps - never a serialised PHP message, so a row survives weeks of
 * deploys. Built and read only here, versioned (`v`). A new parameter of an add message fails
 * HiddenResultPayloadParityTest until it is carried here (or listed there with a reason).
 *
 * The puzzle is the row's own column (a merge repoints it), the id is the row's (the future result's id), the player is
 * the row's tracker.
 */
readonly final class HiddenResultPayload
{
    public const int VERSION = 1;

    // The photo row's order: the form's own photo (the cover) or one of $photos by its index
    public const string REF_COVER = 'cover';
    public const string REF_PHOTO_PREFIX = 'photo:';

    /**
     * @param list<string> $groupPlayers the form's `group_players[]`, as sent
     * @param null|list<string> $photoRefs the photo row as the player left it (REF_COVER / REF_PHOTO_PREFIX + index);
     *                                     null = the form did not show the photo row
     * @param list<HiddenResultPhoto> $photos photos 2-5 that came through the background upload
     * @param array<string, string> $customValues the player's own fields, field id => value as typed
     */
    public function __construct(
        public HiddenResultKind $kind,
        // Finished: the time ("1:02:03"); unfinished: the total when they finished afterwards; relax: null
        public null|string $time,
        public null|string $comment,
        public array $groupPlayers,
        public null|DateTimeImmutable $finishedAt,
        public bool $firstAttempt = false,
        public bool $unboxed = false,
        public null|string $teamName = null,
        public null|string $competitionId = null,
        public null|string $seriesId = null,
        public null|string $roundId = null,
        public FirstTryResolution $firstTryResolution = FirstTryResolution::None,
        public SolvingTimeSource $createdVia = SolvingTimeSource::Form,
        public bool $duplicateConfirmed = false,
        public null|int $paceConfirmedExpectedSeconds = null,
        public null|int $piecesPlaced = null,
        public null|int $timeLimitMinutes = null,
        public null|HiddenResultPhoto $cover = null,
        public null|array $photoRefs = null,
        public array $photos = [],
        public null|bool $photosPublic = null,
        public array $customValues = [],
        // Unfinished: how long the official entry it comes from kept going into the round's extra time
        // (AddUnfinishedPuzzleSolvingTime::$keptGoingSeconds) - older payloads have no key, read as null
        public null|int $keptGoingSeconds = null,
    ) {
    }

    /**
     * The payload of an add message built exactly as a public save would send it (API v1, docs/features/hidden-results.md
     * §4): every field it carries, so the release dispatches the same message again. The photo, the stopwatch and the
     * ids are not part of it (the API sends none of them; HiddenResultPayloadParityTest lists them as given at the
     * release).
     */
    public static function fromAddMessage(AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $message): self
    {
        $unfinished = $message instanceof AddUnfinishedPuzzleSolvingTime;

        return new self(
            kind: $unfinished ? HiddenResultKind::Unfinished : HiddenResultKind::Finished,
            time: $unfinished ? $message->totalTime : $message->time,
            comment: $message->comment,
            groupPlayers: array_values($message->groupPlayers),
            finishedAt: $message->finishedAt,
            firstAttempt: $message->firstAttempt,
            unboxed: $message->unboxed,
            teamName: $message->teamName,
            competitionId: $message->competitionId,
            seriesId: $message->seriesId,
            roundId: $message->roundId,
            firstTryResolution: $message->firstTryResolution,
            createdVia: $message->createdVia ?? SolvingTimeSource::Form,
            duplicateConfirmed: $unfinished === false && $message->duplicateConfirmed,
            paceConfirmedExpectedSeconds: $unfinished ? null : $message->paceConfirmedExpectedSeconds,
            piecesPlaced: $unfinished ? $message->piecesPlaced : null,
            timeLimitMinutes: $unfinished ? $message->timeLimitMinutes : null,
            keptGoingSeconds: $unfinished ? $message->keptGoingSeconds : null,
        );
    }

    /**
     * The stored photos - filled in by SaveHiddenResultHandler once they are copied.
     *
     * @param null|list<string> $photoRefs
     * @param list<HiddenResultPhoto> $photos
     */
    public function withPhotos(null|HiddenResultPhoto $cover, null|array $photoRefs, array $photos): self
    {
        return $this->copy(['cover' => $cover, 'photoRefs' => $photoRefs, 'photos' => $photos]);
    }

    /**
     * The "Show to others" switch the release applies to the photos (null = the form did not send it)
     */
    public function withPhotosPublic(null|bool $photosPublic): self
    {
        return $this->copy(['photosPublic' => $photosPublic]);
    }

    /**
     * "Show it as not a first try" (a first try taken meanwhile).
     */
    public function withoutFirstTry(): self
    {
        return $this->copy(['firstAttempt' => false, 'firstTryResolution' => FirstTryResolution::None]);
    }

    /**
     * "Edit" of a waiting result (docs/features/hidden-results.md §17): the values the tracker may change - the time
     * (finished) or the pieces placed + total (unfinished), the day, the comment, first try, unboxed. Who puzzled, the
     * event link, the photos and the custom values stay. An answer given for the old values goes: the pace confirmation
     * when the time changed, "saved twice on purpose" when the time or the day changed, the first-try resolution when
     * it is no first try any more. A relax result has no time, pieces, first try or unboxed.
     */
    public function withValues(
        null|string $time,
        null|int $piecesPlaced,
        null|DateTimeImmutable $finishedAt,
        null|string $comment,
        bool $firstAttempt,
        bool $unboxed,
    ): self {
        $relax = $this->kind === HiddenResultKind::Relax;
        $unfinished = $this->kind === HiddenResultKind::Unfinished;
        $time = $relax ? null : $time;
        $firstAttempt = $relax === false && $firstAttempt;
        $timeChanged = self::secondsOf($time) !== self::secondsOf($this->time);
        $dayChanged = $finishedAt?->format('Y-m-d') !== $this->finishedAt?->format('Y-m-d');

        return $this->copy([
            'time' => $time,
            'piecesPlaced' => $unfinished ? $piecesPlaced : null,
            'finishedAt' => $finishedAt,
            'comment' => $comment,
            'firstAttempt' => $firstAttempt,
            'unboxed' => $relax ? $this->unboxed : $unboxed,
            'firstTryResolution' => $firstAttempt ? $this->firstTryResolution : FirstTryResolution::None,
            'paceConfirmedExpectedSeconds' => $timeChanged ? null : $this->paceConfirmedExpectedSeconds,
            'duplicateConfirmed' => $timeChanged || $dayChanged ? false : $this->duplicateConfirmed,
        ]);
    }

    /**
     * Seconds of a stored time ("1:02:03" / "02:03") - null for none or a shape it can not read
     */
    public static function secondsOf(null|string $time): null|int
    {
        if ($time === null || preg_match('/^(\d{1,4}):(\d{1,2})(?::(\d{1,2}))?$/', $time, $parts) !== 1) {
            return null;
        }

        return isset($parts[3])
            ? (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (int) $parts[3]
            : (int) $parts[1] * 60 + (int) $parts[2];
    }

    /**
     * Every private object the row keeps.
     *
     * @return list<string>
     */
    public function storedPaths(): array
    {
        $paths = $this->cover !== null ? [$this->cover->path] : [];

        foreach ($this->photos as $photo) {
            $paths[] = $photo->path;
        }

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'kind' => $this->kind->value,
            'time' => $this->time,
            'comment' => $this->comment,
            'group_players' => $this->groupPlayers,
            'finished_at' => $this->finishedAt?->format(DATE_ATOM),
            'first_attempt' => $this->firstAttempt,
            'unboxed' => $this->unboxed,
            'team_name' => $this->teamName,
            'competition_id' => $this->competitionId,
            'series_id' => $this->seriesId,
            'round_id' => $this->roundId,
            'first_try_resolution' => $this->firstTryResolution->value,
            'created_via' => $this->createdVia->value,
            'duplicate_confirmed' => $this->duplicateConfirmed,
            'pace_confirmed_expected_seconds' => $this->paceConfirmedExpectedSeconds,
            'pieces_placed' => $this->piecesPlaced,
            'time_limit_minutes' => $this->timeLimitMinutes,
            'cover' => $this->cover?->toArray(),
            'photo_refs' => $this->photoRefs,
            'photos' => array_map(static fn (HiddenResultPhoto $photo): array => $photo->toArray(), $this->photos),
            'photos_public' => $this->photosPublic,
            'custom_values' => $this->customValues === [] ? new \stdClass() : $this->customValues,
            'kept_going_seconds' => $this->keptGoingSeconds,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $version = $data['v'] ?? null;

        if ($version !== self::VERSION) {
            throw new \UnexpectedValueException('Unknown hidden result payload version: ' . (is_scalar($version) ? (string) $version : get_debug_type($version)));
        }

        $finishedAt = self::string($data, 'finished_at');
        $photos = [];

        foreach (is_array($data['photos'] ?? null) ? $data['photos'] : [] as $photo) {
            $photo = HiddenResultPhoto::fromArray($photo);

            if ($photo !== null) {
                $photos[] = $photo;
            }
        }

        $photoRefs = null;

        if (is_array($data['photo_refs'] ?? null)) {
            $photoRefs = array_values(array_filter($data['photo_refs'], is_string(...)));
        }

        $customValues = [];

        foreach (is_array($data['custom_values'] ?? null) ? $data['custom_values'] : [] as $fieldId => $value) {
            if (is_string($fieldId) && is_string($value)) {
                $customValues[$fieldId] = $value;
            }
        }

        return new self(
            kind: HiddenResultKind::from(self::string($data, 'kind') ?? ''),
            time: self::string($data, 'time'),
            comment: self::string($data, 'comment'),
            groupPlayers: array_values(array_filter(is_array($data['group_players'] ?? null) ? $data['group_players'] : [], is_string(...))),
            finishedAt: $finishedAt !== null ? new DateTimeImmutable($finishedAt) : null,
            firstAttempt: ($data['first_attempt'] ?? false) === true,
            unboxed: ($data['unboxed'] ?? false) === true,
            teamName: self::string($data, 'team_name'),
            competitionId: self::string($data, 'competition_id'),
            seriesId: self::string($data, 'series_id'),
            roundId: self::string($data, 'round_id'),
            firstTryResolution: FirstTryResolution::tryFrom(self::string($data, 'first_try_resolution') ?? '') ?? FirstTryResolution::None,
            createdVia: SolvingTimeSource::tryFrom(self::string($data, 'created_via') ?? '') ?? SolvingTimeSource::Form,
            duplicateConfirmed: ($data['duplicate_confirmed'] ?? false) === true,
            paceConfirmedExpectedSeconds: self::int($data, 'pace_confirmed_expected_seconds'),
            piecesPlaced: self::int($data, 'pieces_placed'),
            timeLimitMinutes: self::int($data, 'time_limit_minutes'),
            cover: HiddenResultPhoto::fromArray($data['cover'] ?? null),
            photoRefs: $photoRefs,
            photos: $photos,
            photosPublic: is_bool($data['photos_public'] ?? null) ? $data['photos_public'] : null,
            customValues: $customValues,
            keptGoingSeconds: self::int($data, 'kept_going_seconds'),
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function copy(array $changes): self
    {
        $values = [
            'kind' => $this->kind,
            'time' => $this->time,
            'comment' => $this->comment,
            'groupPlayers' => $this->groupPlayers,
            'finishedAt' => $this->finishedAt,
            'firstAttempt' => $this->firstAttempt,
            'unboxed' => $this->unboxed,
            'teamName' => $this->teamName,
            'competitionId' => $this->competitionId,
            'seriesId' => $this->seriesId,
            'roundId' => $this->roundId,
            'firstTryResolution' => $this->firstTryResolution,
            'createdVia' => $this->createdVia,
            'duplicateConfirmed' => $this->duplicateConfirmed,
            'paceConfirmedExpectedSeconds' => $this->paceConfirmedExpectedSeconds,
            'piecesPlaced' => $this->piecesPlaced,
            'timeLimitMinutes' => $this->timeLimitMinutes,
            'cover' => $this->cover,
            'photoRefs' => $this->photoRefs,
            'photos' => $this->photos,
            'photosPublic' => $this->photosPublic,
            'customValues' => $this->customValues,
            'keptGoingSeconds' => $this->keptGoingSeconds,
        ];

        /** @phpstan-ignore argument.type */
        return new self(...array_merge($values, $changes));
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key): null|string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : null;
    }

    /**
     * @param array<mixed> $data
     */
    private static function int(array $data, string $key): null|int
    {
        return is_int($data[$key] ?? null) ? $data[$key] : null;
    }
}
