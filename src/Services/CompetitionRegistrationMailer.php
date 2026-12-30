<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\RegistrationPageIsLinked;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Results\RoundChoicePlacement;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Value\RegistrationEmail;
use SpeedPuzzling\Web\Value\RegistrationEmailRound;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The e-mails of managed registration to the player connected to a participant row, in the player's language
 * (docs/features/transactional-emails.md) - or to somebody who registered without an account, at the address they
 * confirmed, with their personal link in place of the event page's (registration.md "Without an account"). Nothing for any
 * other row without a player or a player without an e-mail address.
 *
 * The event's name, entry fee and payment instructions are typed by its organiser: the templates escape them, and
 * label the payment instructions as the organiser's - MySpeedPuzzling does not process payments. The fee and the
 * instructions go out only while the event manages registration and is not over - a waitlist promoted by switching
 * management off, or a status changed after the event, never asks anybody to pay. Nothing goes out while the event is a
 * draft.
 */
readonly final class CompetitionRegistrationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private PlayerAccountEmail $playerAccountEmail,
        private CompetitionDetailUrl $competitionDetailUrl,
        private ClockInterface $clock,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private GuestRegistrationLinks $guestRegistrationLinks,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function send(CompetitionParticipant $participant, RegistrationEmail $kind, null|int $waitlistPosition = null, null|GuestRegistration $guest = null): void
    {
        $this->deliver($participant, $guest, 'competition_registration_' . $kind->value, 'competition_registration.' . $kind->value . '.subject', [
            'waitlistPosition' => $waitlistPosition,
        ]);
    }

    /**
     * People choose their rounds (registration.md "Per round"): what they got in each round they just added - one e-mail
     *
     * @param null|GuestRegistration $guest confirmed in this very transaction - later it is looked up
     */
    public function sendRounds(CompetitionParticipant $participant, RoundChoicePlan $plan, bool $owes, null|GuestRegistration $guest = null): void
    {
        $rounds = array_map(static fn (RoundChoicePlacement $placement): RegistrationEmailRound => new RegistrationEmailRound(
            name: $placement->round->name,
            startsAt: $placement->round->startsAt,
            timezone: $placement->round->timezone,
            startTimeKnown: $placement->round->startTimeKnown,
            dayKnown: $placement->round->dayKnown,
            waitlistPosition: $placement->waitlistPosition,
        ), $plan->added);

        $onlyWaiting = array_all($rounds, static fn (RegistrationEmailRound $round): bool => $round->waitlistPosition !== null);

        $this->deliver($participant, $guest, 'competition_registration_rounds', 'competition_registration.' . ($onlyWaiting ? 'waitlisted' : 'reserved') . '.subject', [
            'rounds' => $rounds,
            'onlyWaiting' => $onlyWaiting,
            // The list is only what they added: said as such, or it reads as if the rounds they had were gone
            'keepsOthers' => $plan->keepsOthers,
            // Nothing to pay for a wait, nor for a place a payment of theirs pays for (RoundPayments)
            'withPayment' => $onlyWaiting === false && $owes,
        ]);
    }

    /**
     * The organiser gave places in these rounds, or noted that they are paid - one e-mail
     *
     * @param bool $owes a place of theirs is still to be paid - the e-mail says how
     * @param list<CompetitionRound> $rounds
     */
    public function sendRoundsOf(CompetitionParticipant $participant, RegistrationEmail $kind, array $rounds, bool $owes = false): void
    {
        $this->deliver($participant, null, 'competition_registration_rounds_' . $kind->value, 'competition_registration.' . $kind->value . '.subject', [
            'rounds' => array_map(static fn (CompetitionRound $round): RegistrationEmailRound => new RegistrationEmailRound(
                name: $round->name,
                startsAt: $round->startsAt,
                timezone: $round->displayTimezone(),
                startTimeKnown: $round->startTimeKnown,
                dayKnown: $round->dayKnown,
            ), $rounds),
            'withPayment' => $owes,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function deliver(CompetitionParticipant $participant, null|GuestRegistration $guest, string $template, string $subject, array $context): void
    {
        // Nothing while the event is a draft (or an edition of a draft series): an organiser may prepare participants on
        // it, and the e-mail would point at a page that answers 404 (docs/features/organizations/README.md, P18)
        if ($participant->competition->isHiddenAsDraft()) {
            return;
        }

        $player = $participant->player;
        $guest = $player === null ? $guest ?? $this->guestRegistrationRepository->findOfParticipant($participant->id->toString()) : null;
        $address = $player !== null ? $this->playerAccountEmail->ofPlayer($player) : $guest?->email;

        if ($address === null) {
            return;
        }

        $locale = ($player !== null ? $player->locale : $guest?->locale) ?? 'en';
        $competition = $participant->competition;
        $paymentDetails = $competition->registrationManaged && $competition->isOver($this->clock->now()) === false;

        $subject = $this->translator->trans(
            $subject,
            ['%competitionName%' => $competition->name],
            domain: 'emails',
            locale: $locale,
        );

        $email = (new TemplatedEmail())
            ->to($address)
            ->locale($locale)
            ->subject($subject)
            ->htmlTemplate('emails/' . $template . '.html.twig')
            ->context([
                'competitionName' => $competition->name,
                'eventUrl' => $guest === null
                    ? $this->competitionDetailUrl->absoluteOf($competition->id->toString(), $locale)
                    : $this->guestRegistrationLinks->of($guest, $locale),
                'guest' => $guest !== null,
                // Only the way to them, never an answer. A guest's own link leads there already
                'registrationUrl' => $guest === null && RegistrationPageIsLinked::at($competition->asksOwnRegistrationQuestions(), EventIsOnline::of($competition))
                    ? $this->urlGenerator->generate('my_registration', ['competitionId' => $competition->id->toString(), '_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL)
                    : null,
                'entryFeeText' => $paymentDetails ? $competition->entryFeeText : null,
                'paymentInstructions' => $paymentDetails ? $competition->paymentInstructions : null,
                // The organiser's own privacy text - for the e-mails that say somebody is registered
                'privacyQuestions' => $competition->registrationManaged && $competition->registrationQuestions()->privacyText !== null ? $competition->registrationQuestions() : null,
                ...$context,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
