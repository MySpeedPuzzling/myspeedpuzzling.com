<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\FormData\EditProfileFormData;
use Symfony\Component\HttpFoundation\File\UploadedFile;

readonly final class EditProfile
{
    public function __construct(
        public string $playerId,
        public null|string $name,
        public null|string $country,
        public null|string $city,
        public null|UploadedFile $avatar,
        public null|string $bio,
        public null|string $facebook,
        public null|string $instagram,
        public null|string $twitch,
        // The player's choice in the settings (docs/features/player-timezone.md): null clears it, an unknown value is
        // ignored. No default on purpose - every form that sends EditProfile must carry the field, or it would clear it
        public null|string $timezone,
        // Optional and private (docs/features/player-birth-year.md): null removes it, a year BirthYear does not allow
        // is ignored. No default either - a form without the field (finish_profile) carries the stored value along
        public null|int $birthYear,
        // ISO 3166-2 (`US-WI`), kept only while the country is the US (docs/features/us-states.md). No default: a form
        // that sends EditProfile carries the field, or it would clear the state
        public null|string $subdivisionCode,
    ) {
    }

    public static function fromFormData(string $playerId, EditProfileFormData $formData): self
    {
        return new self(
            playerId: $playerId,
            name: $formData->name,
            country: $formData->country,
            city: $formData->city,
            avatar: $formData->avatar,
            bio: $formData->bio,
            facebook: $formData->facebook,
            instagram: $formData->instagram,
            twitch: $formData->twitch,
            timezone: $formData->timezone,
            birthYear: $formData->birthYear,
            subdivisionCode: $formData->subdivisionCode,
        );
    }
}
