<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Results\AboveHomeFeed;
use SpeedPuzzling\Web\Results\GettingStartedProgress;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PlayerReviewCounts;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapCard;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\Xp\AchievementsToReveal;
use SpeedPuzzling\Web\Value\HomeNotice;
use SpeedPuzzling\Web\Value\HomeSeasonCard;

/**
 * Picks the notice above Home's feed and the season's card under it. Asked one after another, so a notice further down
 * costs nothing while a more important one stands there.
 */
readonly final class WhatStandsAboveHomeFeed
{
    public function __construct(
        private AchievementsToReveal $achievementsToReveal,
        private MonthRecapCard $monthRecapCard,
        private PuzzledStoryAvailability $puzzledStoryAvailability,
    ) {
    }

    public function forPlayer(PlayerProfile $player, PlayerReviewCounts $reviewCounts, null|GettingStartedProgress $gettingStarted): AboveHomeFeed
    {
        $beforeTheFirstPuzzle = $gettingStarted !== null && $gettingStarted->hasLoggedPuzzle === false;

        $notice = match (true) {
            $player->emailUndeliverable !== null => HomeNotice::EmailUndeliverable,
            $reviewCounts->waiting() > 0 => HomeNotice::ResultsToCheck,
            $beforeTheFirstPuzzle => HomeNotice::GettingStarted,
            $player->emailVerificationReminder => HomeNotice::EmailNotConfirmed,
            $player->activeMembership && $this->achievementsToReveal->countFor($player) > 0 => HomeNotice::AchievementsToReveal,
            default => null,
        };

        // A newcomer has no year or month to look back at yet
        $seasonCard = match (true) {
            $beforeTheFirstPuzzle => null,
            $this->monthRecapCard->forViewer() !== null => HomeSeasonCard::Month,
            $this->puzzledStoryAvailability->isEntryShownTo($player) => HomeSeasonCard::Puzzled,
            default => null,
        };

        if ($notice === null && $seasonCard === null) {
            $notice = match (true) {
                $gettingStarted !== null => HomeNotice::GettingStartedFolded,
                $reviewCounts->isEmpty() === false => HomeNotice::CopiesRemoved,
                default => null,
            };
        }

        return new AboveHomeFeed($notice, $seasonCard);
    }
}
