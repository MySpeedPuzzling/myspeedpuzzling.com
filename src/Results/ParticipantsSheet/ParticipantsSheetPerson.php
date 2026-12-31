<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\SheetChangeField;

/**
 * One participant of the event as the participants spreadsheet shows it (ParticipantsSheetState) - removed ones too.
 */
readonly final class ParticipantsSheetPerson implements \JsonSerializable
{
    /**
     * @param list<string> $playerResultRounds
     */
    public function __construct(
        public string $id,
        public string $name,
        // CountryCode case name (lower case) or null
        public null|string $country,
        public null|string $externalId,
        // The organiser's private note
        public null|string $note,
        // The organiser's private address of the person and the claim invitations (participant-linking.md §7.1, L4b)
        public null|string $email,
        public null|DateTimeImmutable $invitedAt,
        public bool $invitationsRefused,
        // ParticipantSource value: self_joined | imported | manual
        public string $source,
        public null|DateTimeImmutable $removedAt,
        public null|DateTimeImmutable $connectedAt,
        // How the link was made - ParticipantLinkMethod value; null = not linked or linked before it was recorded
        public null|string $linkedVia,
        public null|ParticipantsSheetPlayer $player,
        // null = the event does not manage registration
        public null|ParticipantsSheetRegistration $registration,
        // Rounds of the event in which the linked player has a time of their own (or of their pair/team) - such a
        // person cannot be taken out of that round (the results guard)
        public array $playerResultRounds,
        // The personal link (docs/features/online-competitions/) - only on an event with a round using online timing;
        // null leaves `online` out of the JSON, so every other event's state is what it always was
        public null|ParticipantsSheetOnlineLink $online = null,
        // Registered without an account and not connected to one: the address they confirmed, where the e-mails of the
        // registration go (registration.md "Without an account") - the organiser's own column `email` may say another one.
        // Out of the JSON for everybody else
        public null|string $guestEmail = null,
        // Given at the registration (registration.md "Phone number"). In the JSON only of an event that asks for it or has one
        // (`hasPhones`), so every other event's state is what it always was
        public null|string $phone = null,
        public bool $hasPhones = false,
        // To the organiser's own questions, by the question's id: those that are about them (RegistrationAnswersOfEvent). Null = the
        // event has none, and nothing of it is in the JSON
        /** @var null|array<string, ParticipantsSheetAnswer> */
        public null|array $answers = null,
        // Hidden from the public (hidden-names.md). In the JSON only of who is, so everybody else's state is what it always was
        public bool $isNameHidden = false,
        // Deleted for good by an admin (hidden-names.md): nobody knows it, nothing writes one here again. Always hidden too
        public bool $isNameDeleted = false,
    ) {
    }

    /**
     * @return array{id: string, name: string, country: null|string, externalId: null|string, note: null|string, email: null|string, invitedAt: null|string, invitationsRefused: bool, source: string, removedAt: null|string, connectedAt: null|string, linkedVia: null|string, player: null|ParticipantsSheetPlayer, registration: null|ParticipantsSheetRegistration, playerResultRounds: list<string>, online?: ParticipantsSheetOnlineLink, guestEmail?: string, phone?: null|string, answers?: object, nameHidden?: string, nameDeleted?: true}
     */
    public function jsonSerialize(): array
    {
        $json = [
            'id' => $this->id,
            'name' => $this->name,
            'country' => $this->country,
            'externalId' => $this->externalId,
            'note' => $this->note,
            'email' => $this->email,
            'invitedAt' => $this->invitedAt?->format(DateTimeImmutable::ATOM),
            'invitationsRefused' => $this->invitationsRefused,
            'source' => $this->source,
            'removedAt' => $this->removedAt?->format(DateTimeImmutable::ATOM),
            'connectedAt' => $this->connectedAt?->format(DateTimeImmutable::ATOM),
            'linkedVia' => $this->linkedVia,
            'player' => $this->player,
            'registration' => $this->registration,
            'playerResultRounds' => $this->playerResultRounds,
        ];

        if ($this->online !== null) {
            $json['online'] = $this->online;
        }

        if ($this->guestEmail !== null) {
            $json['guestEmail'] = $this->guestEmail;
        }

        if ($this->hasPhones) {
            $json['phone'] = $this->phone;
        }

        if ($this->answers !== null) {
            $json['answers'] = (object) $this->answers;
        }

        if ($this->isNameHidden) {
            $json['nameHidden'] = SheetChangeField::NAME_IS_HIDDEN;
        }

        if ($this->isNameDeleted) {
            $json['nameDeleted'] = true;
        }

        return $json;
    }
}
