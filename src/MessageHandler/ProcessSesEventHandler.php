<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailAuditLog;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\ProcessSesEvent;
use SpeedPuzzling\Web\Message\PushNewsletterSubscriberToListmonk;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Repository\EmailAuditLogRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\NewsletterSubscriberRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Value\BounceType;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use SpeedPuzzling\Web\Value\MailboxFullRule;
use SpeedPuzzling\Web\Value\MailStream;
use SpeedPuzzling\Web\Value\SesEvent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What an SES event changes (docs/features/mass-mailing/README.md, rules decided by Jan 2026-10-12):
 *
 * - delivery / first open / first click / complaint → stamped on the message's email_audit_log row (the row is
 *   found by the `audit_id` tag; a pruned row is simply skipped);
 * - hard bounce → the address is suppressed: no more notifications, the player sees a banner; transactional mail
 *   is still tried;
 * - a transient bounce saying the recipient's domain is not in DNS, a second time at least a day after the first →
 *   suppressed the same way (SES never calls a mistyped domain permanent; one DNS hiccup on their side is not enough);
 *   SES's "5.4.4 Invalid domain" (a domain that cannot exist, gmail.coma) → suppressed on the first one;
 * - a full inbox on MailboxFullRule::BOUNCES e-mails within MailboxFullRule::WITHIN_DAYS → notifications pause until a
 *   delivery to the address (which lifts it) or MailboxFullRule::EXPIRES_AFTER_DAYS;
 * - a confirmation e-mail delivered to an address that bounced before it → no longer suppressed: the player said the address
 *   is right and asked for another try (docs/features/email-confirmation.md);
 * - a provider that blocks us (EmailBounceReason::Blocked) → a warning also when SES calls it transient: only we can do
 *   something about it;
 * - complaint → only the kind of e-mail complained about is switched off: newsletter, activity digest ("We miss
 *   you" included), unread-messages digest or "Your results"; a claim invitation (participant-linking.md R8) puts the
 *   address on the suppression list as `invitation_complaint` - no claim invitation from any event any more, nothing
 *   else held back; the link of a registration without an account (registration.md) the same way, and both stop. A complaint about any other transactional e-mail changes nothing.
 *
 * Every hard bounce and every complaint is a warning (→ Sentry, grouped by stream): Jan wants to know when one
 * appears (2026-10-14). Addresses stay out of the log - the audit row id leads to them.
 *
 * Events can arrive twice and out of order; everything here is idempotent.
 */
#[AsMessageHandler]
readonly final class ProcessSesEventHandler
{
    private const array ACTIVITY_DIGEST_EMAIL_TYPES = ['content_digest_activity', 'content_digest_miss_you'];
    private const string UNREAD_DIGEST_EMAIL_TYPE = 'unread_digest';
    private const string RESULT_REVIEW_EMAIL_TYPE = 'result_review';
    // Mail to an address somebody else may have typed: the organiser's claim invitation, a registration without an account
    private const array UNASKED_EMAIL_TYPES = ['participant_claim_invitation', 'guest_registration_confirm', 'guest_registration_already'];
    private const string DOMAIN_NOT_FOUND_AGAIN_AFTER = '-24 hours';
    private const string TOPIC_VALIDATION_MESSAGE = 'Successfully validated SNS topic for Amazon SES event publishing';

    public function __construct(
        private EmailAuditLogRepository $emailAuditLogRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private UserAccountRepository $userAccountRepository,
        private PlayerRepository $playerRepository,
        private NewsletterSubscriberRepository $newsletterSubscriberRepository,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ProcessSesEvent $message): void
    {
        // SES posts this plain text (no JSON) whenever an event destination is created or changed
        if (str_starts_with($message->eventJson, self::TOPIC_VALIDATION_MESSAGE)) {
            $this->logger->info('SES validated the SNS topic of an event destination', [
                'sns_message_id' => $message->snsMessageId,
            ]);

            return;
        }

        try {
            $event = SesEvent::fromJson($message->eventJson);
        } catch (\JsonException | \InvalidArgumentException $exception) {
            // Signed by SNS, so it came from AWS - a shape we do not understand is worth a look
            $this->logger->warning('SES event could not be read', [
                'exception' => $exception,
                'sns_message_id' => $message->snsMessageId,
            ]);

            return;
        }

        // The sandbox sends through the same SES account: its bounces and complaints are about sandbox mail
        if ($event->isFromSandbox()) {
            $this->logger->info('SES event of a sandbox e-mail ignored', [
                'sns_message_id' => $message->snsMessageId,
                'type' => $event->type,
            ]);

            return;
        }

        $auditLog = $this->auditLog($event);

        switch ($event->type) {
            case 'Delivery':
                $auditLog?->markAsDelivered($event->occurredAt);
                $this->liftWhatWasDelivered($event, $auditLog);
                break;

            case 'Open':
                $auditLog?->markAsOpened($event->occurredAt);
                break;

            case 'Click':
                $auditLog?->markAsClicked($event->occurredAt);
                break;

            case 'Bounce':
                $auditLog?->recordBounce(
                    $event->isPermanentBounce() ? BounceType::Hard : BounceType::Soft,
                    $event->occurredAt,
                    trim(sprintf('%s/%s %s', $event->bounceType, $event->bounceSubType, $event->diagnosticCode ?? '')),
                );

                if ($event->isInvalidDomainBounce()) {
                    $this->suppress($event, $auditLog, $event->recipients, EmailSuppressionSource::DomainNotFound);
                    $this->logger->warning('E-mail domain is invalid', [
                        'stream' => $event->stream?->value,
                        'email_type' => $this->emailType($event, $auditLog),
                        'audit_log_id' => $event->auditLogId,
                    ]);
                } elseif ($event->isDomainNotFoundBounce()) {
                    $this->suppressWhenDomainNotFoundBefore($event, $auditLog);
                }

                if ($event->isMailboxFullBounce()) {
                    $this->suppressWhenMailboxFullAgain($event, $auditLog);
                }

                if ($event->isPermanentBounce()) {
                    $this->suppress($event, $auditLog, $event->recipients, EmailSuppressionSource::HardBounce);
                    $this->logger->warning('E-mail hard bounced', [
                        'stream' => $event->stream?->value,
                        'email_type' => $this->emailType($event, $auditLog),
                        'bounce_sub_type' => $event->bounceSubType,
                        // Receiving servers often quote the address in their answer
                        'diagnostic_code' => self::withoutAddresses($event->diagnosticCode),
                        'audit_log_id' => $event->auditLogId,
                    ]);
                } elseif (EmailBounceReason::read(false, $event->bounceSubType, $event->diagnosticCode) === EmailBounceReason::Blocked) {
                    $this->logger->warning('A mail provider blocks our e-mails', [
                        'stream' => $event->stream?->value,
                        'email_type' => $this->emailType($event, $auditLog),
                        'bounce_sub_type' => $event->bounceSubType,
                        'diagnostic_code' => self::withoutAddresses($event->diagnosticCode),
                        'audit_log_id' => $event->auditLogId,
                    ]);
                }
                break;

            case 'Complaint':
                $auditLog?->markAsComplained($event->occurredAt);
                $this->applyComplaint($event, $auditLog);
                break;

            case 'Reject':
            case 'Rendering Failure':
                $this->logger->warning('SES did not send an e-mail', [
                    'type' => $event->type,
                    'email_type' => $event->emailType,
                    'audit_log_id' => $event->auditLogId,
                ]);
                break;
        }
    }

    private static function withoutAddresses(null|string $answer): null|string
    {
        return $answer === null ? null : preg_replace('/[^\s<>"\'(),;:\[\]]+@[^\s<>"\'(),;:\[\]]+/', '<address>', $answer);
    }

    private function auditLog(SesEvent $event): null|EmailAuditLog
    {
        if ($event->auditLogId === null || !Uuid::isValid($event->auditLogId)) {
            return null;
        }

        return $this->emailAuditLogRepository->find(Uuid::fromString($event->auditLogId));
    }

    private function emailType(SesEvent $event, null|EmailAuditLog $auditLog): null|string
    {
        return $event->stream === MailStream::Newsletter ? 'newsletter' : ($event->emailType ?? $auditLog?->emailType);
    }

    /**
     * @param list<string> $recipients
     */
    private function suppress(SesEvent $event, null|EmailAuditLog $auditLog, array $recipients, EmailSuppressionSource $source): void
    {
        $emailType = $this->emailType($event, $auditLog);

        foreach ($recipients as $recipient) {
            $suppression = $this->emailSuppressionRepository->findByEmail($recipient);

            if ($suppression !== null) {
                $suppression->bouncedAgain($event->occurredAt, $event->bounceSubType, $event->diagnosticCode, $emailType, $source);

                continue;
            }

            $this->emailSuppressionRepository->save(new EmailSuppression(
                Uuid::uuid7(),
                EmailSuppression::canonicalize($recipient),
                $event->occurredAt,
                $event->bounceSubType,
                $event->diagnosticCode,
                $emailType,
                $source,
            ));
        }
    }

    private function suppressWhenDomainNotFoundBefore(SesEvent $event, null|EmailAuditLog $auditLog): void
    {
        $before = $event->occurredAt->modify(self::DOMAIN_NOT_FOUND_AGAIN_AFTER);
        $recipients = array_values(array_filter(
            $event->recipients,
            fn (string $recipient): bool => $this->emailAuditLogRepository->hasDomainNotFoundBounce($recipient, $before),
        ));

        if ($recipients === []) {
            return;
        }

        $this->suppress($event, $auditLog, $recipients, EmailSuppressionSource::DomainNotFound);
        $this->logger->warning('E-mail domain not found again', [
            'stream' => $event->stream?->value,
            'email_type' => $this->emailType($event, $auditLog),
            'audit_log_id' => $event->auditLogId,
        ]);
    }

    private function suppressWhenMailboxFullAgain(SesEvent $event, null|EmailAuditLog $auditLog): void
    {
        $since = $event->occurredAt->modify(sprintf('-%d days', MailboxFullRule::WITHIN_DAYS));
        $recipients = array_values(array_filter(
            $event->recipients,
            function (string $recipient) use ($since, $auditLog): bool {
                $existing = $this->emailSuppressionRepository->findByEmail($recipient);

                // Already suppressed for a stronger reason - a full inbox changes nothing there. A complaint about one
                // kind of mail is no stronger: notifications pause too (the complaint is kept beside it)
                if ($existing !== null && $existing->source !== EmailSuppressionSource::MailboxFull && $existing->source->isComplaint() === false) {
                    return false;
                }

                return $this->emailAuditLogRepository->countMailboxFullBounces($recipient, $since, $auditLog?->id) + 1 >= MailboxFullRule::BOUNCES;
            },
        ));

        if ($recipients === []) {
            return;
        }

        // Routine (the person empties the inbox or not) - counted in Loki, never a Sentry issue
        $this->suppress($event, $auditLog, $recipients, EmailSuppressionSource::MailboxFull);
        $this->logger->info('E-mail inbox full again, notifications paused', [
            'stream' => $event->stream?->value,
            'email_type' => $this->emailType($event, $auditLog),
            'audit_log_id' => $event->auditLogId,
        ]);
    }

    private function liftWhatWasDelivered(SesEvent $event, null|EmailAuditLog $auditLog): void
    {
        $ofConfirmation = $this->emailType($event, $auditLog) === SendEmailVerificationLink::EMAIL_TYPE;

        foreach ($event->recipients as $recipient) {
            $suppression = $this->emailSuppressionRepository->findByEmail($recipient);

            if ($suppression !== null && $suppression->isLiftedByDelivery($ofConfirmation, $event->occurredAt) && $suppression->lift($event->occurredAt)) {
                $this->emailSuppressionRepository->delete($suppression);
            }
        }
    }

    private function applyComplaint(SesEvent $event, null|EmailAuditLog $auditLog): void
    {
        $emailType = $event->emailType ?? $auditLog?->emailType;

        foreach ($event->recipients as $recipient) {
            if ($event->stream === MailStream::Newsletter) {
                $this->turnOffNewsletter($recipient, $event->occurredAt);

                continue;
            }

            // Sent to an address somebody else may have typed in, an account or not: the address itself says no
            if ($emailType !== null && in_array($emailType, self::UNASKED_EMAIL_TYPES, true)) {
                $existing = $this->emailSuppressionRepository->findByEmail($recipient);

                if ($existing === null) {
                    $this->emailSuppressionRepository->save(EmailSuppression::invitationComplaint(Uuid::uuid7(), $recipient, $event->occurredAt, $emailType));
                } else {
                    // On the list for another reason (a full inbox that expires or is lifted later): the complaint is
                    // kept beside it
                    $existing->complainedAboutInvitation($event->occurredAt);
                }

                continue;
            }

            // An event's e-mail about missing answers, with an account or without: no such mail from any event, nothing else
            if ($emailType === SendAnswerReminderHandler::EMAIL_TYPE) {
                $existing = $this->emailSuppressionRepository->findByEmail($recipient);

                if ($existing === null) {
                    $this->emailSuppressionRepository->save(EmailSuppression::answerReminderComplaint(Uuid::uuid7(), $recipient, $event->occurredAt, $emailType));
                } else {
                    $existing->complainedAboutAnswerReminder($event->occurredAt);
                }

                continue;
            }

            $player = $this->playerByEmail($recipient);

            if ($player === null) {
                continue;
            }

            if (in_array($emailType, self::ACTIVITY_DIGEST_EMAIL_TYPES, true)) {
                $player->changeContentDigestFrequency(ContentDigestFrequency::Off);
            } elseif ($emailType === self::UNREAD_DIGEST_EMAIL_TYPE) {
                $player->changeEmailNotificationsEnabled(false);
            } elseif ($emailType === self::RESULT_REVIEW_EMAIL_TYPE) {
                $player->changeResultEmailsEnabled(false);
            }
        }

        $this->logger->warning('E-mail marked as spam', [
            'stream' => $event->stream?->value,
            'email_type' => $this->emailType($event, $auditLog),
            'audit_log_id' => $event->auditLogId,
        ]);
    }

    /**
     * The app is the source of truth for the newsletter: switched off here, pushed to Listmonk, and the sync never
     * switches it back on (only the person can)
     */
    private function turnOffNewsletter(string $email, \DateTimeImmutable $at): void
    {
        $player = $this->playerByEmail($email);
        $player?->changeNewsletterEnabled(false);

        $subscriber = $this->newsletterSubscriberRepository->findByEmail($email);
        $subscriber?->unsubscribe($at);

        if ($player !== null || $subscriber !== null) {
            $this->messageBus->dispatch(new PushNewsletterSubscriberToListmonk($email));
        }
    }

    private function playerByEmail(string $email): null|Player
    {
        $userAccount = $this->userAccountRepository->findByEmail($email);

        return $userAccount === null ? null : $this->playerRepository->findByUserId($userAccount->userId);
    }
}
