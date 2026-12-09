<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class EditProfileFormData
{
    public null|string $name = null;
    public null|string $country = null;
    // ISO 3166-2 (`US-WI`), asked while the country is the US (docs/features/us-states.md)
    public null|string $subdivisionCode = null;
    public null|string $city = null;
    public null|UploadedFile $avatar = null;
    public null|string $bio = null;
    public null|string $facebook = null;
    public null|string $instagram = null;
    public null|string $twitch = null;
    public null|string $timezone = null;
    public null|int $birthYear = null;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->name = $playerProfile->playerName;
        $data->city = $playerProfile->city;
        $data->country = $playerProfile->country;
        $data->subdivisionCode = $playerProfile->state?->value;
        $data->bio = $playerProfile->bio;
        $data->facebook = $playerProfile->facebook;
        $data->instagram = $playerProfile->instagram;
        $data->twitch = $playerProfile->twitch;
        $data->timezone = $playerProfile->timezone;
        $data->birthYear = $playerProfile->birthYear;

        return $data;
    }
}
