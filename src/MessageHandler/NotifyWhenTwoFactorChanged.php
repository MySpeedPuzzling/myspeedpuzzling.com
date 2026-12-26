<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\TwoFactorChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Security notice, like NotifyWhenOauthIdentityLinked: whoever has a stolen session could lock the owner out with an
 * authenticator of their own, so the owner hears about every change.
 */
#[AsMessageHandler]
final readonly class NotifyWhenTwoFactorChanged
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private PlayerRepository $playerRepository,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(TwoFactorChanged $message): void
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId);

        if ($userAccount === null) {
            return;
        }

        $locale = $this->playerRepository->findByUserId($userAccount->userId)->locale ?? 'en';
        $key = $message->enabled ? 'two_factor_on' : 'two_factor_off';

        $email = (new TemplatedEmail())
            ->to($userAccount->email)
            ->locale($locale)
            ->subject($this->translator->trans($key . '.subject', domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/two_factor_changed.html.twig')
            ->context([
                'key' => $key,
                'accountEmail' => $userAccount->email,
                'changedAt' => ShortDate::dayAndTime($this->clock->now()->setTimezone(new \DateTimeZone('UTC')), $locale) . ' UTC',
                'manageUrl' => $this->urlGenerator->generate('settings_security', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
                'resetPasswordUrl' => $this->urlGenerator->generate('request_password_reset', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
