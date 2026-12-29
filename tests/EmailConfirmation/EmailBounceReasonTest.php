<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EmailConfirmation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\BounceType;
use SpeedPuzzling\Web\Value\EmailBounceReason;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use SpeedPuzzling\Web\Value\MailProviderName;

/**
 * The servers' own words, as they came back to us (addresses and hosts made up)
 */
final class EmailBounceReasonTest extends TestCase
{
    #[DataProvider('provideAnswers')]
    public function testWhatTheReceivingServerMeant(EmailBounceReason $expected, bool $permanent, null|string $subType, null|string $answer): void
    {
        self::assertSame($expected, EmailBounceReason::read($permanent, $subType, $answer));
    }

    /**
     * @return iterable<string, array{EmailBounceReason, bool, null|string, null|string}>
     */
    public static function provideAnswers(): iterable
    {
        yield 'Gmail, no such account' => [EmailBounceReason::NoSuchAddress, true, 'General', "smtp; 550-5.1.1 The email account that you tried to reach does not exist. Please try\n550-5.1.1 double-checking the recipient's email address for typos or\n550-5.1.1 unnecessary spaces."];
        yield 'Exchange, no such recipient' => [EmailBounceReason::NoSuchAddress, true, 'General', 'smtp; 550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient typo@example.com not found by SMTP address lookup'];
        yield 'iCloud' => [EmailBounceReason::NoSuchAddress, true, 'General', 'smtp; 550 5.1.1 <typo@example.com>: user does not exist'];
        yield 'Postfix, unknown user' => [EmailBounceReason::NoSuchAddress, true, 'General', 'smtp; 550 5.1.1 <typo@example.com>: Recipient address rejected: User unknown in virtual mailbox table'];
        yield 'Yahoo' => [EmailBounceReason::NoSuchAddress, true, 'General', "smtp; 554 delivery error: dd This user doesn't have a yahoo.com account (typo@example.com) [0] - mta.example.com"];
        yield 'SES says it itself' => [EmailBounceReason::NoSuchAddress, true, 'NoEmail', null];

        yield 'Outlook' => [EmailBounceReason::MailboxUnavailable, true, 'General', 'smtp; 550 5.5.0 Requested action not taken: mailbox unavailable (S2017062302). [mx.example.com 2026-10-12T08:00:00.000Z]'];
        yield 'GMX' => [EmailBounceReason::MailboxUnavailable, true, 'General', 'smtp; 550 Requested action not taken: mailbox unavailable For explanation visit https://postmaster.gmx.net/en/case?c=r1601&i=ip&v=192.0.2.1&r=abc'];
        yield 'Yahoo, switched off' => [EmailBounceReason::MailboxUnavailable, true, 'General', "smtp; 554 30 Sorry, your message to typo@example.com cannot be delivered. This mailbox is disabled (554.30)."];
        yield 'Gmail, switched off' => [EmailBounceReason::MailboxUnavailable, true, 'General', 'smtp; 550 5.2.1 The email account that you tried to reach is disabled.'];

        yield 'a domain that is none' => [EmailBounceReason::NoMailServer, true, 'General', 'smtp; 550 5.4.4 Invalid domain'];
        yield 'a domain not found' => [EmailBounceReason::NoMailServer, false, 'General', 'smtp; 550 4.4.7 Message expired: unable to deliver in 840 minutes.<421 4.4.0 Unable to lookup DNS for example.con>'];

        yield 'a full inbox, SES says it' => [EmailBounceReason::MailboxFull, false, 'MailboxFull', null];
        yield 'a full inbox, Gmail' => [EmailBounceReason::MailboxFull, false, 'General', 'smtp; 452-4.2.2 The recipient\'s inbox is out of storage space. Please direct the recipient to'];
        yield 'a full inbox, for good' => [EmailBounceReason::MailboxFull, true, 'General', 'smtp; 552 5.2.2 Mailbox is over quota'];
        yield 'a full folder' => [EmailBounceReason::MailboxFull, true, 'General', 'smtp; 550 Folder full'];

        yield 'on a block list' => [EmailBounceReason::Blocked, true, 'General', 'smtp; 550 5.7.1 Service unavailable, Client host [192.0.2.1] blocked using Spamhaus'];
        yield 'blocked words before the recipient ones' => [EmailBounceReason::Blocked, true, 'General', 'smtp; 550 5.7.1 <right@example.com>: Recipient address rejected: your server is on our block list'];
        yield 'blocked for now' => [EmailBounceReason::Blocked, false, 'General', "smtp; 421 4.7.0 Our system has detected an unusual rate of unsolicited mail"];
        yield 'content' => [EmailBounceReason::Blocked, false, 'ContentRejected', null];

        yield 'Gmail, too many e-mails at once, no word about the address' => [EmailBounceReason::Temporary, false, 'General', "smtp; 450 4.2.1 The user you are trying to contact is receiving mail at a rate that\n prevents additional messages from being delivered."];
        yield 'greylisting is no unknown recipient' => [EmailBounceReason::Temporary, false, 'General', 'smtp; 450 4.2.0 <right@example.com>: Recipient address rejected: Greylisted'];
        yield 'a transient bounce without words' => [EmailBounceReason::Temporary, false, 'General', null];

        yield 'SES did not try' => [EmailBounceReason::BouncedBefore, true, 'OnAccountSuppressionList', 'Amazon SES did not send the message to this address because it is on the suppression list for your account.'];
        yield 'no words at all' => [EmailBounceReason::Unknown, true, 'General', null];
        yield 'words nobody knows' => [EmailBounceReason::Unknown, true, 'General', 'smtp; 554 Transaction failed'];
    }

