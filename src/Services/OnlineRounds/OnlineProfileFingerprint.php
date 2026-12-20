<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Repository\SolvingTimeCustomValuesRepository;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * What an online result on the profile looks like now (docs/features/online-competitions/venue-parts.md §1 "The result
 * goes to the profile", "Untouched"): AddOnlineResultToProfileHandler stores it after each of its own writes
 * (OnlineProfileResult::$fingerprint) and follows the official result only while the result still has it. Read from the
 * stored row, never from what was sent - the add handlers normalise the team and the day.
 *
 * A shown result: its tracker, puzzle, time, pieces, comment, day, unboxed, team (TeamComposition), event link (event, series),
 * cover and photos 2-5, and whether anybody keeps own fields on it (any row - a teammate's too: the handler sets none).
 * Not part of it: first try (the window's answer, edited by the handler - and by the first-try rules of other results),
 * "Show to others" (OnlineProfileResult::$photosPublic) and what the site keeps on the row by itself (round link,
 * predictions, the time verification's mark). A collection holds puzzles, not results: nothing of one is on a result
 * (a To do list's `done_by_result_id` is set by the site, never by a person).
 *
 * A result still hidden: everything its payload holds that its owner may change or that the release replays (time,
 * pieces, day, comment, first try, unboxed, the people as sent, event link, photos, own fields).
 */
readonly final class OnlineProfileFingerprint
{
    public function __construct(
        private ResultPhotoRepository $resultPhotoRepository,
        private SolvingTimeCustomValuesRepository $customValuesRepository,
    ) {
    }

    public function ofTime(PuzzleSolvingTime $time): string
    {
        return self::hash([
            'shown',
            $time->player?->id->toString(),
            $time->puzzle->id->toString(),
            $time->secondsToSolve,
            $time->piecesPlaced,
            $time->comment,
            $time->finishedAt?->format('Y-m-d H:i:s'),
            $time->unboxed,
            $time->team !== null ? TeamComposition::fromGroup($time->team)->key : null,
            $time->competition?->id->toString(),
            $time->competitionSeries?->id->toString(),
            $time->finishedPuzzlePhoto,
            array_map(static fn ($photo): string => $photo->id->toString(), $this->resultPhotoRepository->ofSolvingTime($time)),
            count($this->customValuesRepository->ofSolvingTime($time)),
        ]);
    }

    /**
     * A row we did not see being written - a hidden one shown by its release, ours found after a lost record: it is
     * as the add leaves it (the adder's, from the online round, the official result, no comment, not unboxed, the
     * round's day, the entry's head count, at most the cover, nobody's own fields). Whatever it is beyond that = touched.
     */
    public function looksAsAdded(
        PuzzleSolvingTime $time,
        Player $adder,
        null|int $seconds,
        null|int $piecesPlaced,
        DateTimeImmutable $day,
        int $memberCount,
    ): bool {
        $team = $time->team;

        return $time->player?->id->equals($adder->id) === true
            && $time->createdVia === SolvingTimeSource::OnlineRound
            && $time->secondsToSolve === $seconds
            && $time->piecesPlaced === $piecesPlaced
            && $time->comment === null
            && $time->unboxed === false
            && $time->finishedAt?->format('Y-m-d') === $day->format('Y-m-d')
            && ($memberCount <= 1 ? $team === null : $team !== null && count($team->puzzlers) === $memberCount)
            && $this->resultPhotoRepository->ofSolvingTime($time) === []
            && $this->customValuesRepository->ofSolvingTime($time) === [];
    }

    /**
     * Null = the payload can not be read (its owner decides - never ours to follow)
     */
    public static function ofHidden(HiddenResult $hidden): null|string
    {
        $payload = $hidden->readablePayload();

        if ($payload === null) {
            return null;
        }

        return self::hash([
            'hidden',
            $hidden->player->id->toString(),
            HiddenResultPayload::secondsOf($payload->time),
            $payload->piecesPlaced,
            $payload->comment,
            $payload->finishedAt?->format('Y-m-d H:i:s'),
            $payload->firstAttempt,
            $payload->unboxed,
            $payload->groupPlayers,
            $payload->competitionId,
            $payload->seriesId,
            $payload->cover?->path,
            $payload->photoRefs,
            array_map(static fn ($photo): string => $photo->path, $payload->photos),
            $payload->customValues,
        ]);
    }

    /**
     * @param list<mixed> $parts
     */
    private static function hash(array $parts): string
    {
        return sha1(json_encode($parts, JSON_THROW_ON_ERROR));
    }
}
