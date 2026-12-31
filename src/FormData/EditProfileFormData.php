<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

final class EditProfileFormData
{
    // The length of the columns (varchar 255)
    private const int MAX_LENGTH = 255;

    #[Assert\Length(max: self::MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $name = null;
    public null|string $country = null;
    #[Assert\Length(max: self::MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $city = null;
    public null|UploadedFile $avatar = null;
    public null|string $bio = null;
    #[Assert\Length(max: self::MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $facebook = null;
    #[Assert\Length(max: self::MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $instagram = null;
    #[Assert\Length(max: self::MAX_LENGTH, maxMessage: 'organizer_form.too_long')]
    public null|string $twitch = null;
    public null|string $timezone = null;
    public null|int $birthYear = null;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->name = $playerProfile->playerName;
        $data->city = $playerProfile->city;
        $data->country = $playerProfile->country;
        $data->bio = $playerProfile->bio;
        $data->facebook = $playerProfile->facebook;
        $data->instagram = $playerProfile->instagram;
        $data->twitch = $playerProfile->twitch;
        $data->timezone = $playerProfile->timezone;
        $data->birthYear = $playerProfile->birthYear;

        return $data;
    }
}
