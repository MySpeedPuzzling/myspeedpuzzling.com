<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailAuditLog;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\NewsletterSubscriber;
use SpeedPuzzling\Web\Message\ProcessSesEvent;
use SpeedPuzzling\Web\Message\PushNewsletterSubscriberToListmonk;
use SpeedPuzzling\Web\MessageHandler\ProcessSesEventHandler;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Repository\EmailAuditLogRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\NewsletterSubscriberRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Value\BounceType;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailSuppressionSource;
use SpeedPuzzling\Web\Value\NewsletterSubscriberStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Jan's rules (2026-10-12, docs/features/mass-mailing/README.md): a complaint switches off only what was complained
 * about, a hard bounce suppresses the address, everything else is stamped on the audit row
 */
final class ProcessSesEventHandlerTest extends KernelTestCase
{
    private ProcessSesEventHandler $handler;
    private EntityManagerInterface $entityManager;
    private PlayerRepository $playerRepository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->handler = $container->get(ProcessSesEventHandler::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->playerRepository = $container->get(PlayerRepository::class);
    }

    public function testDeliveryOpenAndClickAreStampedOnceOnTheMessagesAuditRow(): void
    {
        $auditLog = $this->auditLog('content_digest_activity');

        $this->process($this->event('Delivery', $auditLog, ['delivery' => ['timestamp' => '2026-10-12T08:00:01.000Z']]));
        $this->process($this->event('Open', $auditLog, ['open' => ['timestamp' => '2026-10-12T09:15:00.000Z']]));
        $this->process($this->event('Open', $auditLog, ['open' => ['timestamp' => '2026-10-12T19:00:00.000Z']]));
        $this->process($this->event('Click', $auditLog, ['click' => ['timestamp' => '2026-10-12T09:16:00.000Z', 'link' => 'https://myspeedpuzzling.com/en/hub']]));

        $reloaded = $this->reloadAuditLog($auditLog);
        self::assertEquals(new DateTimeImmutable('2026-10-12T08:00:01'), $reloaded->deliveredAt);
        self::assertEquals(new DateTimeImmutable('2026-10-12T09:15:00'), $reloaded->openedAt, 'The first open counts');
        self::assertEquals(new DateTimeImmutable('2026-10-12T09:16:00'), $reloaded->clickedAt);
    }

