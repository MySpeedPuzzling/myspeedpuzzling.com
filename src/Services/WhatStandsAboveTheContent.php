<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Results\AboveTheContent;
use SpeedPuzzling\Web\Results\GettingStartedProgress;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PlayerReviewCounts;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapCard;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\Xp\AchievementsToReveal;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Value\PlayerNotice;
use SpeedPuzzling\Web\Value\SeasonCard;

/**
 * Picks the notice above Home's feed and above the own profile, and the season's card under it. Asked one after another,
 * so a notice further down costs nothing while a more important one stands there.
 */
readonly final class WhatStandsAboveTheContent
{
    public function __construct(
        private AchievementsToReveal $achievementsToReveal,
        private MonthRecapCard $monthRecapCard,
        private PuzzledStoryAvailability $puzzledStoryAvailability,
        private IsHintDismissed $isHintDismissed,
    ) {
    }

    public function onHome(PlayerProfile $player, PlayerReviewCounts $reviewCounts, null|GettingStartedProgress $gettingStarted): AboveTheContent
    {
        $notice = $this->whatWaits($player, $reviewCounts, $gettingStarted);

        if ($notice === null && $player->activeMembership && $this->achievementsToReveal->countFor($player) > 0) {
            $notice = PlayerNotice::AchievementsToReveal;
        }

        $seasonCard = $this->seasonCard($player, $gettingStarted);

        if ($notice === null && $seasonCard === null) {
            $notice = match (true) {
                $gettingStarted !== null => PlayerNotice::GettingStartedRest,
                $reviewCounts->isEmpty() === false => PlayerNotice::CopiesRemoved,
                default => null,
            };
        }

        return new AboveTheContent($notice, $seasonCard);
    }

    public function onOwnProfile(PlayerProfile $player, PlayerReviewCounts $reviewCounts, null|GettingStartedProgress $gettingStarted): AboveTheContent
    {
        $notice = $this->whatWaits($player, $reviewCounts, $gettingStarted);

        // Getting started asks for the country and the time zone itself
        if ($notice === null && $gettingStarted === null) {
            $notice = $this->whatIsMissing($player);
        }

        $seasonCard = $this->seasonCard($player, $gettingStarted);

        if ($notice === null && $seasonCard === null && $gettingStarted !== null) {
            $notice = PlayerNotice::GettingStartedRest;
        }

        // Also above the season's card: Home leaves it out then, so this is where the player learns of it
        if ($notice === null && $reviewCounts->isEmpty() === false) {
            $notice = PlayerNotice::CopiesRemoved;
        }

        return new AboveTheContent($notice, $seasonCard);
    }

    private function whatWaits(PlayerProfile $player, PlayerReviewCounts $reviewCounts, null|GettingStartedProgress $gettingStarted): null|PlayerNotice
    {
        return match (true) {
            $player->emailUndeliverable !== null => PlayerNotice::EmailUndeliverable,
            $reviewCounts->waiting() > 0 => PlayerNotice::ResultsToCheck,
            $this->isBeforeTheFirstPuzzle($gettingStarted) => PlayerNotice::GettingStarted,
            $player->emailVerificationReminder => PlayerNotice::EmailNotConfirmed,
            default => null,
        };
    }

    /**
     * No query while nothing is missing, one otherwise
     */
    private function whatIsMissing(PlayerProfile $player): null|PlayerNotice
    {
        // The same reading as Players:CountryNudge: a value that is not a known country is no country
        $noCountry = CountryCode::fromCode($player->country) === null;
        $noTimeZone = $player->timezone === null;

        if ($noCountry === false && $noTimeZone === false) {
            return null;
        }

        $dismissed = $this->isHintDismissed->dismissedAmong($player->playerId, HintType::PlayersCountryNudge, HintType::ProfileCompletion);

        return match (true) {
            $noCountry && in_array(HintType::PlayersCountryNudge, $dismissed, true) === false => PlayerNotice::AddCountry,
            $noTimeZone && in_array(HintType::ProfileCompletion, $dismissed, true) === false => PlayerNotice::AddTimeZone,
            default => null,
        };
    }

    private function seasonCard(PlayerProfile $player, null|GettingStartedProgress $gettingStarted): null|SeasonCard
    {
        return match (true) {
            // A newcomer has no year or month to look back at yet
            $this->isBeforeTheFirstPuzzle($gettingStarted) => null,
            $this->monthRecapCard->forViewer() !== null => SeasonCard::Month,
            $this->puzzledStoryAvailability->isEntryShownTo($player) => SeasonCard::Puzzled,
            default => null,
        };
    }

    private function isBeforeTheFirstPuzzle(null|GettingStartedProgress $gettingStarted): bool
    {
        return $gettingStarted !== null && $gettingStarted->hasLoggedPuzzle === false;
    }
}
