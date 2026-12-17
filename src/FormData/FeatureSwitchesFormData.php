<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * Settings → Features (docs/features/settings.md): what the player keeps on. **On = shown.** The player's row stores the
 * opposite (`…_opted_out`); the two are turned around here and nowhere else - fromPlayerProfile() and toMessage().
 */
final class FeatureSwitchesFormData
{
    public bool $streak = true;
    public bool $ranking = true;
    public bool $experienceSystem = true;
    public bool $achievements = true;
    public bool $karma = true;
    public bool $timePredictions = true;
    public bool $reactions = true;
    public bool $comments = true;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->streak = !$playerProfile->streakOptedOut;
        $data->ranking = !$playerProfile->rankingOptedOut;
        $data->experienceSystem = !$playerProfile->experienceSystemOptedOut;
        $data->achievements = !$playerProfile->achievementsOptedOut;
        $data->karma = !$playerProfile->karmaOptedOut;
        $data->timePredictions = !$playerProfile->timePredictionsOptedOut;
        $data->reactions = !$playerProfile->reactionsOptedOut;
        $data->comments = !$playerProfile->commentsOptedOut;

        return $data;
    }

    /**
     * @param bool $experienceShown XP, achievements and karma launch together: while they are hidden from the player, the
     *     page has no switch for them and the stored choice is kept (null) - never read as "switched off"
     * @param null|list<string> $changed the switches the player flipped, the others stay as they are stored (the page may be
     *     older than a change made on the phone); null = the whole form was sent (no script)
     */
    public function toMessage(string $playerId, bool $experienceShown, null|array $changed = null): EditFeaturesOptions
    {
        $optedOut = static fn (string $switch, bool $on): null|bool => $changed === null || in_array($switch, $changed, true) ? !$on : null;

        return new EditFeaturesOptions(
            playerId: $playerId,
            streakOptedOut: $optedOut('streak', $this->streak),
            rankingOptedOut: $optedOut('ranking', $this->ranking),
            timePredictionsOptedOut: $optedOut('timePredictions', $this->timePredictions),
            experienceSystemOptedOut: $experienceShown ? $optedOut('experienceSystem', $this->experienceSystem) : null,
            karmaOptedOut: $experienceShown ? $optedOut('karma', $this->karma) : null,
            achievementsOptedOut: $experienceShown ? $optedOut('achievements', $this->achievements) : null,
            commentsOptedOut: $optedOut('comments', $this->comments),
            reactionsOptedOut: $optedOut('reactions', $this->reactions),
        );
    }

    /**
     * How many of the switches the player sees are off - the Settings list says so next to "Features"
     */
    public function switchedOff(bool $experienceShown): int
    {
        $shown = [$this->streak, $this->ranking, $this->timePredictions, $this->reactions, $this->comments];

        if ($experienceShown) {
            $shown = [...$shown, $this->experienceSystem, $this->achievements, $this->karma];
        }

        return count(array_filter($shown, static fn (bool $on): bool => $on === false));
    }
}
