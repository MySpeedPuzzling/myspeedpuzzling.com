<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\EmailConfirmationCode;
use SpeedPuzzling\Web\Services\EmailVerificationTokenSigner;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends (or re-sends) the "confirm your email address" link. The token is
 * stateless (EmailVerificationTokenSigner) and binds the address it was sent to,
 * so an outstanding link dies the moment the account email changes.
 *
 * An account that is already verified, or gone, is a silent no-op - the callers
 * (registration, change-email, the resend button) must not behave differently.
 */
#[AsMessageHandler]
final readonly class SendEmailVerificationLinkHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private PlayerRepository $playerRepository,
        private EmailVerificationTokenSigner $tokenSigner,
        private EmailConfirmationCode $emailConfirmationCode,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendEmailVerificationLink $message): void
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId);

        if ($userAccount === null) {
            $this->logger->info('Email verification link requested for an unknown account');

            return;
        }

        if ($userAccount->emailVerifiedAt !== null) {
            return;
        }

        // What bounced before this moment is no answer to this e-mail (EmailConfirmation)
        $userAccount->emailConfirmationSent($this->clock->now());

        $expiresAt = $this->clock->now()->modify(EmailVerificationTokenSigner::LIFETIME);
        $token = $this->tokenSigner->generate($userAccount, $expiresAt);

        $verificationUrl = $this->urlGenerator->generate(
            'verify_email',
            ['token' => $token],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        $player = $this->playerRepository->findByUserId($userAccount->userId);
        $locale = $player !== null && $player->locale !== null
            ? $player->locale
            : $message->fallbackLocale;

        // One mail, two ways (docs/features/email-confirmation.md): the code for the page that asked, the link anywhere
        $code = $this->emailConfirmationCode->current($userAccount);

        $email = (new TemplatedEmail())
            ->to($userAccount->email)
            ->locale($locale)
            // The code in the subject: readable in the notification, no app switch
            ->subject($this->translator->trans('verify_email.subject', ['%code%' => $code], domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/verify_email.html.twig')
            ->context([
                'verificationUrl' => $verificationUrl,
                'code' => $code,
                'expiresInHours' => EmailVerificationTokenSigner::LIFETIME_HOURS,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);

        $this->logger->info('Email verification link issued', [
            'user_id' => $userAccount->userId,
        ]);
    }
}
