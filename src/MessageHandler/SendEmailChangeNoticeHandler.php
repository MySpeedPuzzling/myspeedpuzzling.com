<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeZone;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;
use SpeedPuzzling\Web\Value\ShortDate;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Security notice, like NotifyWhenOauthIdentityLinked - but its "Wasn't you?" cannot lead to a new password: that link
 * would go to the new address. The new address is masked: the old mailbox may be somebody else's by now.
 */
#[AsMessageHandler]
final readonly class SendEmailChangeNoticeHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(SendEmailChangeNotice $message): void
    {
        $locale = $this->playerRepository->findByUserId($message->userId)->locale ?? 'en';
        $changedAt = $message->changedAt->setTimezone(new DateTimeZone('UTC'));
        $key = $message->undoToken === null ? 'email_changed_back' : 'email_changed';

        $email = (new TemplatedEmail())
            ->to($message->previousEmail)
            ->locale($locale)
            ->subject($this->translator->trans($key . '.subject', domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/email_changed.html.twig')
            ->context([
                'key' => $key,
                'previousEmail' => $message->previousEmail,
                'newEmail' => NativeAuthPendingConfirmation::maskEmail($message->newEmail) ?? '•••',
                'changedAt' => ShortDate::dayAndTime($changedAt, $locale) . ' UTC',
                'undoableUntil' => ShortDate::dayAndTime($changedAt->modify(sprintf('+%d days', AccountEmailChange::UNDO_DAYS)), $locale) . ' UTC',
                'undoUrl' => $message->undoToken === null ? null : $this->urlGenerator->generate(
                    'undo_email_change',
                    ['token' => $message->undoToken],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
                'contactUrl' => $this->urlGenerator->generate('contact', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
