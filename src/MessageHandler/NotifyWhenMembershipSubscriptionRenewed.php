<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\MembershipSubscriptionRenewed;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsMessageHandler]
readonly final class NotifyWhenMembershipSubscriptionRenewed
{
    public function __construct(
        private MembershipRepository $membershipRepository,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private PlayerAccountEmail $playerAccountEmail,
    ) {
    }

    public function __invoke(MembershipSubscriptionRenewed $event): void
    {
        $membership = $this->membershipRepository->get($event->membershipId->toString());
        $player = $membership->player;
        $playerEmail = $this->playerAccountEmail->ofPlayer($player);

        if ($playerEmail === null) {
            return;
        }

        $playerLocale = $player->locale;
        $subject = $this->translator->trans(
            'subscription_renewed.subject',
            domain: 'emails',
            locale: $playerLocale,
        );

        $email = (new TemplatedEmail())
            ->to($playerEmail)
            ->locale($playerLocale)
            ->subject($subject)
            ->htmlTemplate('emails/subscription_renewed.html.twig')
            ->context([
                'nextBillingPeriod' => $membership->billingPeriodEndsAt !== null ? ShortDate::dayAndTime($membership->billingPeriodEndsAt, $player->locale) : null,
                // Billed by an in-app store: managed there, never on our membership page (H §13.1)
                'store' => $membership->storeSubscription?->store->value,
                'storeManageUrl' => $membership->storeSubscription?->store->managementUrl(),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
