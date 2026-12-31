<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Controller\PrivacyPolicyController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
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
    use OverridesFeatureFlagEnv;

    /** docs/features/feature_flags.md "LEGAL_TEXTS_V2" */
    private const string LEGAL_FLAG = 'LEGAL_TEXTS_V2';

    /**
     * The privacy policy's last line - the day is PrivacyPolicyController::UPDATED_ON, nothing to change here
     */
    private static function updatedOn(string $locale): string
    {
        $day = new \DateTimeImmutable(PrivacyPolicyController::UPDATED_ON);

        return match ($locale) {
            'en' => 'Last updated: ' . $day->format('j F Y'),
            'cs' => 'Poslední aktualizace: ' . new \IntlDateFormatter('cs', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE)->format($day),
            'de' => 'Zuletzt aktualisiert: ' . new \IntlDateFormatter('de', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE)->format($day),
            'es' => 'Última actualización: ' . new \IntlDateFormatter('es', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE)->format($day),
            'fr' => 'Dernière mise à jour : ' . new \IntlDateFormatter('fr', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE)->format($day),
            'ja' => '最終更新: ' . $day->format('Y年n月j日'),
            default => throw new \LogicException($locale),
        };
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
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

        // In the settings too, outside the header the apps may replace with native chrome
        $crawler = $browser->request('GET', '/en/settings', server: ['HTTP_USER_AGENT' => $userAgent]);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="settings-legal-links"] [data-testid="legal-link-privacy"]'));
    }

    public function testTheWebKeepsItsFooterAndNoExtraLinksInSettings(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/settings');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="settings-legal-links"]'));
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
     * With the time-lapse switch and the online media's own bucket the policy and the data deletion page name them
     * (LegalTextParts, venue.md §7): its own consent and time limits, the EU, and what account deletion does
     */
    public function testWithTheTimeLapseOnTheLegalTextsNameIt(): void
    {
        self::legalDraftsOn();

        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $browser = self::createClient();
        $text = $browser->request('GET', '/en/privacy-policy')->filter('.terms-of-service')->text();
        $this->assertResponseIsSuccessful();

        foreach (
            [
            'the storage of the photos and time-lapses of online rounds (Cloudflare R2, in the EU), see sections 15 and 22',
            'It keeps the photos and time-lapses of online rounds in a storage restricted to the EU.',
            'sending a time afterwards, asking to solve offline), comes from a person',
            'uploaded straight to our storage at Cloudflare; we make the video from them',
            'The same goes for a solve offline: its pictures, its video, your note and the name you asked with; only an official result stays.',
            'They are uploaded straight to our storage at Cloudflare (section 13)',
            'the switch “Make my time-lapse” on the competition page is off until you turn it on',
            'The only exception is a solve offline',
            'For the time-lapse and a solve offline, your consent (Art. 6(1)(a) GDPR)',
            '7 days after they were taken; for a solve before the round, 7 days after its end; for one after the round, 7 days after you send it',
            'for a solve before the round, 30 days after its end; for one after the round, 30 days after you send it',
            'when you delete your account, we delete their pictures and videos at once',
            ] as $line
        ) {
            self::assertStringContainsString($line, $text);
        }

        self::assertStringNotContainsString('[[', $text);

        $deletion = $browser->request('GET', '/en/data-deletion')->filter('.terms-of-service')->text();
        self::assertStringContainsString('your time-lapses from online competitions', $deletion);
        self::assertStringNotContainsString('[[', $deletion);
    }

    /**
     * An own bucket anywhere else than at R2's EU endpoint: the time-lapse is there, but nothing is said of Cloudflare's
     * storage and the EU (OnlineMediaStores::isDedicatedInCloudflareEu())
     */
    public function testAnOwnBucketOutsideTheEuEndpointIsNeverCalledOne(): void
    {
        self::legalDraftsOn();

        foreach ([...OnlineTimelapseScene::env(), 'ONLINE_MEDIA_PRIMARY_ENDPOINT' => 'https://0123abcd.r2.cloudflarestorage.com'] as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $text = self::createClient()->request('GET', '/en/privacy-policy')->filter('.terms-of-service')->text();
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('uploaded straight to our storage; we make the video from them', $text);
        self::assertStringNotContainsString('Cloudflare R2', $text);
        self::assertStringNotContainsString('storage restricted to the EU', $text);
        self::assertStringNotContainsString('[[', $text);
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
        // The online venue (venue.md §7): live video at Cloudflare, nothing recorded, and no promise that only the
        // organisers can see the puzzle camera
        self::assertStringContainsString('The names come from our own servers; the live video runs through Cloudflare (section 13)', $text);
        self::assertStringContainsString('We do not record the live video and do not have Cloudflare record it', $text);
        // Cloudflare gets numbers only, the names come from our own answer, so a private profile counts at once
        // (venue.md §2.7); what the statistics of the SDK carry is said; the names of the devices are not in them
        // (OnlineRealtimeKitSdkScriptTest)
        self::assertStringContainsString('We do not give your name to Cloudflare. It gets a random number for you', $text);
        self::assertStringContainsString('the quality of the connection, and information about your device and browser', $text);
        self::assertStringContainsString('The names of your cameras, microphones and speakers are not sent to Cloudflare', $text);
        self::assertStringContainsString('the others see the change within about a minute, without you joining again', $text);
        self::assertStringNotContainsString('the name shown in the room', $text);
        self::assertStringContainsString('the video service cannot technically stop a participant from receiving it', $text);
        // The numbers go a week after the event (myspeedpuzzling:prune-live-video-people), and nothing is promised
        // about what only Cloudflare can delete
        self::assertStringContainsString('We delete the record of your number at Cloudflare from seven days after the end of the event on, as soon as nobody is in the video room any more.', $text);
        self::assertStringContainsString('we cannot delete that data, and Cloudflare does not say how long it keeps it', $text);
        // Without the time-lapse switch and the own bucket nothing is said of them (LegalTextPartsTest: every language)
        self::assertStringNotContainsString('time-lapse', $text);
        self::assertStringNotContainsString('in advance', $text);
        self::assertStringNotContainsString('Cloudflare R2', $text);
        self::assertStringContainsString('They are uploaded straight to our storage (section 13)', $text);
        // Accepted ones are kept like official results (2026-12-20), the others go after 90 days
        self::assertStringContainsString('Unofficial results the organisers did not accept, and the photos sent with them', $text);
        self::assertStringContainsString('90 days after the time for sending them in has ended', $text);
        self::assertStringContainsString('Unofficial results the organisers accepted', $text);
        self::assertStringContainsString('Kept with the event, like the official results.', $text);
        self::assertStringContainsString('a time you sent yourself is shown there as “Hidden Puzzler”', $text);
        self::assertStringContainsString('If you take part as a guest, nothing is added to a profile', $text);
        self::assertStringContainsString('While the organiser still keeps the puzzle secret, the result waits on your profile hidden', $text);
        self::assertSame(['msp_2fa_…', 'msp_venue', 'msp_venue_wait', 'msp_unofficial', 'msp_live_player', 'msp_look', 'msp_share_format', 'msp_compare_aside', 'msp_kept_…', '_ga', '_ga_*'], $crawler->filter('.terms-of-service code')->each(static fn (Crawler $code): string => $code->text()));
        // What pages keep in the browser is not all "never sent": offline taps and results go by themselves later
        self::assertStringContainsString('We receive only what you send or use again', $text);
        self::assertStringContainsString('Stopwatch taps and results entered without a connection are sent to us once the connection is back.', $text);
        // Jan, 2026-12-17: the finish photo follows the player's "Show to others"
        self::assertStringContainsString('if “Show to others” is already on for your new photos, everyone who can see the result sees the photo; if not, only you and the others in the result see it there', $text);
        self::assertStringContainsString('The photo an online competition adds to your result follows the same rule (section 22)', $text);
        self::assertStringContainsString('If you delete your account, we delete the messages you wrote at once', $text);
        self::assertStringContainsString('The photos of an entry you added yourself without official results are deleted with your account at once', $text);
        self::assertStringContainsString('joining, check-in, sending a time afterwards), comes from a person', $text);
        self::assertStringContainsString("If you watch the studio on the event's watch page, your browser connects to Cloudflare too", $text);
        self::assertStringContainsString('If an organiser takes somebody out for the rest of the event, we keep with the event who it was', $text);
        self::assertStringNotContainsString('stay on our own servers', $text);
        // Jan's F7 (2026-12-03): the online photos rest on legitimate interest with the right to object; photos taken
        // before the change keep their consent, which can be withdrawn. Sections 21 and 22 are linked by id
        self::assertStringContainsString('for the photos, our legitimate interest, and that of the organisers, in a fair competition and in resolving disputes about times (Art. 6(1)(f) GDPR); you can object to it', $text);
        self::assertStringContainsString('Photos taken before 4 December 2026 were taken with your consent', $text);
        self::assertStringNotContainsString('asks for your consent', $text);
        self::assertCount(1, $crawler->filter('.terms-of-service h2#competitions'));
        self::assertCount(1, $crawler->filter('.terms-of-service h2#online-competitions'));
        $englishSections = $crawler->filter('.terms-of-service h2')->count();
        $englishSubsections = $crawler->filter('.terms-of-service h3')->count();
        $englishItems = $crawler->filter('.terms-of-service li')->count();
        $englishRows = $crawler->filter('.terms-of-service tr')->count();
        $router = $browser->getContainer()->get('router');
        $englishTerms = $browser->request('GET', '/en/terms-of-service');
        self::assertStringContainsString('If you organise an event on MySpeedPuzzling', $englishTerms->filter('.terms-of-service')->text());
        $englishTermsSections = $englishTerms->filter('.terms-of-service h2')->count();

        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $localized = $browser->request('GET', $router->generate('privacy_policy', ['_locale' => $locale]));
            $this->assertResponseIsSuccessful();
            self::assertCount($englishSections, $localized->filter('.terms-of-service h2'), "{$locale}: sections");
            self::assertCount($englishSubsections, $localized->filter('.terms-of-service h3'), "{$locale}: sub-sections");
            self::assertCount($englishItems, $localized->filter('.terms-of-service li'), "{$locale}: items");
            self::assertCount($englishRows, $localized->filter('.terms-of-service tr'), "{$locale}: rows of the retention table");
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

    /**
     * Jan 2026-12-08: the lines for galleries and event photos (docs/features/galleries.md §7) are in the texts in
     * force, in every locale - privacy sections 16, 19, 21 and 23, the Terms, and what stays after a deletion
     *
     * @return iterable<string, array{string, list<string>, list<string>, string}>
     */
    public static function galleryAndEventPhotoLines(): iterable
    {
        yield 'en' => ['en', ['<strong>Event photos:</strong>', '<strong>Galleries</strong>', '“Share my photos”', '“Shared with you”', 'our network provider (Cloudflare)', 'including galleries, photo links and uploading photos to events (Art. 6(1)(b) GDPR)', 'or photos from an event)', 'The photos you uploaded to events\' Community tabs are deleted with your account.', self::updatedOn('en'), 'or “A puzzler” to people who may not see a private profile'], ['remove a photo when a person in it asks you to.', 'until you stop sharing or reset it.'], 'the Official photos you published for an event\'s organisers belong to the event'];
        yield 'cs' => ['cs', ['<strong>Fotky z akce:</strong>', '<strong>Galerie</strong>', '„Sdílet moje fotky“', '„Sdíleno s tebou“', 'náš poskytovatel sítě (Cloudflare)', 'včetně galerií, odkazů na fotky a nahrávání fotek do akcí (čl. 6 odst. 1 písm. b) GDPR)', 'nebo fotky z akce)', self::updatedOn('cs'), 'nebo „Puzzler“ pro ty, kdo nesmí vidět soukromý profil'], ['fotku odstraňte, když vás o to požádá někdo, kdo je na ní.', 'dokud sdílení nezastavíte nebo odkaz neobnovíte.'], 'oficiální fotky, které jste zveřejnili jménem organizátorů akce, patří k akci'];
        yield 'de' => ['de', ['<strong>Fotos der Veranstaltung:</strong>', '<strong>Galerien</strong>', '„Meine Fotos teilen“', '„Mit dir geteilt“', 'unser Netzwerkanbieter (Cloudflare)', 'einschließlich der Galerien, der Fotolinks und des Hochladens von Fotos zu Veranstaltungen (Art. 6 Abs. 1 lit. b DSGVO)', 'oder Fotos von einer Veranstaltung)', self::updatedOn('de'), 'oder „Ein Puzzler“ für alle, die ein privates Profil nicht sehen dürfen'], ['entfernen Sie ein Foto, wenn eine Person darauf Sie darum bittet.', 'bis Sie das Teilen beenden oder den Link erneuern.'], 'die offiziellen Fotos, die Sie für die Veranstalter einer Veranstaltung veröffentlicht haben, gehören zur Veranstaltung'];
        yield 'es' => ['es', ['<strong>Fotos del evento:</strong>', '<strong>galerías</strong>', '«Compartir mis fotos»', '«Compartido contigo»', 'nuestro proveedor de red (Cloudflare)', 'incluidas las galerías, los enlaces de fotos y la subida de fotos a eventos (art. 6.1.b del RGPD)', 'o fotos de un evento)', self::updatedOn('es'), 'o «Un puzzler» a quienes no pueden ver un perfil privado'], ['elimina una foto cuando te lo pida una persona que aparece en ella.', 'hasta que dejes de compartir o renueves el enlace.'], 'las fotos oficiales que publicaste para los organizadores de un evento pertenecen al evento'];
        yield 'fr' => ['fr', ['<strong>Photos de l\'événement :</strong>', '<strong>galeries</strong>', '« Partager mes photos »', '« Partagé avec vous »', 'notre fournisseur réseau (Cloudflare)', 'y compris les galeries, les liens de photos et l\'envoi de photos aux événements (article 6, paragraphe 1, point b) du RGPD)', 'ou des photos d\'un événement)', self::updatedOn('fr'), 'ou « Un puzzleur » pour ceux qui n\'ont pas le droit de voir un profil privé'], ['retirez une photo lorsqu\'une personne qui y figure vous le demande.', 'jusqu\'à ce que vous arrêtiez le partage ou renouveliez le lien.'], 'les photos officielles que vous avez publiées pour les organisateurs d\'un événement appartiennent à l\'événement'];
        yield 'ja' => ['ja', ['<strong>イベントの写真:</strong>', '<strong>ギャラリー</strong>', '「写真を共有」', '「あなたと共有」', 'ネットワークプロバイダー（Cloudflare）', '機能（ギャラリー、写真のリンク、イベントへの写真のアップロードを含む）の提供です（GDPR第6条1項(b)）', '（完成したパズルの写真やイベントの写真など）', self::updatedOn('ja'), '非公開プロフィールを見ることができない人には「パズラー」と表示されます'], ['写真に写っている人から求められた場合は、その写真を削除してください。', '共有を停止するかリンクを再発行するまで'], 'イベントの主催者に代わって公開した公式写真は、イベントに属するため'];
    }

    /**
     * @param list<string> $privacyLines
     * @param list<string> $termsLines
     */
    #[DataProvider('galleryAndEventPhotoLines')]
    public function testTheTextsInForceCarryTheGalleryAndEventPhotoLines(string $locale, array $privacyLines, array $termsLines, string $deletionLine): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();
        $router = $browser->getContainer()->get('router');

        $browser->request('GET', $router->generate('privacy_policy', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($privacyLines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: privacy policy");
        }

        $browser->request('GET', $router->generate('terms_of_service', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($termsLines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: terms");
        }

        $browser->request('GET', $router->generate('data_deletion', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString($deletionLine, html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5), "{$locale}: data deletion");
    }

    /**
     * The audit before the iOS submission (2026-12-13, docs/features/mobile-apps/store/privacy-answers.md): the apps'
     * crash reports, the search log, unknown barcodes, gift vouchers, opened notifications, joining an online
     * competition by its link, collections and copies, Puzzled's public page, our own models - and the copies for them
     * on the data deletion page
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function storeAuditLines(): iterable
    {
        yield 'en' => ['en', ['buy gift vouchers on the website', 'never your account, name or e-mail address', '<strong>Searches:</strong>', '<strong>Unknown barcodes:</strong>', 'when you opened one', '<strong>Joining by the competition\'s link</strong>', 'which does not use the camera and takes no photos', 'Your collections and your copies of puzzles', 'Puzzled, your year in review', 'not sent to any outside artificial intelligence service'], 'deleted after at most 12 months'];
        yield 'cs' => ['cs', ['na webu koupíte dárkové poukazy', 'nikdy váš účet, jméno ani e-mail', '<strong>Hledání:</strong>', '<strong>Neznámé čárové kódy:</strong>', 'kdy jste některou otevřeli', '<strong>Přihlášení přes odkaz soutěže</strong>', 'která nepoužívá kameru a nic nefotí', 'Vaše sbírky a vaše kusy puzzle', 'Puzzled, ohlédnutí za vaším rokem', 'neposíláme žádné cizí službě umělé inteligence'], 'smažeme nejpozději po 12 měsících'];
        yield 'de' => ['de', ['auf der Website Geschenkgutscheine kaufen', 'nie Ihr Konto, Ihren Namen oder Ihre E-Mail-Adresse', '<strong>Suchanfragen:</strong>', '<strong>Unbekannte Barcodes:</strong>', 'wann Sie eine geöffnet haben', '<strong>Der Beitritt über den Link des Wettbewerbs</strong>', 'die keine Kamera verwendet und keine Fotos macht', 'Ihre Sammlungen und Ihre Exemplare', 'Puzzled, Ihren Jahresrückblick', 'an keinen fremden Dienst für künstliche Intelligenz gesendet'], 'nach höchstens 12 Monaten gelöscht'];
        yield 'es' => ['es', ['compras vales regalo en el sitio web', 'nunca tu cuenta, tu nombre ni tu correo electrónico', '<strong>Búsquedas:</strong>', '<strong>Códigos de barras desconocidos:</strong>', 'cuándo abriste alguna', '<strong>Unirse con el enlace de la competición</strong>', 'que no usa la cámara ni toma fotos', 'Tus colecciones y tus ejemplares', 'Puzzled, el resumen de tu año', 'a ningún servicio externo de inteligencia artificial'], 'se borran como máximo a los 12 meses'];
        yield 'fr' => ['fr', ['achetez des bons cadeaux sur le site', 'jamais votre compte, votre nom ni votre adresse e-mail', '<strong>Recherches :</strong>', '<strong>Codes-barres inconnus :</strong>', 'quand vous en avez ouvert une', '<strong>Rejoindre par le lien de la compétition</strong>', 'qui n\'utilise pas l\'appareil photo et ne prend aucune photo', 'Vos collections et vos exemplaires', 'Puzzled, le bilan de votre année', 'à aucun service extérieur d\'intelligence artificielle'], 'supprimées au plus tard après 12 mois'];
        yield 'ja' => ['ja', ['ウェブサイトでギフト券を購入すると', 'アカウント、名前、メールアドレスは含まれず', '<strong>検索：</strong>', '<strong>未登録のバーコード：</strong>', 'あなたが通知を開いた日時', '<strong>大会の参加リンクからの参加</strong>', 'カメラを使わず写真も撮影しないシンプルなタイマー', 'コレクションと手元のパズル', '1年のまとめ「Puzzled」', '外部の人工知能サービスに送ることはありません'], '最長12か月で削除します'];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('storeAuditLines')]
    public function testTheTextsInForceCarryTheStoreAuditLines(string $locale, array $lines, string $deletionLine): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();
        $router = $browser->getContainer()->get('router');
        $browser->request('GET', $router->generate('privacy_policy', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($lines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: privacy policy");
        }

        $browser->request('GET', $router->generate('data_deletion', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString($deletionLine, html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5), "{$locale}: data deletion");
    }

    /**
     * Jan 2026-12-09: the lines for applause, the "faster" notification and the story image
     * (docs/features/home-feed/phase-3-reactions-share.md "Privacy") are in the privacy policy in force, in every locale -
     * applause only: "Want it" goes away (Jan's feedback round), so the section never mentions it
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function reactionLines(): iterable
    {
        yield 'en' => ['en', ['<h3 class="h5">Applause and sharing your results</h3>', 'the result, your account and when you applauded', 'never to a player who has blocked you', 'who follow you can get a notification with your name and time', 'only for your own public results, and only you can share it', 'at most 48 hours'], ['Want it', 'wishlist']];
        yield 'cs' => ['cs', ['<h3 class="h5">Potlesk a sdílení výsledků</h3>', 'výsledek, váš účet a kdy jste tleskali', 'nikdy hráči, který vás zablokoval', 'kteří vás sledují, může dostat upozornění s vaším jménem a časem', 'jen pro vaše vlastní veřejné výsledky a sdílet ho můžete jen vy', 'nejvýše 48 hodin'], ['„Chci“', 'seznam přání']];
        yield 'de' => ['de', ['<h3 class="h5">Applaus und das Teilen Ihrer Ergebnisse</h3>', 'das Ergebnis, Ihr Konto und wann Sie applaudiert haben', 'nie einem Spieler, der Sie blockiert hat', 'die Ihnen folgen, eine Benachrichtigung mit Ihrem Namen und Ihrer Zeit', 'nur für Ihre eigenen öffentlichen Ergebnisse, und nur Sie können es teilen', 'höchstens 48 Stunden'], ['„Will ich“', 'Wunschliste']];
        yield 'es' => ['es', ['<h3 class="h5">Aplausos y compartir tus resultados</h3>', 'el resultado, tu cuenta y cuándo aplaudiste', 'nunca a un jugador que te haya bloqueado', 'que te sigan pueden recibir una notificación con tu nombre y tu tiempo', 'solo para tus propios resultados públicos, y solo tú puedes compartirla', 'como máximo 48 horas'], ['«Lo quiero»', 'lista de deseos']];
        yield 'fr' => ['fr', ['<h3 class="h5">Applaudissements et partage de vos résultats</h3>', 'le résultat, votre compte et le moment où vous avez applaudi', 'jamais à un joueur qui vous a bloqué', 'qui vous suivent peuvent recevoir une notification avec votre nom et votre temps', 'seulement pour vos propres résultats publics, et vous seul pouvez la partager', 'au plus 48 heures'], ['« Je le veux »', 'liste d\'envies']];
        yield 'ja' => ['ja', ['<h3 class="h5">拍手と記録の共有</h3>', '記録、あなたのアカウント、拍手した日時', 'あなたをブロックしたプレイヤーには表示されません', 'フォローしている最大10人にあなたの名前とタイムを含む通知が届くことがあります', 'あなた自身の公開された記録についてだけ作成され、共有できるのはあなただけです', '最長48時間'], ['「ほしい」', 'ほしいものリスト']];
    }

    /**
     * @param list<string> $lines
     * @param list<string> $absent
     */
    #[DataProvider('reactionLines')]
    public function testThePrivacyPolicyInForceCarriesTheReactionLines(string $locale, array $lines, array $absent): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();
        $browser->request('GET', $browser->getContainer()->get('router')->generate('privacy_policy', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($lines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: privacy policy");
        }

        foreach ($absent as $line) {
            self::assertStringNotContainsString($line, $html, "{$locale}: the privacy policy mentions \"Want it\"");
        }
    }

    /**
     * Jan 2026-12-10: the comments lines (docs/features/home-feed/phase-4-comments.md "Privacy policy lines") are in the
     * privacy policy in force, in every locale - and the opt-out promises only what it does: hidden for you, no
     * notifications, others can still comment (never "nobody can comment on your results")
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function commentLines(): iterable
    {
        yield 'en' => ['en', ['<h3 class="h5">Comments on results</h3>', 'its text, the result, your account, when you wrote it and when you last edited it', 'otherwise it shows as “Hidden Puzzler”', 'your comments are never shown to a player who has blocked you', 'edit a comment for 15 minutes', 'The result\'s owner can delete any comment on their result', 'can report it', 'We keep its text for 30 days', 'Others can still comment on your results', 'They are deleted at once with your account or with the result.', self::updatedOn('en')], ['nobody can comment', 'Comments are turned off']];
        yield 'cs' => ['cs', ['<h3 class="h5">Komentáře k výsledkům</h3>', 'jeho text, výsledek, váš účet, kdy jste ho napsali a kdy jste ho naposledy upravili', 'jinak se zobrazí jako „Utajený Puzzler“', 'vaše komentáře se nikdy nezobrazí hráči, který vás zablokoval', 'do 15 minut od napsání upravit', 'Majitel výsledku může smazat jakýkoli komentář u svého výsledku', 'ho mohou nahlásit', 'Jeho text si ponecháme 30 dní', 'Ostatní mohou vaše výsledky komentovat dál', 'Se smazáním vašeho účtu nebo výsledku se hned smažou.', self::updatedOn('cs')], ['nikdo nebude moct komentovat']];
        yield 'de' => ['de', ['<h3 class="h5">Kommentare zu Ergebnissen</h3>', 'seinen Text, das Ergebnis, Ihr Konto, wann Sie ihn geschrieben und wann Sie ihn zuletzt bearbeitet haben', 'sonst erscheint er als „Versteckter Puzzler“', 'Ihre Kommentare werden nie einem Spieler gezeigt, der Sie blockiert hat', '15 Minuten lang nach dem Schreiben bearbeiten', 'kann jeden Kommentar zu seinem Ergebnis löschen', 'können ihn melden', 'Seinen Text bewahren wir 30 Tage auf', 'Andere können Ihre Ergebnisse weiterhin kommentieren', 'Sie werden mit Ihrem Konto oder mit dem Ergebnis sofort gelöscht.', self::updatedOn('de')], ['niemand kann Ihre Ergebnisse kommentieren']];
        yield 'es' => ['es', ['<h3 class="h5">Comentarios en los resultados</h3>', 'su texto, el resultado, tu cuenta, cuándo lo escribiste y cuándo lo editaste por última vez', 'aparece como «Puzzlero Oculto»', 'tus comentarios nunca se muestran a un jugador que te haya bloqueado', 'editar un comentario durante 15 minutos', 'puede eliminar cualquier comentario en su resultado', 'pueden reportarlo', 'Guardamos su texto 30 días', 'Los demás pueden seguir comentando tus resultados', 'Se eliminan al momento con tu cuenta o con el resultado.', self::updatedOn('es')], ['nadie podrá comentar']];
        yield 'fr' => ['fr', ['<h3 class="h5">Commentaires sur les résultats</h3>', 'son texte, le résultat, votre compte, le moment où vous l\'avez écrit et celui de sa dernière modification', 'sinon il apparaît comme « Puzzleur masqué »', 'vos commentaires ne sont jamais montrés à un joueur qui vous a bloqué', 'modifier un commentaire pendant 15 minutes', 'peut supprimer n\'importe quel commentaire sur son résultat', 'peuvent le signaler', 'Nous gardons son texte 30 jours', 'Les autres peuvent toujours commenter vos résultats', 'Ils sont supprimés immédiatement avec votre compte ou avec le résultat.', self::updatedOn('fr')], ['personne ne peut commenter']];
        yield 'ja' => ['ja', ['<h3 class="h5">記録へのコメント</h3>', '本文、記録、あなたのアカウント、書いた日時、最後に編集した日時', 'それ以外は「秘密のパズラー」と表示されます', 'あなたのコメントは、あなたをブロックしたプレイヤーには表示されません', 'コメントは書いてから15分間編集でき', '記録の持ち主は自分の記録へのどのコメントも削除でき', 'そのコメントを報告できます', '30日間保管し', '他の人は引き続きあなたの記録にコメントできます', 'アカウントまたは記録の削除とともにすぐに削除されます', self::updatedOn('ja')], ['誰もあなたの結果にコメントできなく']];
    }

    /**
     * @param list<string> $lines
     * @param list<string> $absent
     */
    #[DataProvider('commentLines')]
    public function testThePrivacyPolicyInForceCarriesTheCommentLines(string $locale, array $lines, array $absent): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();
        $browser->request('GET', $browser->getContainer()->get('router')->generate('privacy_policy', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($lines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: privacy policy");
        }

        foreach ($absent as $line) {
            self::assertStringNotContainsString($line, $html, "{$locale}: the privacy policy promises the opt-out closes one's results");
        }
    }

    /**
     * The Q&A section (Jan 2026-12-11: the privacy policy goes live before Q&A is revealed, and people without an
     * account may read tips and answers) and the applause lines made true again (guests see who applauded).
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function questionLines(): iterable
    {
        yield 'en' => ['en', ['<h3 class="h5">Questions and tips about puzzles</h3>', 'at most two questions a week', 'without any names or profile pictures', 'private profiles are not shown to them at all', 'search engines can index them', 'up to a minute from a cache', 'also people without an account – sees how many times it was applauded and who applauded']];
        yield 'cs' => ['cs', ['<h3 class="h5">Otázky a tipy k puzzle</h3>', 'nejvýš dvě otázky týdně', 'bez jmen a profilových obrázků', 'soukromých profilů se jim nezobrazí vůbec', 'mohou indexovat vyhledávače', 'ještě nejvýš minutu', 'i lidé bez účtu –, vidí, kolikrát se mu tleskalo a kdo tleskal']];
        yield 'de' => ['de', ['<h3 class="h5">Fragen und Tipps zu Puzzles</h3>', 'höchstens zwei Fragen pro Woche', 'ohne Namen und Profilbilder', 'privater Profile werden ihnen gar nicht gezeigt', 'Suchmaschinen können sie also indexieren', 'bis zu einer Minute', 'auch Personen ohne Konto –, sieht, wie oft ihm applaudiert wurde und wer applaudiert hat']];
        yield 'es' => ['es', ['<h3 class="h5">Preguntas y consejos sobre puzzles</h3>', 'como máximo dos preguntas por semana', 'sin nombres ni fotos de perfil', 'perfiles privados no se les muestran en absoluto', 'los buscadores pueden indexarlas', 'hasta un minuto', 'también las personas sin cuenta – ve cuántas veces se ha aplaudido y quién aplaudió']];
        yield 'fr' => ['fr', ['<h3 class="h5">Questions et astuces sur les puzzles</h3>', 'au plus deux questions par semaine', 'sans noms ni photos de profil', 'profils privés ne leur sont pas montrées du tout', 'les moteurs de recherche peuvent donc les indexer', 'jusqu\'à une minute', 'y compris sans compte – voit combien de fois il a été applaudi et qui a applaudi']];
        yield 'ja' => ['ja', ['<h3 class="h5">パズルについての質問とヒント</h3>', '週に2件まで', '名前やプロフィール画像は表示されず', '非公開プロフィールの質問、回答、ヒントは一切表示されません', '検索エンジンにインデックスされる', '最長1分間', 'アカウントのない人も含め、その記録への拍手の数と誰が拍手したかを見られます']];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('questionLines')]
    public function testThePrivacyPolicyInForceCarriesTheQuestionLines(string $locale, array $lines): void
    {
        self::legalDraftsOn();
        $browser = self::createClient();
        $browser->request('GET', $browser->getContainer()->get('router')->generate('privacy_policy', ['_locale' => $locale]));
        $this->assertResponseIsSuccessful();
        $html = html_entity_decode((string) $browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5);

        foreach ($lines as $line) {
            self::assertStringContainsString($line, $html, "{$locale}: privacy policy");
        }
    }
}
