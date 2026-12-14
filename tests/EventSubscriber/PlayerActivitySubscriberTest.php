<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * User ids are randomized per run: the Redis dedup marker is not rolled back
 * by DAMA (same caveat as the login rate limiter), so a fixture player would
 * be silently short-circuited on every run after the first.
 */
final class PlayerActivitySubscriberTest extends WebTestCase
{
    // What the shells really send (ios/…/AppDelegate.swift, android/…/MspApplication.kt prefix + Hotwire Native's own)
    private const string IOS_APP_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';
    private const string ANDROID_APP_UA = 'MySpeedPuzzling Android/1.0; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';
    private const string BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function testAuthenticatedRequestRecordsActivityOncePerDay(): void
    {
        $browser = self::createClient();
        [$userAccount, $player] = $this->seedAccount($browser);

        $browser->loginUser($userAccount, 'main');
        $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();

        self::assertSame(1, $this->countRowsFor($browser, $player));

        // Second request the same day: the marker (and the upsert underneath) dedup it
        $browser->request('GET', '/en/edit-profile');

        self::assertSame(1, $this->countRowsFor($browser, $player));
    }

    /**
     * @return iterable<string, array{string, array{seen_web: bool, seen_ios: bool, seen_android: bool}}>
     */
    public static function platformProvider(): iterable
    {
        yield 'web browser' => [self::BROWSER_UA, ['seen_web' => true, 'seen_ios' => false, 'seen_android' => false]];
        yield 'iOS app' => [self::IOS_APP_UA, ['seen_web' => false, 'seen_ios' => true, 'seen_android' => false]];
        yield 'Android app' => [self::ANDROID_APP_UA, ['seen_web' => false, 'seen_ios' => false, 'seen_android' => true]];
    }

    /**
     * @param array{seen_web: bool, seen_ios: bool, seen_android: bool} $expectedFlags
     */
    #[DataProvider('platformProvider')]
    public function testRecordsThePlatformTheRequestCameFrom(string $userAgent, array $expectedFlags): void
    {
        $browser = self::createClient();
        [$userAccount, $player] = $this->seedAccount($browser);

        $browser->loginUser($userAccount, 'main');
        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        self::assertSame($expectedFlags, $this->platformFlagsFor($browser, $player));
    }

    public function testSecondPlatformTheSameDaySetsItsFlagToo(): void
    {
        $browser = self::createClient();
        [$userAccount, $player] = $this->seedAccount($browser);
        $browser->loginUser($userAccount, 'main');

        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => self::BROWSER_UA]);
        self::assertResponseIsSuccessful();

        // The web visit's dedup marker must not swallow the first visit from the app
        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => self::IOS_APP_UA]);
        self::assertResponseIsSuccessful();

        self::assertSame(1, $this->countRowsFor($browser, $player));
        self::assertSame(
            ['seen_web' => true, 'seen_ios' => true, 'seen_android' => false],
            $this->platformFlagsFor($browser, $player),
        );

        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => self::ANDROID_APP_UA]);

        self::assertSame(1, $this->countRowsFor($browser, $player));
        self::assertSame(
            ['seen_web' => true, 'seen_ios' => true, 'seen_android' => true],
            $this->platformFlagsFor($browser, $player),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fetchedByAnAppProvider(): iterable
    {
        yield 'Android path configuration (the web view\'s cookies, no app user agent)' => ['/native/path-configuration/android_v1.json', 'okhttp/5.3.2'];
        yield 'iOS path configuration' => ['/native/path-configuration/ios_v1.json', 'MySpeedPuzzling/1323 CFNetwork/3896.200.61 Darwin/27.2.0'];
        yield 'path configuration without any user agent' => ['/native/path-configuration/android_v1.json', ''];
        yield 'any other page fetched by an app\'s HTTP client' => ['/en/edit-profile', 'okhttp/5.3.2'];
    }

    #[DataProvider('fetchedByAnAppProvider')]
    public function testARequestAnAppMakesBesideItsWebViewIsNoWebVisit(string $path, string $userAgent): void
    {
        $browser = self::createClient();
        [$userAccount, $player] = $this->seedAccount($browser);
        $browser->loginUser($userAccount, 'main');

        $browser->request('GET', $path, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->countRowsFor($browser, $player));

        // The app's own page right after it: the player was in the app only
        $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => self::ANDROID_APP_UA]);
        self::assertSame(
            ['seen_web' => false, 'seen_ios' => false, 'seen_android' => true],
            $this->platformFlagsFor($browser, $player),
        );
    }

    public function testAnonymousRequestRecordsNothing(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        /** @var int|string $count */
        $count = $connection->fetchOne('SELECT COUNT(*) FROM player_activity_day');

        self::assertSame(0, (int) $count);
    }

    /**
     * @return array{UserAccount, Player}
     */
    private function seedAccount(KernelBrowser $browser): array
    {
        $email = sprintf('activity-sub+%s@example.com', bin2hex(random_bytes(4)));
        $userId = 'msp|' . bin2hex(random_bytes(8));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $player = new Player(Uuid::uuid7(), 'PASU' . bin2hex(random_bytes(2)), $userId, null, TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist($player);
        $entityManager->flush();

        return [$userAccount, $player];
    }

    private function countRowsFor(KernelBrowser $browser, Player $player): int
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        /** @var int|string $count */
        $count = $connection->fetchOne(
            'SELECT COUNT(*) FROM player_activity_day WHERE player_id = :id',
            ['id' => $player->id->toString()],
        );

        return (int) $count;
    }

    /**
     * @return array{seen_web: bool, seen_ios: bool, seen_android: bool}
     */
    private function platformFlagsFor(KernelBrowser $browser, Player $player): array
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        /** @var false|array{seen_web: bool, seen_ios: bool, seen_android: bool} $row */
        $row = $connection->fetchAssociative(
            'SELECT seen_web, seen_ios, seen_android FROM player_activity_day WHERE player_id = :id',
            ['id' => $player->id->toString()],
        );

        self::assertNotFalse($row);

        return [
            'seen_web' => (bool) $row['seen_web'],
            'seen_ios' => (bool) $row['seen_ios'],
            'seen_android' => (bool) $row['seen_android'],
        ];
    }
}
