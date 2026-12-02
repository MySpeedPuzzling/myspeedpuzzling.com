<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\MinimumAge;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Environment;

/**
 * The Help and support page (the stores' support URL) and how the apps reach it and the legal pages without the footer
 * (docs/features/mobile-apps/store/privacy-answers.md P1, P2)
 */
final class ContactControllerTest extends WebTestCase
{
    /** docs/features/feature_flags.md "LEGAL_TEXTS_V2" */
    private const string LEGAL_FLAG = 'LEGAL_TEXTS_V2';

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_ENV[self::LEGAL_FLAG], $_SERVER[self::LEGAL_FLAG]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function legalPagesInForce(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield "privacy policy {$locale}" => [$locale, 'privacy_policy', 'privacy_policy.content'];
            yield "terms {$locale}" => [$locale, 'terms_of_service', 'terms_of_service.content'];
        }
    }

    /**
     * Until Jan approves the drafts the web keeps the texts in force: no minimum age, no "24 hours", no apps section
     */
    #[DataProvider('legalPagesInForce')]
    public function testWithTheFlagOffTheLegalPagesKeepTheTextsInForce(string $locale, string $route, string $key): void
    {
        $browser = self::createClient();
        $container = $browser->getContainer();
        $url = $container->get('router')->generate($route, ['_locale' => $locale]);
        $inForce = $container->get('translator')->trans($key, [], 'messages', $locale);

        $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        // The first heading of the text in force, as it was on main
        self::assertSame(1, preg_match('/<h1>(.*?)<\/h1>/su', $inForce, $heading));
        self::assertStringContainsString($heading[1], $html);
        self::assertStringNotContainsString('%min_age%', $html);
        self::assertStringNotContainsString('%min_age%', $inForce);

        $drafts = $route === 'privacy_policy'
            ? ['privacy_policy.content_v2']
            : ['terms_of_service.general_v2', 'terms_of_service.membership_v2', 'terms_of_service.final_v2'];

        foreach ($drafts as $draft) {
            $text = $container->get('translator')->trans($draft, [], 'messages', $locale);
            // Every draft sentence that names the minimum age must be absent
            foreach (preg_split('/(?<=<\\/li>|<\\/p>)/u', $text) ?: [] as $fragment) {
                if (str_contains($fragment, '%min_age%')) {
                    $sentence = trim(strip_tags(str_replace('%min_age%', (string) MinimumAge::YEARS, $fragment)));
                    self::assertStringNotContainsString($sentence, strip_tags($html), "{$draft} leaks its minimum age");
                }
            }
        }

        self::assertStringNotContainsString('at least ' . MinimumAge::YEARS . ' years old', $html);
        self::assertStringNotContainsString('usually within 24 hours', $html);
        self::assertStringNotContainsString('MySpeedPuzzling apps for iOS and Android', $html);
    }

    private static function legalDraftsOn(): void
    {
        self::ensureKernelShutdown();
        $_ENV[self::LEGAL_FLAG] = $_SERVER[self::LEGAL_FLAG] = '1';
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportPaths(): iterable
    {
        yield 'en' => ['/en/contact'];
        yield 'cs' => ['/kontakt'];
        yield 'de' => ['/de/kontakt'];
        yield 'es' => ['/es/contacto'];
        yield 'fr' => ['/fr/contact'];
        yield 'ja' => ['/ja/' . rawurlencode('お問い合わせ')];
    }

    #[DataProvider('supportPaths')]
    public function testGuestsSeeHowToGetHelpInEveryLanguage(string $path): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', $path);

        $this->assertResponseIsSuccessful();
        $page = $crawler->filter('[data-testid="support-page"]');
        self::assertCount(1, $page);
        self::assertStringNotContainsString('nefunguje', $page->text(), 'the old Czech prototype is gone');
        self::assertCount(1, $page->filter('a[href="mailto:' . SupportContact::GENERAL_EMAIL . '"]'));
        self::assertCount(1, $page->filter('a[href="mailto:' . SupportContact::ACCOUNT_EMAIL . '"]'));
        self::assertCount(1, $page->filter('[data-testid="legal-link-privacy"]'));
        self::assertCount(1, $page->filter('[data-testid="legal-link-terms"]'));
        self::assertCount(1, $page->filter('[data-testid="legal-link-data-deletion"]'));
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/contact');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="support-page"] a[data-turbo-frame="modal-frame"][href*="feedback"]'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function appUserAgents(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $name => $userAgent) {
            yield $name => [$userAgent];
        }
    }

    #[DataProvider('appUserAgents')]
    public function testTheAppsReachSupportAndTheLegalPagesFromTheMenu(string $userAgent): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/contact', server: ['HTTP_USER_AGENT' => $userAgent]);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('footer.site-footer'), 'the apps have no footer');
        $menu = $crawler->filter('#navbarCollapse');
        self::assertCount(1, $menu->filter('[data-testid="legal-link-support"]'));
        self::assertCount(1, $menu->filter('[data-testid="legal-link-privacy"]'));
        self::assertCount(1, $menu->filter('[data-testid="legal-link-terms"]'));
        self::assertCount(1, $menu->filter('[data-testid="legal-link-data-deletion"]'));

        // Next to the account settings too, outside the header the apps may replace with native chrome
        $crawler = $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent]);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="edit-profile-legal-links"] [data-testid="legal-link-privacy"]'));
    }

    public function testTheWebKeepsItsFooterAndNoExtraLinksInEditProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/edit-profile');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="edit-profile-legal-links"]'));
        self::assertCount(0, $crawler->filter('#navbarCollapse [data-testid="legal-link-support"]'));
    }

    #[DataProvider('appUserAgents')]
    public function testGoogleAnalyticsNeverLoadsInTheApps(string $userAgent): void
    {
        $browser = self::createClient();
        // One kernel for both requests - a reboot would drop the global set here
        $browser->disableReboot();
        $twig = self::getContainer()->get(Environment::class);
        // Empty in the test environment - set, so the app's "no analytics" cannot pass by itself
        $twig->addGlobal('ga_tracking', 'G-TESTING');

        $browser->request('GET', '/en/contact');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('data-analytics-tracking-id-value="G-TESTING"', (string) $browser->getResponse()->getContent(), 'web control');

        $browser->request('GET', '/en/contact', server: ['HTTP_USER_AGENT' => $userAgent]);
        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('G-TESTING', $html);
        self::assertStringNotContainsString('data-analytics-tracking-id-value', $html);
    }

    #[DataProvider('appUserAgents')]
    public function testTheAppsShowTheTermsWithoutTheMembershipPart(string $userAgent): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/terms-of-service');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="terms-membership"]'), 'web control');

        $crawler = $browser->request('GET', '/en/terms-of-service', server: ['HTTP_USER_AGENT' => $userAgent]);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="terms-membership"]'));
        $text = $crawler->filter('.terms-of-service')->text();
        self::assertStringNotContainsString('Stripe', $text);
        self::assertStringContainsString('at least ' . MinimumAge::YEARS . ' years old', $text);
    }

    public function testThePrivacyPolicyStatesTheMinimumAgeAndTheApps(): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();

        foreach (['/en/privacy-policy', '/zasady-ochrany-osobnich-udaju'] as $path) {
            $crawler = $browser->request('GET', $path);
            $this->assertResponseIsSuccessful();
            $text = $crawler->filter('.terms-of-service')->text();
            self::assertStringNotContainsString('%min_age%', $text);
            self::assertStringContainsString((string) MinimumAge::YEARS, $text);
            self::assertStringNotContainsString('Seznam.cz', $text);
        }
    }
}
