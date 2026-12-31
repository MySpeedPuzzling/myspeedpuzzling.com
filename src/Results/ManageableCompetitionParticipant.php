<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;

readonly final class ManageableCompetitionParticipant
{
    public function __construct(
        public string $participantId,
        public string $participantName,
        public null|CountryCode $participantCountry,
        public null|string $externalId,
        public ParticipantSource $source,
        public null|DateTimeImmutable $deletedAt,
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
        public null|CountryCode $playerCountry,
        /** @var array<string> */
        public array $roundIds = [],
        public null|RegistrationStatus $registrationStatus = null,
        public null|DateTimeImmutable $registeredAt = null,
        public null|DateTimeImmutable $paidAt = null,
        public null|DateTimeImmutable $checkedInAt = null,
        public null|string $organizerNote = null,
        // The organiser's private address of the person (participant-linking.md D15) - organiser surfaces only
        public null|string $email = null,
        // The public sees "Hidden Puzzler" in place of the name (hidden-names.md)
        public bool $isNameHidden = false,
    ) {
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }
}
