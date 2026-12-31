<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why an e-mail did not arrive, read from the receiving server's own answer (docs/features/email-confirmation.md
 * "Reasons"). SES's sub type alone says next to nothing: every permanent bounce we ever got was "General", also the ones
 * Gmail answered with "the email account that you tried to reach does not exist".
 *
 * The value is the translation key's last part: email_undeliverable.reason.*
 */
enum EmailBounceReason: string
{
    case NoSuchAddress = 'no_email';
    /** Misspelled, closed or switched off - the provider does not say which (Outlook, GMX, WEB.DE, Yahoo) */
    case MailboxUnavailable = 'mailbox_unavailable';
    case NoMailServer = 'domain_not_found';
    case MailboxFull = 'mailbox_full';
    /** They refuse us, not the address: nothing the player can do about it */
    case Blocked = 'blocked';
    /** Not this time: too many e-mails at once, a server that did not answer */
    case Temporary = 'temporary';
    /** SES did not even try: the address bounced before, and we no longer know why */
    case BouncedBefore = 'suppressed';
    case Unknown = 'general';

    /** SES sub types of an address on its own suppression list - the answer is SES's, not the receiving server's */
    public const array SUPPRESSED_BY_SES = ['Suppressed', 'OnAccountSuppressionList'];

    private const string MAILBOX_FULL = '/(?<![\d.])[45]\.2\.2(?![\d.])|over ?quota|quota exceeded|exceeded storage|out of storage|(?:mailbox|inbox|folder)(?: is)? full/i';
    private const string BLOCKED = '/(?<![\d.])[45]\.7\.\d{1,3}(?![\d.])|block ?list|black ?list|spamhaus|\bspam\b|reputation/i';
    private const string NO_MAIL_SERVER = '/(?<![\d.])5\.1\.2(?![\d.])/';
    private const string NO_SUCH_ADDRESS = '/(?<![\d.])5\.1\.(?:0|1|10)(?![\d.])|does(?: not|n\'t) exist|(?:user|recipient|address|mailbox) (?:is )?unknown|unknown (?:user|recipient|address|mailbox)|no such (?:user|recipient|address|mailbox)|recipient (?:address )?rejected|(?:user|recipient|address|mailbox) not found|invalid (?:recipient|mailbox)|doesn\'t have an? \S+ account/i';
    private const string MAILBOX_UNAVAILABLE = '/(?<![\d.])5\.2\.1(?![\d.])|mailbox (?:is )?(?:unavailable|disabled|inactive|not available)|account (?:is |has been |that you tried to reach is )?(?:disabled|inactive|suspended)/i';

    /**
     * @param bool $permanent SES gave the address up for good; without it nothing says the address itself is wrong
     */
    public static function read(bool $permanent, null|string $subType, null|string $answer): self
    {
        $answer ??= '';

        return match (true) {
            $subType === SesEvent::MAILBOX_FULL_SUB_TYPE, preg_match(self::MAILBOX_FULL, $answer) === 1 => self::MailboxFull,
            preg_match(SesEvent::INVALID_DOMAIN_PATTERN, $answer) === 1,
            preg_match(SesEvent::DOMAIN_NOT_FOUND_PATTERN, $answer) === 1,
            preg_match(self::NO_MAIL_SERVER, $answer) === 1 => self::NoMailServer,
            // Before the address: "550 5.7.1 recipient rejected, your server is on our block list"
            $subType === 'ContentRejected', preg_match(self::BLOCKED, $answer) === 1 => self::Blocked,
            // "Recipient address rejected: greylisted" and Gmail's "5.2.1 … receiving mail at a rate" pass by themselves
            $permanent === false => self::Temporary,
            $subType === 'NoEmail', preg_match(self::NO_SUCH_ADDRESS, $answer) === 1 => self::NoSuchAddress,
            preg_match(self::MAILBOX_UNAVAILABLE, $answer) === 1 => self::MailboxUnavailable,
            in_array($subType, self::SUPPRESSED_BY_SES, true) => self::BouncedBefore,
            default => self::Unknown,
        };
    }

    /**
     * Null for an address blocked by hand: the team wrote the reason itself (EmailSuppression::$reason)
     */
    public static function ofSuppression(EmailSuppressionSource $source, null|string $subType, null|string $answer): null|self
    {
        return match ($source) {
            EmailSuppressionSource::HardBounce => self::read(true, $subType, $answer),
            EmailSuppressionSource::DomainNotFound => self::NoMailServer,
            EmailSuppressionSource::MailboxFull => self::MailboxFull,
            EmailSuppressionSource::Manual, EmailSuppressionSource::InvitationComplaint, EmailSuppressionSource::AnswerReminderComplaint => null,
        };
    }

    /**
     * What the audit log kept of a bounce ("Permanent/General smtp; 550 5.1.1 …", ProcessSesEventHandler), null when it
     * means nothing. SES books an out-of-office reply as a transient bounce a few seconds after the delivery, without any
     * answer of a server: such an e-mail did arrive.
     */
    public static function ofAuditLog(null|BounceType $type, null|string $recorded, bool $afterDelivery): null|self
    {
        if ($type === null) {
            return null;
        }

        preg_match('#^\w*/(\w*)\s*(.*)$#s', $recorded ?? '', $parts);
        $reason = self::read($type === BounceType::Hard, ($parts[1] ?? '') !== '' ? $parts[1] : null, $parts[2] ?? $recorded);

        return $afterDelivery && in_array($reason, [self::Temporary, self::Unknown], true) ? null : $reason;
    }

    /**
     * The receiving side said that nothing will ever arrive at this address: only another address helps
     */
    public function provesTheAddressWrong(): bool
    {
        return match ($this) {
            self::NoSuchAddress, self::MailboxUnavailable, self::NoMailServer => true,
            self::MailboxFull, self::Blocked, self::Temporary, self::BouncedBefore, self::Unknown => false,
        };
    }
}
