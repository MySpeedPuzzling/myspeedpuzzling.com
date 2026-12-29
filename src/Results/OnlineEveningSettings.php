<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OnlineCameraMode;

/**
 * The organisation's latest event with online timing - a new evening's online settings are the same
 * (GetOnlineEvenings::settingsOf(), OnlineSettingsLikeEvent)
 */
readonly final class OnlineEveningSettings
{
    public function __construct(
        public string $competitionId,
        public string $eventName,
        // Of its last round - what "How people take part" starts with
        public OnlineCameraMode $cameraMode,
    ) {
    }
}
