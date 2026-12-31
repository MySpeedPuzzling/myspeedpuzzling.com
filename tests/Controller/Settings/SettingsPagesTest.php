<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Settings;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EmailSuppression;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Query\GetPlayerReviewCounts;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationTopic;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * Settings (docs/features/settings.md): the list and its pages - who gets in, what is where, every locale, web and apps.
 */
final class SettingsPagesTest extends WebTestCase
{
    use PushPhoneSeeding;

    private const array PAGES = [
        'settings',
        'edit_profile',
        'settings_privacy',
        'settings_features',
        'push_notification_settings',
        'settings_security',
        'settings_connected_apps',
        'my_fields',
        'settings_developers',
        'settings_delete_account',
    ];

    public function testAGuestSignsInFirst(): void
    {
        $browser = self::createClient();
        $router = $browser->getContainer()->get(RouterInterface::class);

        foreach (self::PAGES as $route) {
            $browser->request('GET', $router->generate($route, ['_locale' => 'en']));
            self::assertTrue($browser->getResponse()->isRedirect(), $route);
            self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'), $route);
        }

        $browser->request('GET', '/en/notification-settings/news');
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    /**
     * One walk per locale: each locale meets all pages, the platforms take turns (the markup varies by platform, the
     * texts by locale)
     *
     * @return iterable<string, array{string, null|string}>
     */
    public static function walks(): iterable
    {
        [$ios, $android] = array_values(array_slice(NativeAppPurchaseCanaryTest::APP_USER_AGENTS, 0, 2));

        yield 'cs, web' => ['cs', null];
        yield 'en, web' => ['en', null];
        yield 'de, iOS' => ['de', $ios];
        yield 'es, Android' => ['es', $android];
        yield 'fr, iOS' => ['fr', $ios];
        yield 'ja, Android' => ['ja', $android];
    }

    #[DataProvider('walks')]
    public function testEveryPageRendersWithItsTexts(string $locale, null|string $userAgent): void
    {
        $browser = self::createClient(server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $router = $browser->getContainer()->get(RouterInterface::class);

        foreach (self::PAGES as $route) {
            $crawler = $browser->request('GET', $router->generate($route, ['_locale' => $locale]));
            self::assertResponseIsSuccessful($route);
            self::assertCount(1, $crawler->filter('main h1'), $route);
            self::assertStringContainsString('noindex', (string) $crawler->filter('meta[name="robots"]')->attr('content'), $route);

            $text = $crawler->filter('main')->text();
            self::assertDoesNotMatchRegularExpression('/\b(settings|edit_profile|my_fields|menu|forms)\.[a-z_]+/', $text, "$route shows a translation key");

            if ($route !== 'settings') {
                // The apps have their own Back, the web goes to the list
                $back = $crawler->filter('.settings-back a');
                self::assertCount(1, $back, $route);
                $parent = $route === 'settings_connected_apps' ? 'settings_security' : 'settings';
                self::assertSame($router->generate($parent, ['_locale' => $locale]), $back->attr('href'), $route);
                self::assertStringContainsString('web-back', $crawler->filter('.settings-back')->outerHtml(), $route);
            }
        }

        // The topics of the notifications, a level deeper
        $notifications = $router->generate('push_notification_settings', ['_locale' => $locale]);
        self::seedPhone(PlayerFixture::PLAYER_WITH_STRIPE);

        // The lock screen is a topic of the apps that have its cards
        if ($userAgent !== null) {
            $browser->setServerParameter('HTTP_USER_AGENT', str_replace('bridge-components: [', 'bridge-components: [live-card ', $userAgent));
        }

        foreach (NotificationTopic::cases() as $topic) {
            if ($userAgent === null && $topic === NotificationTopic::LockScreen) {
                continue;
            }

            $crawler = $browser->request('GET', $notifications . '/' . $topic->value);
            self::assertResponseIsSuccessful($topic->value);
            self::assertStringContainsString('noindex', (string) $crawler->filter('meta[name="robots"]')->attr('content'), $topic->value);
            self::assertSame($notifications, $crawler->filter('.settings-back.web-back a')->attr('href'), $topic->value);
            self::assertDoesNotMatchRegularExpression(
                '/\b(settings|notification_settings|edit_profile|native_app|activity_digest|partner_finder|data_import|forms)\.[a-z_]+/',
                $crawler->filter('main')->text(),
                $topic->value . ' shows a translation key',
            );
        }
    }

    public function testTheListOpensEveryPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/settings');
        self::assertResponseIsSuccessful();

        $links = $crawler->filter('[data-testid="settings"] a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
        self::assertSame([
            '/en/edit-profile',
            // Results to check, the fixtures leave this player some
            '/en/review-results',
            '/en/settings/privacy',
            '/en/settings/features',
            '/en/notification-settings',
            '/en/settings/security',
            '/en/appearance',
            '/en/custom-fields',
            '/en/settings/developers',
            '/en/settings/delete-account',
        ], $links);

        // The account menu has one door
        self::assertGreaterThan(0, $crawler->filter('header a[href="/en/settings"]')->count());
        self::assertCount(0, $crawler->filter('header a[href="/en/edit-profile"]'));
    }

    public function testWhatWaitsForThePlayerStandsOnTopOnlyWhileItIsTrue(): void
    {
        $browser = self::createClient();
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $newcomer = new Player(Uuid::uuid7(), 'nothingwaits', 'msp|' . Uuid::uuid7()->toString(), 'Nora Newcomer', TestClock::now());
        $entityManager->persist($newcomer);
        $entityManager->persist(new EmailSuppression(Uuid::uuid7(), PlayerFixture::PLAYER_REGULAR_EMAIL, TestClock::now(), 'NoEmail', null, 'unread_digest'));
        $entityManager->flush();

        TestingLogin::asPlayer($browser, $newcomer->id->toString());
        $entityManager->getRepository(UserAccount::class)->findOneBy(['userId' => $newcomer->userId])?->markEmailVerified(TestClock::now());
        $entityManager->flush();
        self::assertCount(0, $browser->request('GET', '/en/settings')->filter('[data-testid="settings-waiting"]'));
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $waiting = $browser->request('GET', '/en/settings')->filter('[data-testid="settings-waiting"]');
        self::assertResponseIsSuccessful();

        // The fixtures leave the player several first tries of one puzzle
        $count = $browser->getContainer()->get(GetPlayerReviewCounts::class)->forPlayer(PlayerFixture::PLAYER_REGULAR)->waiting();
        self::assertGreaterThan(0, $count);
        self::assertSame((string) $count, $waiting->filter('[data-testid="settings-results-to-check"] .ns-row-value')->text());
        self::assertStringContainsString("Our e-mails don't reach you", $waiting->filter('[data-testid="settings-mail-problem"]')->text());
        self::assertSame(['/en/review-results', '/en/edit-profile/change-email'], $waiting->filter('a')->extract(['href']));
    }

    public function testAnAddressNotConfirmedIsALineUnlessItBounces(): void
    {
        $browser = self::createClient();
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE user_account SET email_verified_at = NULL WHERE email = :email', ['email' => PlayerFixture::PLAYER_REGULAR_EMAIL]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $line = $browser->request('GET', '/en/settings')->filter('[data-testid="settings-mail-unconfirmed"]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Confirm your e-mail', $line->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_EMAIL, $line->text());

        // Where it leads, a code is sent and typed; the same from "Sign-in and security"
        $crawler = $browser->request('GET', (string) $line->attr('href'));
        self::assertCount(1, $crawler->filter('form[action="/resend-email-verification"] input[name="return"][value="/en/settings"]'));
        $crawler = $browser->request('GET', '/en/settings/security');
        self::assertCount(1, $crawler->filter('form[action="/resend-email-verification"][data-testid="settings-email-unconfirmed"]'));

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new EmailSuppression(Uuid::uuid7(), PlayerFixture::PLAYER_REGULAR_EMAIL, TestClock::now(), 'NoEmail', null, 'unread_digest'));
        $entityManager->flush();

        $waiting = $browser->request('GET', '/en/settings')->filter('[data-testid="settings-waiting"]');
        self::assertCount(1, $waiting->filter('[data-testid="settings-mail-problem"]'));
        self::assertCount(0, $waiting->filter('[data-testid="settings-mail-unconfirmed"]'));
    }

    public function testTheOldAddressesStillLeadToTheSetting(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $crawler = $browser->request('GET', '/en/edit-profile');
        $moved = json_decode((string) $crawler->filter('[data-settings-page-moved-value]')->attr('data-settings-page-moved-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($moved);

        foreach (['danger-zone', 'result-photos', 'custom-fields', 'blocked-players'] as $anchor) {
            self::assertArrayHasKey($anchor, $moved);
        }

        $pages = [];

        foreach ($moved as $address) {
            self::assertIsString($address);
            $pages[explode('#', $address)[0]][] = explode('#', $address)[1] ?? null;
        }

        foreach ($pages as $page => $anchors) {
            self::assertNotSame($router->generate('edit_profile', ['_locale' => 'en']), $page, 'It would lead back to itself');
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);

            foreach (array_filter($anchors) as $anchor) {
                self::assertSelectorExists('[id="' . $anchor . '"]', "$page has no #$anchor");
            }
        }
    }

    public function testASocialConnectionStartedBeforeTheMoveEndsOnSecurity(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-profile?social_link_result=linked&provider=google');
        self::assertResponseRedirects();
        self::assertStringStartsWith('/en/settings/security?social_link_result=linked', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAPersonalAccessTokenIsCreatedOnlyByItsOwnForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET fair_use_policy_accepted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        $browser->request('POST', '/en/create-personal-access-token', ['token_name' => 'From elsewhere']);
        self::assertResponseRedirects('/en/settings/developers');
        $crawler = $browser->followRedirect();
        self::assertSelectorNotExists('[data-testid="pat-created"]');

        $browser->submit($crawler->filter('[data-testid="settings-create-token"]')->form(), ['token_name' => 'My sheet']);
        self::assertResponseRedirects('/en/settings/developers');
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-testid="pat-created"] code', 'msp_pat_');
        $created = $browser->getCrawler()->filter('[data-testid="pat-created"]');
        self::assertSame($created->filter('code')->text(), $created->filter('[data-controller="copy-link"]')->attr('data-copy-link-url-value'), '"Copy" takes the whole token');
    }
}
