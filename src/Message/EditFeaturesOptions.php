<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class EditFeaturesOptions
{
    public function __construct(
        public string $playerId,
        /** Null = keep the stored preference: the player flipped another switch */
        public null|bool $streakOptedOut,
        /** Null = keep the stored preference */
        public null|bool $rankingOptedOut,
        /** Null = keep the stored preference */
        public null|bool $timePredictionsOptedOut,
        /** Null = field not shown (feature-flagged), keep the stored preference. */
        public null|bool $experienceSystemOptedOut = null,
        /** Null = field not shown (karma launches with XP), keep the stored preference. */
        public null|bool $karmaOptedOut = null,
        /** Null = field not shown (achievements launch with XP), keep the stored preference. */
        public null|bool $achievementsOptedOut = null,
        /** Null = keep the stored preference (docs/features/home-feed/phase-4-comments.md) */
        public null|bool $commentsOptedOut = null,
        /** Null = keep the stored preference */
        public null|bool $reactionsOptedOut = null,
    ) {
    }
}
