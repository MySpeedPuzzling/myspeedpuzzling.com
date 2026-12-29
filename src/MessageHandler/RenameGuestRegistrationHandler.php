<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\RenameGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class RenameGuestRegistrationHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationAccess $access,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationAnswersMissing
     */
    public function __invoke(RenameGuestRegistration $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $registration = $this->guestRegistrationRepository->get($message->registrationId);

        if ($registration->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        $participant = $this->access->participantToChange($registration);
        // Only what the person changed: a name the organiser corrected since the page was opened stays, and one they wrote
        // that no visitor could type is no reason to refuse a new country
        $name = trim($message->name) === trim($message->shownName)
            ? $participant->name
            : GuestName::read($message->name) ?? throw new GuestRegistrationRefused(GuestRegistrationRefusal::NameInvalid);
        $typedCountry = CountryCode::fromCode($message->country)?->name;
        $country = $typedCountry === CountryCode::fromCode($message->shownCountry)?->name ? $participant->country : $typedCountry;

        $phone = $registration->competition->registrationQuestions()->changedPhone($message->phone, $message->shownPhone, $participant->phone);

        if ($phone !== $participant->phone) {
            $participant->updatePhone($phone);
        }

        // Only the organisers see the number: nothing to tell the event's open pages
        if ($participant->name === $name && $participant->country === $country) {
            return;
        }

        $participant->updateName($name);
        $participant->updateCountry($country);
        $registration->rename($name, $country);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