    public function testOnlyAnAnswerAboutTheAddressProvesItWrong(): void
    {
        self::assertSame(
            [EmailBounceReason::NoSuchAddress, EmailBounceReason::MailboxUnavailable, EmailBounceReason::NoMailServer],
            array_values(array_filter(EmailBounceReason::cases(), static fn (EmailBounceReason $reason): bool => $reason->provesTheAddressWrong())),
        );
    }

    public function testASuppressionKnowsItsReason(): void
    {
        self::assertSame(EmailBounceReason::NoSuchAddress, EmailBounceReason::ofSuppression(EmailSuppressionSource::HardBounce, 'General', 'smtp; 550 5.1.1 user unknown'));
        self::assertSame(EmailBounceReason::NoMailServer, EmailBounceReason::ofSuppression(EmailSuppressionSource::DomainNotFound, 'General', null));
        self::assertSame(EmailBounceReason::MailboxFull, EmailBounceReason::ofSuppression(EmailSuppressionSource::MailboxFull, null, null));
        self::assertNull(EmailBounceReason::ofSuppression(EmailSuppressionSource::Manual, null, null), 'the team wrote its own');
    }

    /**
     * bounce_reason as ProcessSesEventHandler writes it
     */
    public function testWhatTheAuditLogKept(): void
    {
        $full = 'Transient/MailboxFull smtp; 452 4.2.2 over quota';

        self::assertNull(EmailBounceReason::ofAuditLog(null, null, afterDelivery: false), 'it did not bounce');
        self::assertSame(EmailBounceReason::MailboxFull, EmailBounceReason::ofAuditLog(BounceType::Soft, $full, afterDelivery: false));
        self::assertSame(EmailBounceReason::MailboxFull, EmailBounceReason::ofAuditLog(BounceType::Soft, $full, afterDelivery: true));
        self::assertSame(EmailBounceReason::Temporary, EmailBounceReason::ofAuditLog(BounceType::Soft, 'Transient/General', afterDelivery: false));
        self::assertNull(EmailBounceReason::ofAuditLog(BounceType::Soft, 'Transient/General', afterDelivery: true), 'an out-of-office reply');
        self::assertSame(EmailBounceReason::NoSuchAddress, EmailBounceReason::ofAuditLog(BounceType::Hard, 'Permanent/General smtp; 550 5.1.1 user unknown', afterDelivery: false));
    }

    public function testWhoSaysIt(): void
    {
        self::assertSame('Gmail', MailProviderName::of('jane@gmail.com'));
        self::assertSame('GMX', MailProviderName::of('jane@gmx.de'));
        self::assertSame('iCloud', MailProviderName::of('jane@ME.com'));
        self::assertSame('example.com', MailProviderName::of('jane@Example.com'));
        self::assertSame('gmx.example', MailProviderName::of('jane@gmx.example'));
    }
}
