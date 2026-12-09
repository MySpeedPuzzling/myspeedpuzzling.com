<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PlayerProfile;

final class FeaturesOptionsFormData
{
    public bool $streakOptedOut = false;
    public bool $rankingOptedOut = false;
    public bool $timePredictionsOptedOut = false;
    public bool $experienceSystemOptedOut = false;
    public bool $karmaOptedOut = false;
    public bool $achievementsOptedOut = false;
    public bool $commentsOptedOut = false;
    public bool $reactionsOptedOut = false;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->streakOptedOut = $playerProfile->streakOptedOut;
        $data->rankingOptedOut = $playerProfile->rankingOptedOut;
        $data->timePredictionsOptedOut = $playerProfile->timePredictionsOptedOut;
        $data->experienceSystemOptedOut = $playerProfile->experienceSystemOptedOut;
        $data->karmaOptedOut = $playerProfile->karmaOptedOut;
        $data->achievementsOptedOut = $playerProfile->achievementsOptedOut;
        $data->commentsOptedOut = $playerProfile->commentsOptedOut;
        $data->reactionsOptedOut = $playerProfile->reactionsOptedOut;

        return $data;
    }
}
