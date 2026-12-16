<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use SpeedPuzzling\Web\Results\RecapGoodNews;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Value\PlayerMomentType;
use SpeedPuzzling\Web\Value\PredictionZone;

/**
 * The good-news line of the recap (docs/features/insights/prediction-feel.md "Is there always something good to say?"):
 * the first true fact of a fixed order - the player's own history, then other players' first tries, then plain facts.
 * Never invented, never "ever" (a later result could make it untrue). On the fast side and on pace the headline already
 * carries the joy: only an achievement is added there, never a filler.
 */
readonly final class RecapGoodNewsPicker
{
    public const int MINIMUM_AT_SIZE = 3;
    public const int MINIMUM_OTHERS = 10;
    public const int AMONG_FIRST = 5;
    public const int HARDER_FROM_PERCENT = 5;
    public const int MINIMUM_THIS_MONTH = 2;

    /** PlayerMomentType::PUZZLE_MILESTONES, and the first two on the way there */
    public const array EARLY_MILESTONES = [10, 25];

    private const string PREFIX = 'recap_prediction.good_news.';

    public function __construct(
        private PredictionWindowFormatter $formatter,
    ) {
    }

    public static function isPersonalBest(null|RecapGoodNewsFacts $facts, int $seconds): bool
    {
        return $facts !== null && !$facts->suspicious && $facts->previousBest !== null && $seconds < $facts->previousBest;
    }

    /**
     * @param null|float $difficulty how hard the puzzle was measured when the prediction was made (1.0 = average); null
     *                               when only its picture says so
     */
    public function pick(RecapGoodNewsFacts $facts, PredictionZone $zone, int $seconds, int $piecesCount, null|float $difficulty): null|RecapGoodNews
    {
        $news = $facts->suspicious ? null : $this->aboutSpeed($facts, $zone, $seconds, $piecesCount);

        if ($news !== null) {
            return $news;
        }

        if ($facts->firstTry && $facts->finishersBefore < self::AMONG_FIRST) {
            return new RecapGoodNews(self::PREFIX . 'among_first');
        }

        if (in_array($facts->nthResult, [...self::EARLY_MILESTONES, ...PlayerMomentType::PUZZLE_MILESTONES], true)) {
            return new RecapGoodNews(self::PREFIX . 'milestone', ['%count%' => $facts->nthResult]);
        }

        if ($zone->isOnPaceOrFaster()) {
            return null;
        }

        $harder = $difficulty !== null ? (int) round(($difficulty - 1.0) * 100) : 0;

        if ($harder >= self::HARDER_FROM_PERCENT) {
            return new RecapGoodNews(self::PREFIX . 'harder', ['%percent%' => $harder, '%pieces%' => $piecesCount]);
        }

        if ($facts->nthThisMonth >= self::MINIMUM_THIS_MONTH) {
            return new RecapGoodNews(self::PREFIX . 'this_month', ['%count%' => $facts->nthThisMonth]);
        }

        return new RecapGoodNews(self::PREFIX . 'one_more');
    }

    private function aboutSpeed(RecapGoodNewsFacts $facts, PredictionZone $zone, int $seconds, int $piecesCount): null|RecapGoodNews
    {
        if (self::isPersonalBest($facts, $seconds)) {
            // On the slow side the headline says it already (RecapTextSet::PersonalBest) - the line adds the number
            return new RecapGoodNews(
                self::PREFIX . ($zone->isOnPaceOrFaster() ? 'personal_best' : 'previous_best'),
                ['%time%' => $this->formatter->exact((int) $facts->previousBest)],
            );
        }

        if ($facts->previousLast !== null && $seconds < $facts->previousLast) {
            $key = $facts->previousLastUnboxed ? 'faster_than_last_unboxed' : 'faster_than_last';
            $margin = $this->formatter->margin($facts->previousLast - $seconds);

            // Both, unless the last one was the first one (Jan 2026-12-16)
            if ($facts->previousFirst !== null && $seconds < $facts->previousFirst && $facts->previousFirst !== $facts->previousLast) {
                return new RecapGoodNews(self::PREFIX . $key . '_and_first', ['%margin%' => $margin, '%first%' => $this->formatter->margin($facts->previousFirst - $seconds)]);
            }

            return new RecapGoodNews(self::PREFIX . $key, ['%margin%' => $margin]);
        }

        if ($facts->previousFirst !== null && $seconds < $facts->previousFirst) {
            return new RecapGoodNews(self::PREFIX . 'faster_than_first', ['%margin%' => $this->formatter->margin($facts->previousFirst - $seconds)]);
        }

        if ($facts->resultsAtSize >= self::MINIMUM_AT_SIZE && $facts->previousBestAtSize !== null && $seconds < $facts->previousBestAtSize) {
            return new RecapGoodNews(self::PREFIX . 'best_at_size', ['%pieces%' => $piecesCount]);
        }

        if ($facts->usualAtSize !== null && $this->isClearlyFaster($seconds, $facts->usualAtSize)) {
            return new RecapGoodNews(self::PREFIX . 'faster_than_usual', ['%pieces%' => $piecesCount, '%time%' => $this->formatter->margin($facts->usualAtSize)]);
        }

        // "You're getting faster" only where the player's own usual times say so, never from this one result
        if (
            $facts->usualAtSize !== null
            && $facts->usualAtSizeYearEarlier !== null
            && $this->isClearlyFaster($facts->usualAtSize, $facts->usualAtSizeYearEarlier)
            && $this->isClearlyFaster($seconds, $facts->usualAtSizeYearEarlier)
        ) {
            return new RecapGoodNews(self::PREFIX . 'getting_faster', ['%pieces%' => $piecesCount, '%time%' => $this->formatter->margin($facts->usualAtSizeYearEarlier)]);
        }

        if ($facts->firstTry && $facts->othersFirstTries >= self::MINIMUM_OTHERS && $facts->othersSlower * 2 > $facts->othersFirstTries) {
            return new RecapGoodNews(self::PREFIX . 'faster_than_most');
        }

        return null;
    }

    /**
     * Faster as printed: the line shows the other time in whole minutes, so it must not read the same as this one
     */
    private function isClearlyFaster(int $seconds, int $than): bool
    {
        return $seconds < $than && $this->formatter->margin($seconds) !== $this->formatter->margin($than);
    }
}
