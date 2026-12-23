<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionRegistrationMailer;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * ChooseRegistrationRoundsHandler for somebody without an account, and their name and country. The last round given back
 * cancels the registration (CancelGuestRegistration).
 */
#[AsMessageHandler]
readonly final class ChangeGuestRegistrationHandler
{
    public function __construct(
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationAccess $access,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RoundRegistrations $roundRegistrations,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private CompetitionRegistrationMailer $registrationMailer,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|RoundChoicePlan null = only the name or country
     *
     * @throws CompetitionNotFound
     * @throws GuestRegistrationNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(ChangeGuestRegistration $message): null|RoundChoicePlan
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $registration = $this->guestRegistrationRepository->get($message->registrationId);
        $competition = $registration->competition;

        if ($competition->id->toString() !== strtolower($message->competitionId)) {
            throw new GuestRegistrationNotFound();
        }

        $participant = $this->access->participantToChange($registration);
        $name = GuestName::read($message->name) ?? throw new GuestRegistrationRefused(GuestRegistrationRefusal::NameInvalid);
        $country = CountryCode::fromCode($message->country)?->name;
        $now = $this->clock->now();
        $plan = null;

        if ($message->addRoundIds !== [] || $message->cancelRoundIds !== []) {
            if ($competition->takesRegistrationsByRound() === false) {
                throw new RoundRegistrationRefused(RoundRegistrationRefusal::NotByRound);
            }

            $plan = $this->roundRegistrations->plan($competition, $participant, $message->addRoundIds, $message->cancelRoundIds, $message->divisionId, $now, $message->releasedPayments);

            if ($plan->leavesNothing()) {
                $this->messageBus->dispatch(new CancelGuestRegistration($message->competitionId, $message->registrationId, $message->releasedPayments));

                return $plan;
            }
        }

        // Everything is decided - from here on, the writes
        $renamed = $participant->name !== $name || $participant->country !== $country;

        if ($renamed) {
            $participant->updateName($name);
            $participant->updateCountry($country);
            $registration->rename($name, $country);
        }

        if ($plan !== null) {
            $wasGoing = $participant->isGoing();
            $this->roundRegistrations->apply($participant, $plan, $now);

            if ($wasGoing === false) {
                $this->onlinePersonalLinks->giveGuestLink($participant, $now);
            }

            if ($plan->added !== []) {
                $this->registrationMailer->sendRounds($participant, $plan->added, $this->roundRegistrations->owes($participant), $registration);
            }
        }

        if ($renamed || ($plan !== null && ($plan->placed() !== [] || $plan->cancelledRoundIds !== []))) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);
        }

        return $plan;
    }
}
