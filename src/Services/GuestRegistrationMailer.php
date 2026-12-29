<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\GuestRegistration;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Value\RegistrationEmailRound;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The two e-mails to an address nobody proved yet (docs/features/competitions-management/registration.md "Without an
 * account"): the link to confirm, and "you are registered already". Neither repeats the typed name - somebody else's
 * mailbox must not become a place to deliver text to. Transactional stream; a complaint stops both for the address
 * (ProcessSesEventHandler). Everything after the confirmation is CompetitionRegistrationMailer's.
 */
readonly final class GuestRegistrationMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private GuestRegistrationLinks $links,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionDetailUrl $competitionDetailUrl,
    ) {
    }

    public function sendConfirmation(GuestRegistration $registration): void
    {
        $this->deliver($registration, 'confirm', $this->links->of($registration, $registration->locale), [
            'hours' => GuestRegistration::CONFIRM_WITHIN_HOURS,
            'rounds' => $this->rounds($registration->roundIds),
        ]);
    }

    /**
     * @param list<string> $newRoundIds asked for this time and not theirs yet: the mail names them and its button opens the
     *     registration with them ticked - it adds nothing by itself
     */
    public function sendAlreadyRegistered(GuestRegistration $registration, array $newRoundIds = []): void
    {
        $this->deliver($registration, 'already', $this->links->of($registration, $registration->locale, $newRoundIds), [
            'rounds' => $this->rounds($newRoundIds),
        ]);
    }

    /**
     * @param list<string> $roundIds
     *
     * @return list<RegistrationEmailRound>
     */
    private function rounds(array $roundIds): array
    {
        return array_map(static fn (CompetitionRound $round): RegistrationEmailRound => new RegistrationEmailRound(
            name: $round->name,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            startTimeKnown: $round->startTimeKnown,
            dayKnown: $round->dayKnown,
        ), array_map($this->roundRepository->get(...), $roundIds));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function deliver(GuestRegistration $registration, string $kind, string $linkUrl, array $context): void
    {
        $locale = $registration->locale;

        $email = (new TemplatedEmail())
            ->to($registration->email)
            ->locale($locale)
            ->subject($this->translator->trans('guest_registration.' . $kind . '.subject', ['%event%' => $registration->competition->name], domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/guest_registration_' . $kind . '.html.twig')
            ->context([
                'locale' => $locale,
                'eventName' => $registration->competition->name,
                'linkUrl' => $linkUrl,
                'eventUrl' => $this->competitionDetailUrl->absoluteOf($registration->competition->id->toString(), $locale),
                ...$context,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
