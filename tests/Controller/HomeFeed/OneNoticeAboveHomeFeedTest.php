<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailAuditLog;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SendEmailVerificationLink;
use SpeedPuzzling\Web\Services\DuplicateResults\DailyDuplicateDetection;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BounceType;
use SpeedPuzzling\Web\Value\DuplicateDetectedBy;
use SpeedPuzzling\Web\Value\HintType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Home has one notice above the feed, the most important one, and in its season one card under it (DESIGN.md "The One
 * Notice Rule", Services\WhatStandsAboveTheContent). The month's card has its own clock: MonthRecapPagesTest.
 */
final class OneNoticeAboveHomeFeedTest extends WebTestCase
{
    private const string DANA = DuplicateResultsFixture::PLAYER_TWINS;

    private const array BOXES = [
        'e-mail does not arrive' => '[data-email-undeliverable]',
        'results to check' => '[data-testid="review-results-banner"]',
        'confirm your e-mail' => '[data-email-unverified]',
        'achievements to reveal' => '#xp-reveal-invite',
        'the month' => '[data-testid="month-card-hub"]',
        'Puzzled' => '[data-testid="puzzled-entry-hub"]',
        'getting started' => '.getting-started',
    ];

    public function testTheMostImportantStandsThereAndTheNextComesWhenItIsDone(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $browser->getContainer()->get(DailyDuplicateDetection::class)->run(DuplicateDetectedBy::Cron);
        TestingLogin::asPlayer($browser, self::DANA);
        $this->everythingAtOnce($browser);

        self::assertSame(['e-mail does not arrive', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, 'DELETE FROM email_suppression');
        self::assertSame(['results to check', 'Puzzled'], $this->boxes($browser));
        self::assertSame(['results to check', 'Puzzled'], $this->boxes($browser, NativeChromeTest::ios('button', 'auth-state', 'top-bar')));
        // The region the apps fill again on their own: with it here "Confirm your e-mail" would come back as a second notice
        self::assertCount(0, $browser->getCrawler()->filter('#msp-account-notices'));

        $this->sql($browser, "UPDATE result_duplicate_case SET status = 'both_real' WHERE player_id = :player AND status = 'open'");
        self::assertSame(['confirm your e-mail', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, 'UPDATE user_account SET email_verified_at = registered_at');
        self::assertSame(['achievements to reveal', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, 'UPDATE badge SET revealed_at = earned_at WHERE player_id = :player');
        self::assertSame(['Puzzled'], $this->boxes($browser));

        $this->hide($browser, HintType::Puzzled2026Entry);
        self::assertSame(['getting started'], $this->boxes($browser));

        // Extra copies we removed: nothing to answer, only when nothing else stands there
        $this->hide($browser, HintType::GettingStartedChecklist);
        self::assertSame(['results to check'], $this->boxes($browser));

        $this->sql($browser, 'DELETE FROM result_auto_removal WHERE player_id = :player');
        self::assertSame([], $this->boxes($browser));
    }

    public function testANewcomerReadsWhatToDoFirstBeforeConfirmingTheEmail(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $newcomer = new Player(Uuid::uuid7(), 'newcomer8', 'msp|' . Uuid::uuid7()->toString(), 'Nora Newcomer', TestClock::now()->modify('-3 days'));
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($newcomer);
        $entityManager->flush();
        TestingLogin::asPlayer($browser, $newcomer->id->toString());
        $this->sql($browser, 'UPDATE user_account SET email_verified_at = NULL WHERE user_id = :user', ['user' => (string) $newcomer->userId]);

        // No season's card either: a newcomer has no year to look back at
        self::assertSame(['getting started'], $this->boxes($browser));
        self::assertCount(1, $browser->getCrawler()->filter('.getting-started details[open]'));

        // On every other page the banner stays
        self::assertCount(1, $browser->request('GET', '/en/faq')->filter('[data-email-unverified]'));

        // Our e-mail was refused: with the reason, before what to do here - Home is where a newcomer is
        $email = $browser->getContainer()->get(Connection::class)->fetchOne('SELECT email FROM user_account WHERE user_id = :user', ['user' => (string) $newcomer->userId]);
        self::assertIsString($email);
        $this->sql($browser, 'UPDATE user_account SET email_confirmation_sent_at = :sent WHERE email = :email', ['sent' => TestClock::now()->modify('-10 minutes')->format(DATE_ATOM), 'email' => $email]);
        $refused = new EmailAuditLog(Uuid::uuid7(), TestClock::now()->modify('-5 minutes'), $email, 'Confirm your e-mail', 'transactional', SendEmailVerificationLink::EMAIL_TYPE);
        $refused->recordBounce(BounceType::Soft, TestClock::now()->modify('-4 minutes'), 'Transient/MailboxFull smtp; 452 4.2.2 over quota');
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($refused);
        $entityManager->flush();
        self::assertSame(['confirm your e-mail'], $this->boxes($browser));
        self::assertStringContainsString('The inbox is full.', $browser->getCrawler()->filter('[data-email-unverified]')->text());
        $this->sql($browser, 'DELETE FROM email_audit_log WHERE recipient_email = :email', ['email' => $email]);

        $this->hide($browser, HintType::GettingStartedChecklist);
        self::assertSame(['confirm your e-mail', 'Puzzled'], $this->boxes($browser));
    }

    public function testAllSetWaitsUntilItIsSeen(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->sql($browser, "UPDATE player SET registered_at = :now, name = 'Dana Twin', country = 'cz', favorite_players = :favorites WHERE id = :player", [
            'now' => TestClock::sqlParameter(),
            'favorites' => json_encode([PlayerFixture::PLAYER_ADMIN], JSON_THROW_ON_ERROR),
        ]);
        $this->sql($browser, 'UPDATE collection_item SET player_id = :player, collection_id = NULL WHERE id = (SELECT id FROM collection_item WHERE collection_id IS NULL ORDER BY id LIMIT 1)');
        TestingLogin::asPlayer($browser, self::DANA);

        // Everything is ticked, but results to check stand there: "all set" is not used up
        self::assertSame(['results to check', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, "UPDATE result_duplicate_case SET status = 'both_real' WHERE player_id = :player");
        $this->hide($browser, HintType::Puzzled2026Entry);
        self::assertSame(['getting started'], $this->boxes($browser));
        self::assertCount(0, $browser->getCrawler()->filter('.getting-started details'), 'the "all set" words');

        self::assertSame([], $this->boxes($browser), 'said once');
    }

    /**
     * @return list<string>
     */
    private function boxes(KernelBrowser $browser, string $userAgent = NativeChromeTest::WEB): array
    {
        $crawler = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        return array_keys(array_filter(self::BOXES, static fn (string $box): bool => $crawler->filter($box)->count() > 0));
    }

    private function everythingAtOnce(KernelBrowser $browser): void
    {
        $this->sql($browser, 'UPDATE player SET registered_at = :registered WHERE id = :player', ['registered' => TestClock::now()->modify('-5 days')->format('Y-m-d H:i:s')]);
        $this->sql($browser, 'UPDATE user_account SET email_verified_at = NULL WHERE user_id = (SELECT user_id FROM player WHERE id = :player)');
        $this->sql($browser, 'INSERT INTO membership (id, player_id, platform, created_at, granted_until) VALUES (:id, :player, :platform, :created, :ends)', [
            'id' => Uuid::uuid7()->toString(),
            'platform' => 'web',
            'created' => TestClock::sqlParameter(),
            'ends' => TestClock::now()->modify('+30 days')->format('Y-m-d H:i:s'),
        ]);
        $this->sql($browser, "INSERT INTO badge (id, player_id, type, earned_at, tier) VALUES (:id, :player, 'streak', :earned, 1)", ['id' => Uuid::uuid7()->toString(), 'earned' => TestClock::sqlParameter()]);

        $email = $browser->getContainer()->get(Connection::class)->fetchOne('SELECT email FROM user_account WHERE user_id = (SELECT user_id FROM player WHERE id = :player)', ['player' => self::DANA]);
        self::assertIsString($email);
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new EmailSuppression(Uuid::uuid7(), $email, TestClock::now(), 'NoEmail', null, 'unread_digest'));
        $entityManager->flush();
    }

    private function hide(KernelBrowser $browser, HintType $hint): void
    {
        $browser->request('POST', '/en/dismiss-hint', ['type' => $hint->value]);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function sql(KernelBrowser $browser, string $sql, array $parameters = []): void
    {
        if (str_contains($sql, ':player')) {
            $parameters['player'] = self::DANA;
        }

        $browser->getContainer()->get(Connection::class)->executeStatement($sql, $parameters);
    }
}
