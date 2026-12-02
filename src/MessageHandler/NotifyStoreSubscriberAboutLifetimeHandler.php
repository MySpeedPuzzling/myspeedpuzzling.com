<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\NotifyStoreSubscriberAboutLifetime;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsMessageHandler]
readonly final class NotifyStoreSubscriberAboutLifetimeHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PlayerAccountEmail $playerAccountEmail,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(NotifyStoreSubscriberAboutLifetime $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $playerEmail = $this->playerAccountEmail->ofPlayer($player);

        if ($playerEmail === null) {
            return;
        }

        $email = (new TemplatedEmail())
            ->to($playerEmail)
            ->locale($player->locale)
            ->subject($this->translator->trans('lifetime_store_billing.subject', domain: 'emails', locale: $player->locale))
            ->htmlTemplate('emails/lifetime_store_billing.html.twig')
            ->context([
                'store' => $message->store->value,
                'storeManageUrl' => $message->store->managementUrl(),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
