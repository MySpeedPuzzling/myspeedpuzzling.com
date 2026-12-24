<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleResultSentenceKind;
use SpeedPuzzling\Web\Value\RankShare;

/**
 * What stands under the time of a result detail (docs/features/puzzle-result-detail.md "The time and the place"): how far
 * the next place and the fastest are, and one sentence. It only encourages: somebody in the slower half reads neither
 * their share nor how far the fastest is, and nobody reads "slower".
 */
readonly final class PuzzleResultHeadline
{
    private function __construct(
        // Whether the share ("top 5.2 %") and the line with the dot are shown
        public bool $showsShare,
        // Where the dot stands on the line, in percent from the fastest
        public float $dotPosition,
        // To the place above, null when nobody is faster
        public null|int $gapToAbove,
        public null|int $placeAbove,
        // To the fastest, null when the one above is the fastest
        public null|int $gapToFastest,
        public null|PuzzleResultSentenceKind $sentence,
        // By how much, null in a sentence without a number
        public null|int $sentenceSeconds,
    ) {
    }

    public static function of(PuzzleResultDetail $result): self
    {
        $standing = $result->standing;
        $isFasterHalf = $standing !== null && $standing->rank * 2 <= $standing->total;
        [$sentence, $seconds] = self::sentence($result);

        return new self(
            showsShare: $isFasterHalf && $standing->total >= RankShare::MIN_TOTAL,
            dotPosition: $standing === null ? 0.0 : round($standing->rank / $standing->total * 100, 1),
            gapToAbove: $standing?->closestFasterTime !== null ? $standing->subjectTime - $standing->closestFasterTime : null,
            placeAbove: $standing?->closestFasterRank,
            gapToFastest: $isFasterHalf && $standing->gapToNextFaster() !== null ? $standing->gapToLeader() : null,
            sentence: $sentence,
            sentenceSeconds: $seconds,
        );
    }

    /**
     * @return array{null|PuzzleResultSentenceKind, null|int}
     */
    private static function sentence(PuzzleResultDetail $result): array
    {
        $best = $result->bestAttempt?->time;
        $timed = $result->timedAttempts();
        // Oldest last, without the times that wait for verification
        $counted = array_values(array_filter($timed, static fn (PuzzleResultAttempt $attempt): bool => $attempt->suspicious === false));

        if ($best === null || $counted === []) {
            return [null, null];
        }

        if (count($counted) > 1) {
            $gain = $counted[count($counted) - 1]->time - $best;

            return $gain > 0 ? [PuzzleResultSentenceKind::FasterThanFirst, $gain] : [null, null];
        }

        $standing = $result->standing;

        if ($standing !== null && $standing->total >= RankShare::MIN_TOTAL && $standing->medianTime > $best) {
            return [PuzzleResultSentenceKind::FasterThanMedian, $standing->medianTime - $best];
        }

        return count($timed) === 1 ? [PuzzleResultSentenceKind::FirstTime, null] : [null, null];
    }
}
