<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\SolvingTime;

/**
 * A result waiting to be shown (docs/features/hidden-results.md §4) - the website's "Hidden for now" row: the token
 * owner's own (is_owner, PATCH / DELETE) or, read-only, one a registered co-puzzler tracks with them in it. The read
 * rules of the website apply (GetHiddenResults): a blocked tracker's rows are left out, a private tracker is unnamed, an
 * event the tracker drafted is not named, a puzzle a competition keeps secret from the owner now has no id, name, brand
 * or pieces. Never the tracker's id, a custom value or a photo.
 */
final class HiddenResultResponse
{
    public const string STATUS_RELEASED = 'released';

    public function __construct(
        // The id the result will have once shown (= time_id of the create)
        public string $id,
        public bool $isOwner,
        // A co-puzzler's row: who tracks it - null on the owner's own rows and for a private tracker
        public null|string $trackerName,
        public bool $secretPuzzle,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|string $manufacturerName,
        public null|int $piecesCount,
        // finished / unfinished / relax
        public string $kind,
        // finished: the time; unfinished: the total when they finished afterwards (else null); relax: null
        public null|int $timeSeconds,
        public null|int $piecesPlaced,
        public bool $firstAttempt,
        // 1 = solo, 2 = duo, 3+ = team
        public int $groupSize,
        // The moment it is shown (ISO 8601, UTC): the round's start as it is now, else the time chosen
        public string $hiddenUntil,
        // The zone the moment reads in: the round's, else the one it was chosen in (the owner's own for the API)
        public string $timezone,
        public null|string $hiddenUntilRoundId,
        public null|string $roundName,
        public null|string $competitionName,
        // waiting / needs_attention (it could not be shown - failure says why; PATCH a new moment or release_now, or
        // DELETE). PATCH with release_now answers `released` once it is a result
        public string $status,
        // first_try_taken / refused, else null
        public null|string $failure,
        // A puzzle a competition still keeps secret, which the token owner sees (they organise it - §8): shown no
        // earlier than its reveal, which comes after hidden_until (or has no moment yet). Never on a secret_puzzle row
        public bool $waitsForReveal = false,
        // That reveal's moment (ISO 8601, UTC) - null when it waits for the organiser to reveal it by hand
        public null|string $revealsAt = null,
    ) {
    }

    public static function fromRow(HiddenResultRow $row, null|string $status = null): self
    {
        return new self(
            id: $row->id,
            isOwner: $row->isTracker,
            trackerName: $row->isTracker || $row->trackerName === '' ? null : $row->trackerName,
            secretPuzzle: $row->secretPuzzle,
            puzzleId: $row->secretPuzzle ? null : $row->puzzleId,
            puzzleName: $row->secretPuzzle ? null : $row->puzzleName,
            manufacturerName: $row->secretPuzzle ? null : $row->manufacturerName,
            piecesCount: $row->secretPuzzle ? null : $row->piecesCount,
            kind: $row->kind->value,
            timeSeconds: self::seconds($row->time),
            piecesPlaced: $row->piecesPlaced,
            firstAttempt: $row->firstAttempt,
            groupSize: $row->groupSize,
            hiddenUntil: HiddenUntil::utcSeconds($row->releaseAt)->format('c'),
            timezone: $row->timezone,
            hiddenUntilRoundId: $row->roundId,
            roundName: $row->roundName,
            competitionName: $row->competitionName,
            status: $status ?? $row->status->value,
            failure: $status === self::STATUS_RELEASED ? null : $row->failure?->value,
            waitsForReveal: $row->secretPuzzle === false && $row->waitsForReveal,
            revealsAt: $row->secretPuzzle === false && $row->waitsForReveal && $row->revealsAt !== null
                ? HiddenUntil::utcSeconds($row->revealsAt)->format('c')
                : null,
        );
    }

    private static function seconds(null|string $time): null|int
    {
        if ($time === null || preg_match('/^\d{1,3}:\d{2}(:\d{2})?$/', $time) !== 1) {
            return null;
        }

        return SolvingTime::fromUserInput($time)->seconds;
    }
}
