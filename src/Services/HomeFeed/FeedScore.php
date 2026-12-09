<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * How much a finish deserves a card of its own in the All chip ("Balanced", docs/features/home-feed/ranking.md), worked
 * out when the feed is read from the row's stored facts and the viewer's own lists - never stored, so a weight here is
 * a code change and never a backfill:
 *
 *     S = N notable + P photo + min(R you, 60) + V novelty      (a card needs S ≥ 25 after the planner's penalties)
 *
 * Follower counts and reactions are never inputs. The planner (FeedPlanner) adds the anti-flooding penalties.
 */
final class FeedScore
{
    public const int THRESHOLD = 25;

    // N - notable, from the facts
    public const int PUZZLE_RECORD = 60;
    public const int MILESTONE = 50;
    public const int FIRST_OF_PIECES = 40;
    public const int PERSONAL_BEST = 25;
    public const int PERSONAL_BEST_GAIN_MAX = 15;
    public const array TOP_THREE = [1 => 25, 2 => 20, 3 => 15];
    public const int TOP_TEN_PERCENT = 12;
    public const int OWN_TIME_BEATEN = 10;
    public const int BRAND_BIG = 20;
    public const int BRAND = 8;
    public const int AT_EVENT = 8;
    public const int PIECES_2000 = 8;
    public const int PIECES_1000 = 4;
    // Only next to another fact: 52.7 % of finishes are first tries
    public const int FIRST_TRY = 3;

    // P - a finish photo shown to the viewer
    public const int PHOTO = 15;

    // R - you, capped: your country and your puzzles never outrank a record
    public const int RELATIONSHIP_CAP = 60;
    public const int PUZZLED_WITH_YOU = 30;
    public const int SOLVED_TOO = 15;
    public const int ON_WISHLIST = 15;
    public const int IN_COLLECTION = 8;
    public const int YOUR_COUNTRY = 8;
    // A country with a tenth of all finishes or more: a flat boost would flood the feed
    public const int YOUR_BIG_COUNTRY = 3;
    public const int USUAL_PIECES = 4;

    // V - novelty
    public const int NEW_PUZZLER = 25;
    public const int RARE_COUNTRY = 10;

    public function score(FeedCandidate $row, FeedPlanContext $context): int
    {
        return $this->notability($row, $context->preferences)
            + $this->photo($row)
            + $this->relationship($row, $context)
            + $this->novelty($row, $context);
    }

    /**
     * N: what the finish achieved, by the stored facts. A switched-off kind (Records, Milestones) earns nothing.
     */
    public function notability(FeedCandidate $row, FeedPreferences $preferences): int
    {
        $facts = $row->facts;
        $records = $preferences->isOn(FeedCardKind::Records);
        $milestones = $preferences->isOn(FeedCardKind::Milestones);
        $points = 0;
        $of = $facts->of ?? 0;

        if ($records && $facts->puzzleRecord && $of >= FeedWeight::MIN_SOLVERS_RECORD) {
            $points += self::PUZZLE_RECORD;
        }

        if ($milestones && $facts->isMilestone()) {
            $points += self::MILESTONE;
        }

        if ($milestones && $facts->firstOfPieces !== null) {
            $points += self::FIRST_OF_PIECES;
        }

        if ($records && $facts->pbPrevious !== null && $row->seconds !== null && $facts->pbPrevious > 0) {
            $gain = ($facts->pbPrevious - $row->seconds) / $facts->pbPrevious;
            $points += self::PERSONAL_BEST + min(self::PERSONAL_BEST_GAIN_MAX, max(0, (int) ($gain * 100)));
        }

        if ($records && $facts->rank !== null && $facts->rank <= 3 && $of >= FeedWeight::MIN_SOLVERS_TOP3 && $facts->puzzleRecord === false) {
            $points += self::TOP_THREE[$facts->rank];
        } elseif ($facts->rank !== null && $of >= FeedWeight::MIN_SOLVERS_TOP10_PERCENT && $facts->rank <= (int) ceil($of * 0.1)) {
            $points += self::TOP_TEN_PERCENT;
        }

        if ($records && $facts->ownBestPrevious !== null && $facts->pbPrevious === null && $row->seconds !== null && $row->seconds <= $facts->ownBestPrevious * 0.9) {
            $points += self::OWN_TIME_BEATEN;
        }

        if ($facts->nthOfBrand !== null) {
            $points += $facts->nthOfBrand >= 50 ? self::BRAND_BIG : self::BRAND;
        }

        if ($row->atEvent) {
            $points += self::AT_EVENT;
        }

        if (($row->piecesCount ?? 0) >= 2000) {
            $points += self::PIECES_2000;
        } elseif (($row->piecesCount ?? 0) >= 1000) {
            $points += self::PIECES_1000;
        }

        if ($points > 0 && $facts->firstTry) {
            $points += self::FIRST_TRY;
        }

        return $points;
    }

    public function photo(FeedCandidate $row): int
    {
        return $row->hasPhoto ? self::PHOTO : 0;
    }

    /**
     * R: what the row means to the viewer (capped). Nothing for a masked actor - no "Puzzled with you" can name them.
     * Own and followed rows are never scored: they always have a card.
     */
    public function relationship(FeedCandidate $row, FeedPlanContext $context): int
    {
        if ($context->viewerId === null || $row->actorMasked) {
            return 0;
        }

        $sets = $context->sets;
        $points = 0;

        foreach ($row->participantIds as $id) {
            if (isset($sets->partners[$id])) {
                $points += self::PUZZLED_WITH_YOU;

                break;
            }
        }

        if ($sets->hasSolved($row->puzzleId)) {
            $points += self::SOLVED_TOO;
        }

        if ($row->puzzleId !== null && isset($sets->wishlist[$row->puzzleId])) {
            $points += self::ON_WISHLIST;
        } elseif ($row->puzzleId !== null && isset($sets->owned[$row->puzzleId])) {
            $points += self::IN_COLLECTION;
        }

        $country = $context->viewerCountry !== null ? strtolower($context->viewerCountry) : null;

        if ($country !== null && $row->actorCountry === $country) {
            $points += isset($context->bigCountries[$country]) ? self::YOUR_BIG_COUNTRY : self::YOUR_COUNTRY;
        }

        if (
            $sets->piecesFrom !== null && $sets->piecesTo !== null && $row->piecesCount !== null
            && $row->piecesCount >= $sets->piecesFrom && $row->piecesCount <= $sets->piecesTo
        ) {
            $points += self::USUAL_PIECES;
        }

        return min(self::RELATIONSHIP_CAP, $points);
    }

    /**
     * V: a rarely seen country. A new puzzler's first result has a card of its own (FeedPlanner, one per block), so it
     * scores here only for the planner's choice among them (newPuzzler()).
     */
    public function novelty(FeedCandidate $row, FeedPlanContext $context): int
    {
        return $row->actorCountry !== null && isset($context->rareCountries[$row->actorCountry]) ? self::RARE_COUNTRY : 0;
    }

    public function newPuzzler(FeedCandidate $row, FeedPlanContext $context): int
    {
        return self::NEW_PUZZLER + $this->score($row, $context);
    }

    /**
     * The weight that counts for this viewer (the stored weight, then the switches): a switched-off kind's facts make
     * no card of their own, a shown photo earns one - the rule FeedAssembler::effectiveWeight() keeps for earlier days
     */
    public static function effectiveWeight(FeedFacts $facts, int $weight, bool $hasPhoto, FeedPreferences $preferences): int
    {
        if ($preferences->isOn(FeedCardKind::Milestones) === false && ($facts->isMilestone() || $facts->firstOfPieces !== null)) {
            $weight = $facts->puzzleRecord ? $weight : min($weight, FeedWeight::CARD);
        }

        if ($preferences->isOn(FeedCardKind::Records) === false && $facts->isRecordType()) {
            $weight = $facts->isMilestone() && $preferences->isOn(FeedCardKind::Milestones) ? $weight : FeedWeight::PLAIN;
        }

        if ($preferences->isOn(FeedCardKind::Photos) && $hasPhoto) {
            $weight = max($weight, FeedWeight::CARD);
        }

        return $weight;
    }
}
