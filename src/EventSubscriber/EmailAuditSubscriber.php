<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\CreateEmailAuditLog;
use SpeedPuzzling\Web\Message\RecordEmailSendFailure;
use SpeedPuzzling\Web\Message\RecordEmailSendSuccess;
use SpeedPuzzling\Web\Services\Logging\OnlineTokenRedactor;
use SpeedPuzzling\Web\Services\Mailer\SesMessageHeaders;
use SpeedPuzzling\Web\Value\MailStream;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Contracts\Service\ResetInterface;

final class EmailAuditSubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * Digest emails ship at bulk volume — storing full bodies and SMTP transcripts for
     * them would grow the audit table by gigabytes per month (content-digest README §12).
     */
    private const string SKIP_BODY_EMAIL_TYPE_PREFIX = 'content_digest';

    /** @var array<int, string> spl_object_id => audit log UUID */
    private array $pendingAuditIds = [];

    /** @var array<int, null|string> spl_object_id => email type captured before rendering */
    private array $pendingEmailTypes = [];

    /** @var array<int, true> spl_object_id => skip smtp debug log for this message */
    private array $pendingSkipDebug = [];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        private readonly OnlineTokenRedactor $tokenRedactor,
        private readonly string $bounceEmailDomain,
    ) {
    }

    /**
     * @return array<string, array<int, array{0: string, 1: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => [
                // BEFORE MessageListener (priority 0) which renders TemplatedEmail
                // and clears the template reference via markAsRendered().
                ['captureEmailType', 100],
                // AFTER MessageListener which applies the global From header
                // (required for generateMessageId()) and renders the body.
                ['onMessage', -100],
            ],
            SentMessageEvent::class => [['onSentMessage', 0]],
            FailedMessageEvent::class => [['onFailedMessage', 0]],
        ];
    }

    public function captureEmailType(MessageEvent $event): void
    {
        if ($event->isQueued()) {
            return;
        }

        $message = $event->getMessage();

        if (!$message instanceof TemplatedEmail) {
            return;
        }

        $template = $message->getHtmlTemplate();

        if ($template === null) {
            return;
        }

        $this->pendingEmailTypes[spl_object_id($message)] = basename($template, '.html.twig');
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->isQueued()) {
            return;
        }

        $message = $event->getMessage();

        // Always taken off: it only carries the stream from MailStreamRouting to here
        $stream = $message instanceof Message ? SesMessageHeaders::takeStream($message->getHeaders()) : MailStream::Transactional;

        if (!$message instanceof Email || $message->getTo() === []) {
            return;
        }

        $objectId = spl_object_id($message);

        try {
            // Ensure the message has a Message-ID header so we can correlate
            // bounces back to this audit log entry. Symfony adds one later in
            // SentMessage, but only to an inner clone — we'd lose the value.
            // generateMessageId() requires From or Sender to derive the domain part.
            $headers = $message->getHeaders();

            if (!$headers->has('Message-ID') && ($headers->has('From') || $headers->has('Sender'))) {
                $headers->addIdHeader('Message-ID', $message->generateMessageId());
            }

            $emailType = $this->pendingEmailTypes[$objectId] ?? $this->extractEmailTypeFromMessage($message);
            $skipBody = $emailType !== null && str_starts_with($emailType, self::SKIP_BODY_EMAIL_TYPE_PREFIX);

            if ($skipBody) {
                $this->pendingSkipDebug[$objectId] = true;
            }

            $envelope = $this->messageBus->dispatch(new CreateEmailAuditLog(
                recipientEmail: $message->getTo()[0]->getAddress(),
                subject: $message->getSubject() ?? '',
                transportName: SesMessageHeaders::transportLabel($event->getTransport()),
                emailType: $emailType,
                bodyHtml: $skipBody ? null : $this->readBody($message->getHtmlBody()),
                bodyText: $skipBody ? null : $this->readBody($message->getTextBody()),
            ));

            /** @var HandledStamp $handledStamp */
            $handledStamp = $envelope->last(HandledStamp::class);
            /** @var string $auditLogId */
            $auditLogId = $handledStamp->getResult();

            $this->pendingAuditIds[$objectId] = $auditLogId;

            // Over SES: the stream's configuration set (which events come back) + tags naming this audit row.
            // Decided per attempt - a fallback attempt through Seznam (MailStreamRouting) gets none of it
            if (SesMessageHeaders::isSes($event->getTransport())) {
                SesMessageHeaders::apply($headers, $stream, $auditLogId, $emailType);
            }

            if ($this->bounceEmailDomain !== '') {
                $verpAddress = 'bounce+' . $auditLogId . '@' . $this->bounceEmailDomain;
                $event->getEnvelope()->setSender(new Address($verpAddress));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create email audit log', [
                'exception' => $e,
            ]);
        } finally {
            unset($this->pendingEmailTypes[$objectId]);
        }
    }

    public function onSentMessage(SentMessageEvent $event): void
    {
        try {
            $sentMessage = $event->getMessage();
            $originalMessage = $sentMessage->getOriginalMessage();
            $objectId = spl_object_id($originalMessage);

            if (!isset($this->pendingAuditIds[$objectId])) {
                return;
            }

            // The Message-ID header was set in onMessage — this is what bounces reference.
            // SentMessage::getMessageId() may have been overwritten by the SMTP transport
            // with the MTA queue ID (parsed from "250 OK queued as XYZ" response).
            $messageIdHeader = $this->extractMessageIdHeader($originalMessage);
            $mtaOrHeader = $sentMessage->getMessageId();
            $mtaQueueId = ($messageIdHeader !== null && $mtaOrHeader !== $messageIdHeader) ? $mtaOrHeader : null;

            $this->messageBus->dispatch(new RecordEmailSendSuccess(
                auditLogId: $this->pendingAuditIds[$objectId],
                messageId: $messageIdHeader ?? $mtaOrHeader,
                mtaQueueId: $mtaQueueId,
                smtpDebugLog: isset($this->pendingSkipDebug[$objectId]) ? '' : self::redactSmtpCredentials($sentMessage->getDebug()),
            ));

            unset($this->pendingAuditIds[$objectId], $this->pendingSkipDebug[$objectId]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update email audit log on sent', [
                'exception' => $e,
            ]);
        }
    }

    public function onFailedMessage(FailedMessageEvent $event): void
    {
        try {
            $objectId = spl_object_id($event->getMessage());

            if (!isset($this->pendingAuditIds[$objectId])) {
                return;
            }

            $error = $event->getError();
            $debugLog = $error instanceof TransportExceptionInterface ? $error->getDebug() : null;

            $this->messageBus->dispatch(new RecordEmailSendFailure(
                auditLogId: $this->pendingAuditIds[$objectId],
                errorMessage: $error->getMessage(),
                smtpDebugLog: ($debugLog === null || isset($this->pendingSkipDebug[$objectId])) ? null : self::redactSmtpCredentials($debugLog),
            ));

            unset($this->pendingAuditIds[$objectId], $this->pendingSkipDebug[$objectId]);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update email audit log on failure', [
                'exception' => $e,
            ]);
        }
    }

    /**
     * The transport debug log contains the verbatim SMTP conversation - including
     * the AUTH exchange, where the client lines are base64-encoded credentials.
     * Redact them before anything is persisted: every client line answering a
     * "334" challenge (AUTH LOGIN) and the inline blob of AUTH PLAIN.
     */
    public static function redactSmtpCredentials(string $debug): string
    {
        $debug = (string) preg_replace('/(> AUTH PLAIN )\S+/', '$1[redacted]', $debug);

        $lines = explode("\n", $debug);

        foreach ($lines as $i => $line) {
            if ($i > 0 && str_contains($lines[$i - 1], '< 334') && preg_match('/^(\[[^\]]*\] )?> /', $line, $matches) === 1) {
                $lines[$i] = ($matches[1] ?? '') . '> [redacted]';
            }
        }

        return implode("\n", $lines);
    }

    public function reset(): void
    {
        $this->pendingAuditIds = [];
        $this->pendingEmailTypes = [];
        $this->pendingSkipDebug = [];
    }

    private function extractEmailTypeFromMessage(Email $message): null|string
    {
        if (!$message instanceof TemplatedEmail) {
            return null;
        }

        $template = $message->getHtmlTemplate();

        if ($template === null) {
            return null;
        }

        return basename($template, '.html.twig');
    }

    /**
     * As it is stored, never as it is sent: without the tokens of personal links (a registration without an account, a
     * claim invitation, a password reset…) - a copy of the database must not open them for the 90 days a body is kept.
     *
     * @param resource|string|null $body
     */
    private function readBody(mixed $body): null|string
    {
        if ($body === null) {
            return null;
        }

        $contents = is_string($body) ? $body : stream_get_contents($body);

        return $contents === false ? null : $this->tokenRedactor->redact($contents);
    }

    private function extractMessageIdHeader(\Symfony\Component\Mime\RawMessage $message): null|string
    {
        if (!$message instanceof \Symfony\Component\Mime\Message) {
            return null;
        }

        $header = $message->getHeaders()->get('Message-ID');

        if (!$header instanceof \Symfony\Component\Mime\Header\IdentificationHeader) {
            return null;
        }

        return $header->getId();
    }
}
