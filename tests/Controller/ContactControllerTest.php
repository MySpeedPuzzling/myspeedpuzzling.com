<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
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
     * Until Jan approves the drafts the web keeps the texts in force: no draft-only section (the apps, children), no
     * report-time promise, no age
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

        // The text in force, by its own "Last updated" line (the drafts carry a newer date)
        self::assertSame(1, preg_match('/<em><small>(.*?)<\/small><\/em>/su', $inForce, $updated));
        self::assertStringContainsString($updated[1], $html);

        $drafts = $route === 'privacy_policy'
            ? ['privacy_policy.content_v2']
            : ['terms_of_service.general_v2', 'terms_of_service.membership_v2', 'terms_of_service.final_v2'];

        foreach ($drafts as $draft) {
            $text = $container->get('translator')->trans($draft, [], 'messages', $locale);
            // Every heading only the draft has (the apps, children, account, community rules ...) is absent
            preg_match_all('/<h[23][^>]*>(.*?)<\/h[23]>/su', $text, $headings);

            if (preg_match('/<em><small>(.*?)<\/small><\/em>/su', $text, $draftUpdated) === 1 && $draftUpdated[1] !== $updated[1]) {
                self::assertStringNotContainsString($draftUpdated[1], $html, "{$draft} is shown");
            }

            foreach ($headings[1] as $draftHeading) {
                if (!str_contains($inForce, $draftHeading)) {
                    self::assertStringNotContainsString($draftHeading, $html, "{$draft} leaks its section \"{$draftHeading}\"");
                }
            }
        }

        self::assertStringNotContainsString('%min_age%', $html);
        self::assertStringNotContainsString('24 hours', $html);
        self::assertStringNotContainsString('MySpeedPuzzling apps for iOS and Android', $html);
    }

    /**
     * Jan 2026-12-02: one public support address - no personal address in anything a visitor, a player or a store
     * reviewer reads (templates, translations, e-mails, store listings). Internal routing may keep one.
     */
    public function testNoPersonalAddressIsShownPublicly(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [
            ...glob($root . '/translations/*.yml') ?: [],
            ...glob($root . '/ios/fastlane/metadata/*/*.txt') ?: [],
            ...glob($root . '/android/fastlane/metadata/android/*/*.txt') ?: [],
        ];
        $templates = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/templates', \FilesystemIterator::SKIP_DOTS));

        foreach ($templates as $template) {
            if ($template instanceof \SplFileInfo && $template->getExtension() === 'twig') {
                $files[] = $template->getPathname();
            }
        }

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);

            foreach (['simona@speedpuzzling.cz', 'jan@myspeedpuzzling.com'] as $personal) {
                self::assertStringNotContainsString($personal, $content, sprintf('%s shows a personal address - use %s (SupportContact)', substr($file, strlen($root) + 1), SupportContact::EMAIL));
            }
        }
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
        self::assertCount(1, $page->filter('a[href="mailto:' . SupportContact::EMAIL . '"]'));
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
        self::assertStringContainsString('at least the age of digital consent in your country', $text);
    }

    /**
     * Jan 2026-12-03 (replacing "no minimum age" of 12-02): an account needs the age of digital consent of Art. 8 GDPR
     * in the EU/EEA (15 in the Czech Republic, 13-16 elsewhere) and 13 everywhere else; no hour promise for reports
     */
    public function testTheDraftsStateTheMinimumAgeAndNoReportDeadline(): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();

        foreach (['/en/privacy-policy', '/zasady-ochrany-osobnich-udaju'] as $path) {
            $crawler = $browser->request('GET', $path);
            $this->assertResponseIsSuccessful();
            $text = $crawler->filter('.terms-of-service')->text();
            self::assertStringNotContainsString('%min_age%', $text);
            self::assertStringContainsString('GDPR', $text);
        }

        $crawler = $browser->request('GET', '/en/privacy-policy');
        $text = $crawler->filter('.terms-of-service')->text();
        // The legal review's follow-ups (2026-12-03): competitions, online competitions and the other data the drafts
        // did not name - every locale carries the same sections and sub-sections
        self::assertStringContainsString('21. Competitions and events', $text);
        self::assertStringContainsString('22. Online competitions', $text);
        self::assertStringContainsString('23. Other data we process', $text);
        self::assertStringContainsString('The live video runs through our own server and we do not record it.', $text);
        // Jan's F7 (2026-12-03): the online photos rest on legitimate interest with the right to object; photos taken
        // before the change keep their consent, which can be withdrawn. Sections 21 and 22 are linked by id
        self::assertStringContainsString('for the photos, our legitimate interest, and that of the organisers, in a fair competition and in resolving disputes about times (Art. 6(1)(f) GDPR); you can object to it', $text);
        self::assertStringContainsString('Photos taken before 4 December 2026 were taken with your consent', $text);
        self::assertStringNotContainsString('asks for your consent', $text);
        self::assertCount(1, $crawler->filter('.terms-of-service h2#competitions'));
        self::assertCount(1, $crawler->filter('.terms-of-service h2#online-competitions'));
        $englishSections = $crawler->filter('.terms-of-service h2')->count();
        $englishSubsections = $crawler->filter('.terms-of-service h3')->count();
        $router = $browser->getContainer()->get('router');
        $englishTerms = $browser->request('GET', '/en/terms-of-service');
        self::assertStringContainsString('If you organise an event on MySpeedPuzzling', $englishTerms->filter('.terms-of-service')->text());
        $englishTermsSections = $englishTerms->filter('.terms-of-service h2')->count();

        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $localized = $browser->request('GET', $router->generate('privacy_policy', ['_locale' => $locale]));
            $this->assertResponseIsSuccessful();
            self::assertCount($englishSections, $localized->filter('.terms-of-service h2'), "{$locale}: sections");
            self::assertCount($englishSubsections, $localized->filter('.terms-of-service h3'), "{$locale}: sub-sections");
            self::assertStringStartsWith('23.', $localized->filter('.terms-of-service h2')->last()->text(), $locale);
            self::assertCount(1, $localized->filter('.terms-of-service h2#online-competitions'), "{$locale}: section 22's id");
            $terms = $browser->request('GET', $router->generate('terms_of_service', ['_locale' => $locale]));
            self::assertCount($englishTermsSections, $terms->filter('.terms-of-service h2'), "{$locale}: the Terms with the organisers' section");
        }

        // E-mail goes out only through SES; Seznam is named only for the inbound mailbox (MX on Seznam Email Profi)
        self::assertStringContainsString('Seznam.cz, a.s. (Czech Republic) – our mailbox', $text);
        self::assertStringNotContainsString('Seznam.cz, a.s. (Czech Republic) – delivery of our e-mails', $text);
        self::assertStringContainsString('20. Children', $text);
        self::assertStringContainsString('Art. 8 GDPR', $text);
        self::assertStringContainsString('We do not direct advertising or marketing at children', $text);
        self::assertStringContainsString('the report – the reason, what the reporter wrote and the copy of the reported content – is kept', $text);
        self::assertStringNotContainsString('years old', $text);
        self::assertStringContainsString('everywhere else you must be at least 13', $text);
        self::assertStringContainsString('if we learn that an account belongs to a younger child, we delete it after writing to the account', $text);
        self::assertStringContainsString('Organisers can enter younger participants in their events (section 21)', $text);
        self::assertStringNotContainsString('no minimum age', $text);

        // The report promise lives in the community rules' paragraph that sends people to the Help and support page;
        // other sections may name hours (the store subscription's "at least 24 hours before the end of the period")
        $router = $browser->getContainer()->get('router');

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $crawler = $browser->request('GET', $router->generate('terms_of_service', ['_locale' => $locale]));
            $contactPath = $router->generate('contact', ['_locale' => $locale]);
            $reportParagraphs = $crawler->filter('.terms-of-service p')->reduce(
                static fn (Crawler $paragraph): bool => $paragraph->filter(sprintf('a[href="%s"]', $contactPath))->count() > 0,
            );

            self::assertGreaterThan(0, $reportParagraphs->count(), "{$locale}: the community rules' report paragraph");
            $reportParagraphs->each(static function (Crawler $paragraph) use ($locale): void {
                self::assertStringNotContainsString('24', $paragraph->text(), "{$locale}: no hour promise for reports");
            });
        }
    }
}
