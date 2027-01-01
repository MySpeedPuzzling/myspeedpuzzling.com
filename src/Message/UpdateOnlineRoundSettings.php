<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;

/**
 * The online timing settings of a round, all at once (OnlineRound::changeSettings()). The camera mode and the
 * confirmation (docs/features/online-competitions/join-link.md §3.1, §3.2) and the publishing by itself (venue-parts.md §2)
 * are optional - null keeps the round's.
 */
readonly final class UpdateOnlineRoundSettings
{
    public function __construct(
        public string $roundId,
        public OnlineDetectionMode $detectionMode,
        public bool $videoEnabled,
        public bool $participantsSeeEachOther,
        public bool $studioEnabled,
        public bool $recordingEnabled,
        public OnlineUnfinishedMeasure $unfinishedMeasure,
        public OnlineMissingPieceRule $missingPieceRule,
        public null|OnlineCameraMode $cameraMode = null,
        public null|OnlineConfirmation $confirmation = null,
        // The round publishes its results by itself (venue-parts.md §2 "Publishing") - null keeps the round's
        public null|bool $publishesItself = null,
        // Days for sending in an unofficial result after the round (venue-parts.md §5) - null keeps the round's
        public null|int $unofficialDays = null,
        // "Ask puzzlers to tap I'm ready" (ready-step.md) - null keeps the round's
        public null|bool $asksReady = null,
        // Extra time after the limit (extra-time.md): 0 = off, 1..60 minutes - null keeps the round's
        public null|int $extraMinutes = null,
        // The others' cameras while people puzzle (call-while-puzzling.md) - null keeps the round's
        public null|OnlineCallsWhilePuzzling $callsWhilePuzzling = null,
    ) {
    }
}