    public function testAHardBounceSuppressesTheAddressAndASoftOneDoesNot(): void
    {
        $hard = $this->auditLog('unread_digest', 'gone@example.com');
        $this->process($this->event('Bounce', $hard, ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'NoEmail',
            'timestamp' => '2026-10-12T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'Gone@Example.com', 'action' => 'failed', 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
        ]], recipients: ['gone@example.com']));

        $soft = $this->auditLog('unread_digest', 'full@example.com');
        $this->process($this->event('Bounce', $soft, ['bounce' => [
            'bounceType' => 'Transient',
            'bounceSubType' => 'MailboxFull',
            'timestamp' => '2026-10-12T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'full@example.com']],
        ]], recipients: ['full@example.com']));

        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $suppression = $suppressions->findByEmail('gone@example.com');
        self::assertNotNull($suppression);
        self::assertSame('NoEmail', $suppression->bounceSubType);
        self::assertSame('smtp; 550 5.1.1 user unknown', $suppression->diagnosticCode);
        self::assertSame('unread_digest', $suppression->emailType);
        self::assertSame(BounceType::Hard, $this->reloadAuditLog($hard)->bounceType);

        self::assertFalse($suppressions->isSuppressed('full@example.com'));
        self::assertSame(BounceType::Soft, $this->reloadAuditLog($soft)->bounceType);
    }

    public function testAComplaintSwitchesOffOnlyTheKindOfEmailComplainedAbout(): void
    {
        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertNotSame(ContentDigestFrequency::Off, $player->contentDigestFrequency);

        $this->complain('result_review');
        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->resultEmailsEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertNotSame(ContentDigestFrequency::Off, $player->contentDigestFrequency);
        self::assertTrue($player->newsletterEnabled);

        $this->complain('unread_digest');
        self::assertFalse($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->emailNotificationsEnabled);

        $this->complain('content_digest_miss_you');
        self::assertSame(ContentDigestFrequency::Off, $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->contentDigestFrequency);

        // Transactional: recorded, nothing switched off
        $auditLog = $this->complain('sign_in_link');
        self::assertNotNull($this->reloadAuditLog($auditLog)->complainedAt);
        self::assertTrue($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->newsletterEnabled);
        self::assertFalse(self::getContainer()->get(EmailSuppressionRepository::class)->isSuppressed(PlayerFixture::PLAYER_REGULAR_EMAIL));
    }

    /**
     * participant-linking.md R8: a claim invitation goes to an address an organiser typed in - a complaint suppresses it
     * for claim invitations (every event), and holds back nothing else: no banner, notifications still go
     */
    public function testAComplaintAboutAClaimInvitationStopsClaimInvitationsOnly(): void
    {
        $this->complain('participant_claim_invitation');

        $suppression = self::getContainer()->get(EmailSuppressionRepository::class)->findByEmail(PlayerFixture::PLAYER_REGULAR_EMAIL);
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::InvitationComplaint, $suppression->source);
        self::assertTrue($suppression->holdsBackClaimInvitations(TestClock::now()));
        self::assertFalse($suppression->isInEffect(TestClock::now()), 'No other e-mail is held back');

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertTrue($player->newsletterEnabled);

        // Complained again: still the one row
        $this->complain('participant_claim_invitation');
        self::assertCount(1, $this->entityManager->getConnection()->fetchAllAssociative('SELECT id FROM email_suppression WHERE email = :email', ['email' => strtolower(PlayerFixture::PLAYER_REGULAR_EMAIL)]));
    }

    /**
     * registration.md "Without an account": the link goes to an address a stranger may have typed - the same rule
     */
    public function testAComplaintAboutARegistrationWithoutAnAccountStopsItsLinksToo(): void
    {
        $this->complain('guest_registration_confirm');

        $suppression = self::getContainer()->get(EmailSuppressionRepository::class)->findByEmail(PlayerFixture::PLAYER_REGULAR_EMAIL);
        self::assertSame(EmailSuppressionSource::InvitationComplaint, $suppression?->source);
        self::assertTrue($suppression->saidNoToUnaskedMail());
        self::assertFalse($suppression->isInEffect(TestClock::now()), 'No other e-mail is held back');
    }

    /**
     * R8 on an address with a full inbox: the full inbox keeps pausing notifications, the complaint is kept beside it -
     * a delivery lifting the pause leaves the complaint, no invitation goes there ever again
     */
    public function testAComplaintAboutAnInvitationToAFullInboxOutlivesThePause(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $this->mailboxFull('full@example.com', '2026-10-05T08:00:00.000Z');
        $this->mailboxFull('full@example.com', '2026-10-20T08:00:00.000Z');
        $this->mailboxFull('full@example.com', '2026-11-03T08:00:00.000Z');

        $this->complain('participant_claim_invitation', 'full@example.com');

        $suppression = $suppressions->findByEmail('full@example.com');
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::MailboxFull, $suppression->source);
        self::assertTrue($suppression->isInEffect(new DateTimeImmutable('2026-11-20')), 'Notifications still pause');
        self::assertNotNull($suppression->invitationsComplainedAt);

        // The inbox has room again: the pause goes, the complaint stays
        $delivered = $this->auditLog('password_reset', 'full@example.com');
        $this->process($this->event('Delivery', $delivered, ['delivery' => ['timestamp' => '2026-11-05T08:00:00.000Z']], recipients: ['full@example.com']));

        $suppression = $suppressions->findByEmail('full@example.com');
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::InvitationComplaint, $suppression->source);
        self::assertFalse($suppression->isInEffect(new DateTimeImmutable('2026-11-06')));
        self::assertTrue($suppression->holdsBackClaimInvitations(new DateTimeImmutable('2027-06-01')));
    }

    /**
     * registration.md "Asking by e-mail": such a complaint stops these reminders of every event and nothing else - not the claim
     * invitations either, and their complaint none of these
     */
    public function testAComplaintAboutAnAnswerReminderStopsAnswerRemindersOnly(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);

        // Somebody who registered without an account has no player
        foreach ([PlayerFixture::PLAYER_REGULAR_EMAIL, 'guest@example.com'] as $address) {
            $this->complain('answer_reminder', $address);
            $suppression = $suppressions->findByEmail($address);
            self::assertSame(EmailSuppressionSource::AnswerReminderComplaint, $suppression?->source);
            self::assertTrue($suppression->holdsBackAnswerReminders(TestClock::now()));
            self::assertFalse($suppression->holdsBackClaimInvitations(TestClock::now()));
            self::assertFalse($suppression->saidNoToUnaskedMail());
            self::assertFalse($suppression->isInEffect(TestClock::now()), 'No other e-mail is held back');
        }

        $player = $this->playerRepository->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertTrue($player->resultEmailsEnabled);

        // The full inbox comes and goes, the complaint stays
        foreach (['2026-10-05', '2026-10-20', '2026-11-03'] as $day) {
            $this->mailboxFull('guest@example.com', $day . 'T08:00:00.000Z');
        }

        self::assertSame(EmailSuppressionSource::MailboxFull, $suppressions->findByEmail('guest@example.com')?->source);
        $delivered = $this->auditLog('password_reset', 'guest@example.com');
        $this->process($this->event('Delivery', $delivered, ['delivery' => ['timestamp' => '2026-11-05T08:00:00.000Z']], recipients: ['guest@example.com']));
        self::assertSame(EmailSuppressionSource::AnswerReminderComplaint, $suppressions->findByEmail('guest@example.com')->source);

        $this->complain('participant_claim_invitation', 'claims@example.com');
        self::assertFalse($suppressions->findByEmail('claims@example.com')?->holdsBackAnswerReminders(TestClock::now()));
        // One on top of the other: both hold
        $this->complain('answer_reminder', 'claims@example.com');
        self::assertTrue($suppressions->findByEmail('claims@example.com')->holdsBackAnswerReminders(TestClock::now()));
        self::assertTrue($suppressions->findByEmail('claims@example.com')->holdsBackClaimInvitations(TestClock::now()));
    }

    public function testAFullInboxAfterAComplaintAboutAnInvitationStillPausesNotifications(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $this->complain('participant_claim_invitation', 'full@example.com');

        $this->mailboxFull('full@example.com', '2026-10-05T08:00:00.000Z');
        $this->mailboxFull('full@example.com', '2026-10-20T08:00:00.000Z');
        $this->mailboxFull('full@example.com', '2026-11-03T08:00:00.000Z');

        $suppression = $suppressions->findByEmail('full@example.com');
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::MailboxFull, $suppression->source);
        self::assertTrue($suppression->isInEffect(new DateTimeImmutable('2026-11-20')));
        // Long after the pause expired: still no invitation
        self::assertFalse($suppression->isInEffect(new DateTimeImmutable('2027-06-01')));
        self::assertTrue($suppression->holdsBackClaimInvitations(new DateTimeImmutable('2027-06-01')));
    }

    public function testABounceOrComplaintAboutASandboxMailChangesNothingOnProduction(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $bounce = ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'NoEmail',
            'timestamp' => '2026-10-12T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'tester@example.com']],
        ]];

        // Sent from the sandbox's own sender domain
        $bySender = $this->auditLog('unread_digest', 'tester@example.com');
        $this->process($this->event('Bounce', $bySender, $bounce, ['tester@example.com'], source: 'MySpeedPuzzling <notify@sandbox.myspeedpuzzling.com>'));

        self::assertFalse($suppressions->isSuppressed('tester@example.com'));
        self::assertNull($this->reloadAuditLog($bySender)->bounceType);

        // Tagged sandbox=1, whatever the sender
        $byTag = $this->auditLog('unread_digest', 'tester@example.com');
        $this->process($this->event('Bounce', $byTag, $bounce, ['tester@example.com'], extraTags: ['sandbox' => ['1']]));

        self::assertFalse($suppressions->isSuppressed('tester@example.com'));
        self::assertNull($this->reloadAuditLog($byTag)->bounceType);
    }

    public function testADomainThatIsNotFoundTwiceADayApartSuppressesTheAddressOnceIsNotEnough(): void
    {
        $this->domainNotFound('typo@googlemail.mail.com', '2026-10-12T08:00:00.000Z');
        $this->domainNotFound('typo@googlemail.mail.com', '2026-10-12T20:00:00.000Z');

        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        self::assertFalse($suppressions->isSuppressed('typo@googlemail.mail.com'), 'Twelve hours apart can still be one DNS outage');

        $this->domainNotFound('typo@googlemail.mail.com', '2026-10-13T09:00:00.000Z');

        $suppression = $suppressions->findByEmail('typo@googlemail.mail.com');
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::DomainNotFound, $suppression->source);
        self::assertFalse($suppression->blocksAllMail(), 'Like a hard bounce: sign-in links are still tried');
    }

    public function testEveryWordingOfAMissingDomainCountsButAFullInboxDoesNot(): void
    {
        $missingMailServer = 'smtp; 550 4.4.7 Message expired: unable to deliver in 840 minutes.<451 4.4.4 Unknown mail server. Could not find a mail server for hotmatil.com>';
        $this->domainNotFound('typo@hotmatil.com', '2026-10-12T08:00:00.000Z', $missingMailServer);
        $this->domainNotFound('typo@hotmatil.com', '2026-10-13T09:00:00.000Z', $missingMailServer);

        $fullInbox = 'smtp; 554 4.4.7 Message expired: unable to deliver in 840 minutes.<452-4.2.2 The recipient\'s inbox is out of storage space.>';
        $this->domainNotFound('full@example.com', '2026-10-12T08:00:00.000Z', $fullInbox);
        $this->domainNotFound('full@example.com', '2026-10-13T09:00:00.000Z', $fullInbox);

        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        self::assertSame(EmailSuppressionSource::DomainNotFound, $suppressions->findByEmail('typo@hotmatil.com')?->source);
        self::assertFalse($suppressions->isSuppressed('full@example.com'), 'A full inbox clears up by itself');
    }

    public function testSesSayingTheDomainIsInvalidSuppressesTheAddressOnTheFirstBounce(): void
    {
        $this->domainNotFound('someone@gmail.coma', '2026-11-03T11:54:52.000Z', 'smtp; 550 5.4.4 Invalid domain');

        $suppression = self::getContainer()->get(EmailSuppressionRepository::class)->findByEmail('someone@gmail.coma');
        self::assertNotNull($suppression, 'SES calls it transient, but gmail.coma will never exist');
        self::assertSame(EmailSuppressionSource::DomainNotFound, $suppression->source);
        self::assertFalse($suppression->blocksAllMail());
    }

    public function testAFullInboxThreeTimesInThirtyDaysPausesNotificationsUntilAnEmailIsDelivered(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);

        $this->mailboxFull('full@example.com', '2026-10-05T08:00:00.000Z');
        $this->mailboxFull('full@example.com', '2026-10-20T08:00:00.000Z');
        self::assertFalse($suppressions->isSuppressed('full@example.com'), 'Twice is not enough');

        $third = $this->mailboxFull('full@example.com', '2026-11-03T08:00:00.000Z');
        // The same event arriving twice changes nothing
        $this->mailboxFull('full@example.com', '2026-11-03T08:00:00.000Z', $third);

        $suppression = $suppressions->findByEmail('full@example.com');
        self::assertNotNull($suppression);
        self::assertSame(EmailSuppressionSource::MailboxFull, $suppression->source);
        self::assertTrue($suppression->isInEffect(new DateTimeImmutable('2026-11-20')));
        self::assertFalse($suppression->isInEffect(new DateTimeImmutable('2026-12-04')), 'A full inbox pauses for 30 days at most');

        $delivered = $this->auditLog('password_reset', 'full@example.com');
        $this->process($this->event('Delivery', $delivered, ['delivery' => ['timestamp' => '2026-11-05T08:00:00.000Z']], recipients: ['full@example.com']));
        self::assertFalse($suppressions->isSuppressed('full@example.com'), 'A delivered e-mail proves the inbox has room again');
    }

    public function testFullInboxesFarApartOrAHardBounceAfterwardsAreNotAPause(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);

        $this->mailboxFull('sometimes@example.com', '2026-08-01T08:00:00.000Z');
        $this->mailboxFull('sometimes@example.com', '2026-10-20T08:00:00.000Z');
        $this->mailboxFull('sometimes@example.com', '2026-11-03T08:00:00.000Z');
        self::assertFalse($suppressions->isSuppressed('sometimes@example.com'), 'Only two of them within 30 days');

        $this->mailboxFull('gone@example.com', '2026-10-05T08:00:00.000Z');
        $this->mailboxFull('gone@example.com', '2026-10-20T08:00:00.000Z');
        $this->mailboxFull('gone@example.com', '2026-11-03T08:00:00.000Z');
        $hard = $this->auditLog('unread_digest', 'gone@example.com');
        $this->process($this->event('Bounce', $hard, ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'NoEmail',
            'timestamp' => '2026-11-04T08:00:00.000Z',
            'bouncedRecipients' => [['emailAddress' => 'gone@example.com', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
        ]], recipients: ['gone@example.com']));

        $suppression = $suppressions->findByEmail('gone@example.com');
        self::assertSame(EmailSuppressionSource::HardBounce, $suppression?->source, 'The account is gone now - no longer lifted by time or a delivery');
    }

    /**
     * docs/features/email-confirmation.md: "This address is right, try again" - and it was
     */
    public function testAConfirmationEmailThatArrivesLiftsAnOlderHardBounceAndNothingElseDoes(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $deliver = function (string $emailType, string $at, string $recipient = 'right@example.com'): void {
            $this->process($this->event('Delivery', $this->auditLog($emailType, $recipient), ['delivery' => ['timestamp' => $at]], recipients: [$recipient]));
        };
        $bounced = $this->auditLog('verify_email', 'right@example.com');
        $this->process($this->event('Bounce', $bounced, ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
            'timestamp' => '2026-10-12T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'right@example.com', 'diagnosticCode' => 'smtp; 550 5.5.0 mailbox unavailable']],
        ]], recipients: ['right@example.com']));

        $deliver('password_reset', '2026-10-12T08:30:00.000Z');
        self::assertTrue($suppressions->isSuppressed('right@example.com'), 'Any other e-mail');
        $deliver('verify_email', '2026-10-12T08:00:01.000Z');
        self::assertTrue($suppressions->isSuppressed('right@example.com'), 'An older one, its event came late');
        $deliver('verify_email', '2026-10-12T08:31:00.000Z');
        self::assertFalse($suppressions->isSuppressed('right@example.com'));

        $suppressions->save(EmailSuppression::blockedByHand(Uuid::uuid7(), 'blocked@example.com', new DateTimeImmutable('2026-10-11'), 'Your address does not exist.'));
        $this->entityManager->flush();
        $deliver('verify_email', '2026-10-12T08:31:00.000Z', 'blocked@example.com');
        self::assertTrue($suppressions->isSuppressed('blocked@example.com'), 'Only the team lifts its own block');
    }

    /**
     * SES refuses an address that bounced without asking the server again - the player still reads what the server said
     */
    public function testSesOwnRefusalKeepsWhatTheServerHadSaid(): void
    {
        foreach ([['General', 'smtp; 550 5.1.1 user unknown', '08:00:02'], ['OnAccountSuppressionList', 'Amazon SES did not send the message', '09:00:02']] as [$subType, $answer, $time]) {
            $this->process($this->event('Bounce', $this->auditLog('verify_email', 'typo@example.com'), ['bounce' => [
                'bounceType' => 'Permanent',
                'bounceSubType' => $subType,
                'timestamp' => "2026-10-12T{$time}.000Z",
                'bouncedRecipients' => [['emailAddress' => 'typo@example.com', 'diagnosticCode' => $answer]],
            ]], recipients: ['typo@example.com']));
        }

        $suppression = self::getContainer()->get(EmailSuppressionRepository::class)->findByEmail('typo@example.com');
        self::assertNotNull($suppression);
        self::assertSame('smtp; 550 5.1.1 user unknown', $suppression->diagnosticCode);
        self::assertSame('General', $suppression->bounceSubType);
        self::assertEquals(new DateTimeImmutable('2026-10-12T09:00:02'), $suppression->suppressedAt, 'The answer to the newest try');
    }

    public function testABounceOnAnAddressBlockedByHandKeepsTheBlock(): void
    {
        $suppressions = self::getContainer()->get(EmailSuppressionRepository::class);
        $suppressions->save(EmailSuppression::blockedByHand(Uuid::uuid7(), 'blocked@example.com', new DateTimeImmutable('2026-10-11'), 'Your address does not exist.'));
        $this->entityManager->flush();

        $auditLog = $this->auditLog('unread_digest', 'blocked@example.com');
        $this->process($this->event('Bounce', $auditLog, ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'General',
            'timestamp' => '2026-10-12T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'blocked@example.com', 'diagnosticCode' => 'smtp; 550 no such domain']],
        ]], recipients: ['blocked@example.com']));

        $suppression = $suppressions->findByEmail('blocked@example.com');
        self::assertNotNull($suppression);
        self::assertTrue($suppression->blocksAllMail());
        self::assertSame('Your address does not exist.', $suppression->reason);
        self::assertEquals(new DateTimeImmutable('2026-10-11'), $suppression->suppressedAt);
    }

    public function testANewsletterComplaintSwitchesTheNewsletterOffForPlayersAndGuestsAndTellsListmonk(): void
    {
        $guest = new NewsletterSubscriber(Uuid::uuid7(), 'guest-reader@example.com', 'en', new DateTimeImmutable('2026-09-01'), null);
        $guest->confirm(new DateTimeImmutable('2026-09-01'));
        $this->entityManager->persist($guest);
        $this->entityManager->flush();

        foreach ([PlayerFixture::PLAYER_REGULAR_EMAIL, 'guest-reader@example.com'] as $address) {
            // Identity feedback notification of news. (Listmonk's sender): notificationType, no tags
            $this->process([
                'notificationType' => 'Complaint',
                'complaint' => ['complainedRecipients' => [['emailAddress' => $address]], 'timestamp' => '2026-10-12T10:00:00.000Z', 'complaintFeedbackType' => 'abuse'],
                'mail' => ['timestamp' => '2026-10-12T09:00:00.000Z', 'source' => 'MySpeedPuzzling <newsletter@news.myspeedpuzzling.com>', 'destination' => [$address]],
            ]);
        }

        self::assertFalse($this->playerRepository->get(PlayerFixture::PLAYER_REGULAR)->newsletterEnabled);
        $reloadedGuest = self::getContainer()->get(NewsletterSubscriberRepository::class)->findByEmail('guest-reader@example.com');
        self::assertNotNull($reloadedGuest);
        self::assertSame(NewsletterSubscriberStatus::Unsubscribed, $reloadedGuest->status);

        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $pushed = array_map(
            static fn (object $message): string => $message instanceof PushNewsletterSubscriberToListmonk ? $message->email : '',
            array_map(static fn ($envelope): object => $envelope->getMessage(), $async->getSent()),
        );
        self::assertContains(PlayerFixture::PLAYER_REGULAR_EMAIL, $pushed);
        self::assertContains('guest-reader@example.com', $pushed);
    }

    public function testAnEventOfAPrunedAuditRowOrAnUnreadableOneChangesNothing(): void
    {
        $this->expectNotToPerformAssertions();

        $this->process([
            'eventType' => 'Delivery',
            'delivery' => ['timestamp' => '2026-10-12T08:00:01.000Z'],
            'mail' => ['timestamp' => '2026-10-12T08:00:00.000Z', 'destination' => ['someone@example.com'], 'tags' => ['audit_id' => [Uuid::uuid7()->toString()]]],
        ]);

        $this->handler->__invoke(new ProcessSesEvent('{"no": "type"}', 'sns-unreadable'));
    }

    public function testTheTopicValidationTextSesPostsForANewEventDestinationIsNotAWarning(): void
    {
        [$handler, $logger] = $this->handlerWithRecordingLogger();

        $handler(new ProcessSesEvent('Successfully validated SNS topic for Amazon SES event publishing.', 'sns-validation'));
        $handler(new ProcessSesEvent('{"no": "type"}', 'sns-unreadable'));

        self::assertSame([LogLevel::INFO, LogLevel::WARNING], array_column($logger->records, 'level'));
    }

    public function testEveryHardBounceAndComplaintIsAWarningButASoftBounceOrDeliveryIsNot(): void
    {
        [$handler, $logger] = $this->handlerWithRecordingLogger();
        $auditLog = $this->auditLog('sign_in_link', 'nobody@example.com');

        $handler(new ProcessSesEvent(json_encode($this->event('Delivery', $auditLog, ['delivery' => ['timestamp' => '2026-10-14T08:00:01.000Z']]), JSON_THROW_ON_ERROR), 'sns-delivery'));
        $handler(new ProcessSesEvent(json_encode($this->event('Bounce', $auditLog, ['bounce' => [
            'bounceType' => 'Transient',
            'bounceSubType' => 'MailboxFull',
            'timestamp' => '2026-10-14T08:00:02.000Z',
            'bouncedRecipients' => [['emailAddress' => 'nobody@example.com']],
        ]], recipients: ['nobody@example.com']), JSON_THROW_ON_ERROR), 'sns-soft'));
        self::assertSame([], array_column($logger->records, 'level'), 'A delivery or a soft bounce is no warning');

        $handler(new ProcessSesEvent(json_encode($this->event('Bounce', $auditLog, ['bounce' => [
            'bounceType' => 'Permanent',
            'bounceSubType' => 'NoEmail',
            'timestamp' => '2026-10-14T08:00:03.000Z',
            'bouncedRecipients' => [['emailAddress' => 'nobody@example.com', 'diagnosticCode' => 'smtp; 550 5.1.1 <nobody@example.com>: Recipient address rejected: user unknown']],
        ]], recipients: ['nobody@example.com']), JSON_THROW_ON_ERROR), 'sns-hard'));
        $handler(new ProcessSesEvent(json_encode($this->event('Complaint', $auditLog, ['complaint' => [
            'complainedRecipients' => [['emailAddress' => 'nobody@example.com']],
            'timestamp' => '2026-10-14T09:00:00.000Z',
        ]], recipients: ['nobody@example.com']), JSON_THROW_ON_ERROR), 'sns-complaint'));

        self::assertSame([LogLevel::WARNING, LogLevel::WARNING], array_column($logger->records, 'level'));
        self::assertSame('sign_in_link', $logger->records[0]['context']['email_type']);
        self::assertSame('NoEmail', $logger->records[0]['context']['bounce_sub_type']);
        self::assertSame('smtp; 550 5.1.1 <<address>>: Recipient address rejected: user unknown', $logger->records[0]['context']['diagnostic_code']);
        self::assertSame('sign_in_link', $logger->records[1]['context']['email_type']);
        self::assertStringNotContainsString('nobody@example.com', json_encode($logger->records, JSON_THROW_ON_ERROR), 'Addresses stay out of Sentry');
    }

    /**
     * @return array{ProcessSesEventHandler, InMemoryLogger}
     */
    private function handlerWithRecordingLogger(): array
    {
        $logger = new InMemoryLogger();
        $container = self::getContainer();
        $handler = new ProcessSesEventHandler(
            $container->get(EmailAuditLogRepository::class),
            $container->get(EmailSuppressionRepository::class),
            $container->get(UserAccountRepository::class),
            $this->playerRepository,
            $container->get(NewsletterSubscriberRepository::class),
            $container->get(MessageBusInterface::class),
            $logger,
        );

        return [$handler, $logger];
    }

    private function domainNotFound(
        string $recipient,
        string $at,
        string $diagnosticCode = 'smtp; 550 4.4.7 Message expired: unable to deliver in 840 minutes.<421 4.4.0 Unable to lookup DNS for googlemail.mail.com>',
    ): void {
        $auditLog = $this->auditLog('unread_digest', $recipient);
        $this->process($this->event('Bounce', $auditLog, ['bounce' => [
            'bounceType' => 'Transient',
            'bounceSubType' => 'General',
            'timestamp' => $at,
            'bouncedRecipients' => [['emailAddress' => $recipient, 'diagnosticCode' => $diagnosticCode]],
        ]], recipients: [$recipient]));
    }

    private function mailboxFull(string $recipient, string $at, null|EmailAuditLog $auditLog = null): EmailAuditLog
    {
        $auditLog ??= $this->auditLog('content_digest_activity', $recipient);
        $this->process($this->event('Bounce', $auditLog, ['bounce' => [
            'bounceType' => 'Transient',
            'bounceSubType' => 'MailboxFull',
            'timestamp' => $at,
            'bouncedRecipients' => [['emailAddress' => $recipient, 'diagnosticCode' => 'smtp; 554 4.4.7 Message expired: unable to deliver in 840 minutes.<452-4.2.2 The recipient\'s inbox is out of storage space.>']],
        ]], recipients: [$recipient]));

        return $auditLog;
    }

    private function complain(string $emailType, string $recipient = PlayerFixture::PLAYER_REGULAR_EMAIL): EmailAuditLog
    {
        $auditLog = $this->auditLog($emailType, $recipient);

        $this->process($this->event('Complaint', $auditLog, ['complaint' => [
            'complainedRecipients' => [['emailAddress' => $recipient]],
            'timestamp' => '2026-10-12T10:00:00.000Z',
        ]], recipients: [$recipient]));

        return $auditLog;
    }

    private function auditLog(string $emailType, string $recipient = 'reader@example.com'): EmailAuditLog
    {
        $auditLog = new EmailAuditLog(Uuid::uuid7(), new DateTimeImmutable('2026-10-12T08:00:00'), $recipient, 'Subject', 'smtp://email-smtp.eu-central-1.amazonaws.com:587', $emailType);
        $this->entityManager->persist($auditLog);
        $this->entityManager->flush();

        return $auditLog;
    }

    /**
     * @param array<string, mixed> $detail
     * @param list<string> $recipients
     * @param array<string, list<string>> $extraTags
     *
     * @return array<string, mixed>
     */
    private function event(
        string $type,
        EmailAuditLog $auditLog,
        array $detail,
        array $recipients = ['reader@example.com'],
        string $source = 'MySpeedPuzzling <notify@notify.myspeedpuzzling.com>',
        array $extraTags = [],
    ): array {
        return ['eventType' => $type] + $detail + [
            'mail' => [
                'timestamp' => '2026-10-12T08:00:00.000Z',
                'source' => $source,
                'destination' => $recipients,
                'tags' => [
                    'ses:configuration-set' => ['notifications'],
                    'audit_id' => [$auditLog->id->toString()],
                    'email_type' => [$auditLog->emailType],
                ] + $extraTags,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function process(array $event): void
    {
        $this->handler->__invoke(new ProcessSesEvent(json_encode($event, JSON_THROW_ON_ERROR), 'sns-' . bin2hex(random_bytes(4))));
        $this->entityManager->flush();
    }

    private function reloadAuditLog(EmailAuditLog $auditLog): EmailAuditLog
    {
        $this->entityManager->refresh($auditLog);

        return $auditLog;
    }
}
