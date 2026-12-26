<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Events\MembershipStarted;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsMessageHandler]
readonly final class NotifyWhenMembershipStarted
{
    public function __construct(
        private MembershipRepository $membershipRepository,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private PlayerAccountEmail $playerAccountEmail,
    ) {
    }

    /**
     * @throws MembershipNotFound
     */
    public function __invoke(MembershipStarted $message): void
    {
        $membership = $this->membershipRepository->get($message->membershipId->toString());
        $player = $membership->player;
        $playerEmail = $this->playerAccountEmail->ofPlayer($player);

        if ($playerEmail === null) {
            return;
        }

        $playerLocale = $player->locale;

        if ($membership->isFreeTrial() && $membership->billingPeriodEndsAt === null) {
            $subject = $this->translator->trans(
                'free_trial_started.subject',
                domain: 'emails',
                locale: $playerLocale,
            );

            $email = (new TemplatedEmail())
                ->to($playerEmail)
                ->locale($player->locale)
                ->subject($subject)
                ->htmlTemplate('emails/free_trial_started.html.twig')
                ->context([
                    'trialEndsAt' => $membership->trialEndsAt !== null ? ShortDate::day($membership->trialEndsAt, $player->locale) : null,
                    'playerId' => $player->id->toString(),
                ]);
            $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

            $this->mailer->send($email);

            return;
        }

        // A grant that had ended before it started (a store review account in the "expired" state) is no news
        if (
            $membership->billingPeriodEndsAt === null
            && $membership->grantedUntil !== null
            && $membership->grantedUntil <= $membership->createdAt
        ) {
            return;
        }

        if ($membership->billingPeriodEndsAt === null) {
            $subject = $this->translator->trans(
                'membership_granted.subject',
                domain: 'emails',
                locale: $playerLocale,
            );

            $email = (new TemplatedEmail())
                ->to($playerEmail)
                ->locale($player->locale)
                ->subject($subject)
                ->htmlTemplate('emails/membership_granted.html.twig')
                ->context([
                    // A granted membership runs until `grantedUntil` - `endsAt` belongs to subscriptions and
                    // was always empty here. A lifetime grant has no date worth printing.
                    'membershipExpiresAt' => $membership->hasLifetimeGrant()
                        ? null
                        : ($membership->grantedUntil !== null ? ShortDate::day($membership->grantedUntil, $player->locale) : null),
                ]);
            $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

            $this->mailer->send($email);
        }

        if ($membership->billingPeriodEndsAt !== null) {
            $subject = $this->translator->trans(
                'membership_subscribed.subject',
                domain: 'emails',
                locale: $playerLocale,
            );

            $email = (new TemplatedEmail())
                ->to($playerEmail)
                ->locale($player->locale)
                ->subject($subject)
                ->htmlTemplate('emails/membership_subscribed.html.twig')
                ->context([
                    'nextBillingPeriod' => ShortDate::dayAndTime($membership->billingPeriodEndsAt, $player->locale),
                    // Billed by an in-app store: managed there, never on our membership page (H §13.1)
                    'store' => $membership->storeSubscription?->store->value,
                    'storeManageUrl' => $membership->storeSubscription?->store->managementUrl(),
                ]);
            $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

            $this->mailer->send($email);
        }
    }
}
