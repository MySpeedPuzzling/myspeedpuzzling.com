<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\GuestRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Services\GuestRegistrationAccess;
use SpeedPuzzling\Web\Services\GuestRegistrationMailer;
use SpeedPuzzling\Web\Services\RegistrationOwnQuestions;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GuestName;
use SpeedPuzzling\Web\Value\GuestRegistrationRefusal;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Writes the request and mails its link. Every refusal is about what was sent or about the event - what the address
 * already has here never changes the answer: registered under this name = a mail that says so; too many people, too many
 * mails in a day or a complaint about such a mail = no mail - and the caller hears the same.
 */
#[AsMessageHandler]
readonly final class RequestGuestRegistrationHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private RoundRegistrations $roundRegistrations,
        private GetRoundRegistrations $getRoundRegistrations,
        private GuestRegistrationAccess $access,
        private GuestRegistrationMailer $mailer,
        private ClockInterface $clock,
        private RateLimiterFactoryInterface $guestRegistrationEmailLimiter,
        private RegistrationOwnQuestions $ownQuestions,
        private WholeTeams $wholeTeams,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws GuestRegistrationRefused
     * @throws RegistrationAnswersMissing
     * @throws RegistrationNotOpen
     * @throws RoundRegistrationRefused
     */
    public function __invoke(RequestGuestRegistration $message): void
    {
        if ($this->isCompetitionPubliclyVisible->check($message->competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->takesGuestRegistrations() === false) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::NotOffered);
        }

        $now = $this->clock->now();
        $name = GuestName::read($message->name) ?? throw new GuestRegistrationRefused(GuestRegistrationRefusal::NameInvalid);
        $email = ParticipantEmail::read($message->email);

        if (is_string($email) === false) {
            throw new GuestRegistrationRefused(GuestRegistrationRefusal::EmailInvalid);
        }

        $availability = $competition->registrationAvailability($now, true);

        if ($availability !== RegistrationAvailability::Open) {
            throw new RegistrationNotOpen($availability);
        }

        $roundIds = [];
        $divisionId = null;
        $teams = $this->wholeTeams->readAll($competition, $message->roundIds, $message->answers->teams, null);

        if ($competition->takesRegistrationsByRound()) {
            // Only checked - the places are decided by the confirmation
            $plan = $this->roundRegistrations->plan($competition, null, $message->roundIds, [], $message->divisionId, $now);
            $roundIds = array_map(static fn (RoundChoicePlacement $placement): string => $placement->round->id, $plan->added);
            $divisionId = $plan->division?->id;
        }

        $own = $this->ownQuestions->read($competition, $this->ownQuestions->askedOf($competition, $roundIds), $message->answers->ownAnswers);
        RegistrationAnswersMissing::check($competition->registrationQuestions(), $message->answers, $own->refusals, $teams->refusals);
        $answers = $competition->registrationQuestions()->asked($message->answers)->withOwnAnswers($own->answers)->withTeams($teams->teams);

        // Counted only now and never said: a refusal here would tell that somebody asked for this address before
        if ($this->guestRegistrationEmailLimiter->create($email)->consume()->isAccepted() === false) {
            return;
        }

        if ($this->emailSuppressionRepository->findByEmail($email)?->saidNoToUnaskedMail() === true) {
            return;
        }

        $country = CountryCode::fromCode($message->country)?->name;
        $others = $this->guestRegistrationRepository->ofAddress($competition->id->toString(), $email);

        foreach ($others as $index => $registration) {
            if ($registration->participant?->isDeleted() === true) {
                // Removed by the organiser - their record, with a payment noted on it: a new registration starts over
                unset($others[$index]);
                continue;
            }

            if ($registration->isOf($name) === false) {
                continue;
            }

            if ($registration->isConfirmed()) {
                $this->mailer->sendAlreadyRegistered($registration, $this->notTheirsYet($registration, $roundIds));

                return;
            }

            $registration->askAgain($name, $country, $message->locale, $roundIds, $divisionId, $now);
            $registration->answer($answers, $now);
            $this->mailer->sendConfirmation($registration);

            return;
        }

        if (count($others) >= GuestRegistration::MAX_PEOPLE_PER_ADDRESS) {
            return;
        }

        $registration = new GuestRegistration(Uuid::uuid7(), $competition, $name, $country, $email, $message->locale, $roundIds, $divisionId, $now);
        $registration->answer($answers, $now);
        $this->guestRegistrationRepository->save($registration);
        $this->mailer->sendConfirmation($registration);
    }

    /**
     * What somebody registered already asks for in addition - none when their link cannot change the registration
     *
     * @param list<string> $roundIds
     *
     * @return list<string>
     */
    private function notTheirsYet(GuestRegistration $registration, array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        try {
            $participant = $this->access->participantToChange($registration);
        } catch (GuestRegistrationRefused) {
            return [];
        }

        $theirs = $this->getRoundRegistrations->ofParticipant($registration->competition->id->toString(), $participant->id->toString())->rounds;

        return array_values(array_filter($roundIds, static fn (string $roundId): bool => isset($theirs[$roundId]) === false));
    }
}
