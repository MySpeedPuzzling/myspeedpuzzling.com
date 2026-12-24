<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Services\DuplicateResults\DailyDuplicateDetection;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\DuplicateDetectedBy;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Tests\NothingElseOnOwnProfile;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The own profile has one notice above the content, the most important one, and in its season one card under it - in
 * Home's order (Services\WhatStandsAboveTheContent, OneNoticeAboveHomeFeedTest). Somebody else's profile has neither.
 */
final class OneNoticeOnOwnProfileTest extends WebTestCase
{
    use NothingElseOnOwnProfile;

    private const string DANA = DuplicateResultsFixture::PLAYER_TWINS;

    private const array BOXES = [
        'e-mail does not arrive' => '[data-email-undeliverable]',
        'results to check' => '[data-testid="review-results-banner"]',
        'confirm your e-mail' => '[data-email-unverified]',
        'country' => '[data-testid="add-country"]',
        'time zone' => '[data-testid="add-time-zone"]',
        'the month' => '[data-testid="month-card-profile"]',
        'Puzzled' => '[data-testid="puzzled-entry-profile"]',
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
        self::assertCount(0, $browser->getCrawler()->filter('#msp-account-notices'), 'the apps fill it on their own');

        $this->sql($browser, "UPDATE result_duplicate_case SET status = 'both_real' WHERE player_id = :player AND status = 'open'");
        self::assertSame(['confirm your e-mail', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, 'UPDATE user_account SET email_verified_at = registered_at');
        self::assertSame(['country', 'Puzzled'], $this->boxes($browser));

        $this->hide($browser, HintType::PlayersCountryNudge);
        self::assertSame(['time zone', 'Puzzled'], $this->boxes($browser));

        // Extra copies we removed: Home leaves them out in a season, so they are said here
        $this->hide($browser, HintType::ProfileCompletion);
        self::assertSame(['results to check', 'Puzzled'], $this->boxes($browser));

        $this->sql($browser, 'DELETE FROM result_auto_removal WHERE player_id = :player');
        self::assertSame(['Puzzled'], $this->boxes($browser));

        $this->hide($browser, HintType::Puzzled2026Entry);
        self::assertSame([], $this->boxes($browser));
    }

    public function testGettingStartedAsksForTheCountryAndTheTimeZoneItself(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->nothingToCheck($browser);
        TestingLogin::asPlayer($browser, self::DANA);
        $this->sql($browser, 'UPDATE player SET registered_at = :registered, country = NULL, timezone = NULL WHERE id = :player', ['registered' => TestClock::now()->modify('-5 days')->format('Y-m-d H:i:s')]);

        // The first puzzle is added: the rest never stands with the season's card
        self::assertSame(['Puzzled'], $this->boxes($browser));

        $this->hide($browser, HintType::Puzzled2026Entry);
        self::assertSame(['getting started'], $this->boxes($browser));

        $this->hide($browser, HintType::GettingStartedChecklist);
        self::assertSame(['country'], $this->boxes($browser));
    }

    public function testANewcomerReadsWhatToDoFirstBeforeConfirmingTheEmail(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $newcomer = new Player(Uuid::uuid7(), 'newcomer9', 'msp|' . Uuid::uuid7()->toString(), 'Nora Newcomer', TestClock::now()->modify('-3 days'));
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($newcomer);
        $entityManager->flush();
        TestingLogin::asPlayer($browser, $newcomer->id->toString());
        $this->sql($browser, 'UPDATE user_account SET email_verified_at = NULL WHERE user_id = :user', ['user' => (string) $newcomer->userId]);

        self::assertSame(['getting started'], $this->boxes($browser, playerId: $newcomer->id->toString()));
    }

    public function testSomebodyElsesProfileHasNone(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $browser->getContainer()->get(DailyDuplicateDetection::class)->run(DuplicateDetectedBy::Cron);
        TestingLogin::asPlayer($browser, self::DANA);
        $this->everythingAtOnce($browser);
        $this->sql($browser, 'DELETE FROM email_suppression');

        // About the viewer's own account, on every page
        self::assertSame(['confirm your e-mail'], $this->boxes($browser, playerId: PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    /**
     * @return list<string>
     */
    private function boxes(KernelBrowser $browser, string $userAgent = NativeChromeTest::WEB, string $playerId = self::DANA): array
    {
        $crawler = $browser->request('GET', '/en/player-profile/' . $playerId, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        return array_keys(array_filter(self::BOXES, static fn (string $box): bool => $crawler->filter($box)->count() > 0));
    }

    private function everythingAtOnce(KernelBrowser $browser): void
    {
        // No newcomer any more: getting started would ask for the country and the time zone
        $this->sql($browser, 'UPDATE player SET registered_at = :registered, country = NULL, timezone = NULL WHERE id = :player', ['registered' => TestClock::now()->modify('-60 days')->format('Y-m-d H:i:s')]);
        $this->sql($browser, 'UPDATE user_account SET email_verified_at = NULL WHERE user_id = (SELECT user_id FROM player WHERE id = :player)');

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
