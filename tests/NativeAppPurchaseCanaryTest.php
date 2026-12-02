<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use SpeedPuzzling\Web\Attribute\NotInNativeApp;
use SpeedPuzzling\Web\EventSubscriber\NativeAppPurchaseGuardSubscriber;
use SpeedPuzzling\Web\EventSubscriber\ReferralCookieSubscriber;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * No purchase in the native apps (docs/features/mobile-apps/README.md D5 - App Store 3.1.1 / 3.1.3, Play payments
 * policy): every route that sells, unlocks or rewards membership answers 404 to both apps' user agents, whoever asks,
 * and the pages the apps do show carry no price, plan, checkout, voucher, free trial or referral, and no link to any
 * of those. Each negative check has a web control, so a refusal that would come anyway (sign-in redirect, CSRF)
 * cannot pass for the guard.
 *
 * Hard to forget a new route: testEveryRouteThatSellsMembershipIsGuarded finds controllers by what they use (Stripe,
 * vouchers, free trial, referrals, membership management) and fails unless each one carries #[NotInNativeApp] or is
 * exempted below with its reason; testEveryGuardedRouteIsRequested fails when a guarded route is missing from
 * GUARDED_REQUESTS. Templates: testEveryTemplateLinkingToAPurchaseGatesIt.
 */
final class NativeAppPurchaseCanaryTest extends WebTestCase
{
    use ClonesSolvingTimes;
    use FreeTrialConditions;
    use OverridesFeatureFlagEnv;

    /** The real shells: Hotwire Native's own tokens, with and without our MySpeedPuzzling prefix */
    public const array APP_USER_AGENTS = [
        'iOS' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS; Hotwire Native iOS; Turbo Native iOS; bridge-components: []',
        'Android' => 'Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
    ];

    public const array MORE_APP_USER_AGENTS = [
        'iOS without our prefix' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; Turbo Native iOS; bridge-components: []',
        'Android with our prefix' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
        'prototype iOS' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS; Turbo Native iOS',
    ];

    private const string WEB_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    /**
     * Every #[NotInNativeApp] route with the methods it answers (route name => [method, parameters]).
     */
    private const array GUARDED_REQUESTS = [
        'buy_membership' => [['GET', []], ['GET', ['period' => 'yearly']]],
        'stripe_checkout_success' => [['GET', ['sessionId' => 'cs_test_canary']]],
        'billing_portal' => [['GET', []]],
        'membership_switch_plan' => [['POST', []]],
        'membership_keep_plan' => [['POST', []]],
        'membership_plan_switched' => [['GET', []]],
        'claim_voucher' => [['GET', []], ['POST', []]],
        'start_free_trial' => [['POST', []]],
        'free_trial_started' => [['GET', []]],
        'affiliate_dashboard' => [['GET', []], ['POST', []]],
    ];

    /**
     * Requests that would reach Stripe for a signed-in web visitor - their web control runs as a guest only.
     */
    private const array STRIPE_ON_THE_WEB = ['buy_membership', 'stripe_checkout_success', 'membership_switch_plan', 'membership_keep_plan'];

    /**
     * A controller using any of these (its `use` statements) sells, unlocks or rewards membership.
     */
    private const array PURCHASE_DEPENDENCIES = [
        'Stripe\\',
        'MembershipManagement',
        'MembershipPlanSwitching',
        'UpdateMembershipSubscription',
        'BillingPeriod',
        'Voucher',
        'FreeTrial',
        'Referral',
        'Affiliate',
    ];

    /**
     * Controllers using purchase services that stay reachable in the apps, and why.
     */
    private const array EXEMPT_CONTROLLERS = [
        'SpeedPuzzling\\Web\\Controller\\MembershipController' => 'renders membership/native.html.twig in the apps - status only (testTheMembershipPage…)',
        'SpeedPuzzling\\Web\\Controller\\PlayerProfileController' => 'shows the referral supporters section on the web only (testAProfileShowsNoReferral…)',
        'SpeedPuzzling\\Web\\Controller\\StripeWebhookController' => 'called by Stripe, server to server - never by an app',
        'SpeedPuzzling\\Web\\Controller\\VoucherImageController' => 'the picture of a voucher for e-mails and sharing - redeems nothing',
    ];

    /**
     * Templates that link to a purchase page without an is_web() gate of their own, and why that is safe.
     */
    private const array WEB_ONLY_TEMPLATES = [
        'membership.html.twig' => 'MembershipController renders membership/native.html.twig in the apps',
        'membership/_subscription_plans.html.twig' => 'included by membership.html.twig only',
        'membership/_free_trial_offer.html.twig' => 'included by membership.html.twig only',
        'membership/_plan_switch.html.twig' => 'included by membership.html.twig only',
        'membership/_free_trial_start_form.html.twig' => 'every include sits behind is_web() (membership page, members modal, Insights lock, offer modal)',
        '_footer.html.twig' => 'base.html.twig renders the footer under is_web() only',
        'native/_menu_items.html.twig' => 'the apps\' menu links a member (only) to their status page, membership/native.html.twig',
        'native/more.html.twig' => 'the apps\' More page links a member (only) to their status page, membership/native.html.twig (NativeMorePageTest)',
        'claim_voucher.html.twig' => 'rendered by a #[NotInNativeApp] controller',
        'affiliate_dashboard.html.twig' => 'rendered by a #[NotInNativeApp] controller',
        'free_trial_started.html.twig' => 'rendered by a #[NotInNativeApp] controller',
        'modals/announcements/_free_trial_offer.html.twig' => 'ResolveAnnouncementModal never picks a modal in the apps',
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheDetectorKnowsEveryShell(): void
    {
        foreach (self::APP_USER_AGENTS + self::MORE_APP_USER_AGENTS as $name => $userAgent) {
            $expected = str_contains($name, 'iOS') ? Platform::Ios : Platform::Android;
            self::assertSame($expected, PlatformDetector::fromUserAgent($userAgent), $name);
        }

        self::assertSame(Platform::Web, PlatformDetector::fromUserAgent(self::WEB_USER_AGENT));
        self::assertSame(Platform::Web, PlatformDetector::fromUserAgent(''));
    }

    /**
     * @return iterable<string, array{string, null|string}>
     */
    public static function appsAndViewers(): iterable
    {
        foreach (self::APP_USER_AGENTS as $app => $userAgent) {
            yield "{$app}, guest" => [$userAgent, null];
            yield "{$app}, player without membership" => [$userAgent, PlayerFixture::PLAYER_REGULAR];
            yield "{$app}, member" => [$userAgent, PlayerFixture::PLAYER_WITH_STRIPE];
        }
    }

    #[DataProvider('appsAndViewers')]
    public function testEveryPurchaseRouteAnswers404InTheApps(string $userAgent, null|string $viewer): void
    {
        $browser = $this->browser($viewer);

        foreach ($this->guardedRequests($browser) as [$method, $url]) {
            $browser->request($method, $url, server: ['HTTP_USER_AGENT' => $userAgent]);
            $response = $browser->getResponse();

            self::assertSame(404, $response->getStatusCode(), "{$method} {$url}");
            self::assertNull($response->headers->get('Location'), "{$method} {$url}");
        }
    }

    /**
     * Control: on the web the same requests are answered (a page, a redirect, a refusal) - never with a 404.
     */
    public function testTheSameRoutesAreThereOnTheWeb(): void
    {
        $guest = $this->browser(null);

        foreach ($this->guardedRequests($guest) as [$method, $url]) {
            $guest->request($method, $url, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
            self::assertNotSame(404, $guest->getResponse()->getStatusCode(), "guest: {$method} {$url}");
        }

        $player = $guest;
        TestingLogin::asPlayer($player, PlayerFixture::PLAYER_REGULAR);

        foreach ($this->guardedRequests($player, except: self::STRIPE_ON_THE_WEB) as [$method, $url]) {
            $player->request($method, $url, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
            self::assertNotSame(404, $player->getResponse()->getStatusCode(), "player: {$method} {$url}");
        }
    }

    public function testEveryGuardedRouteIsRequested(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);

        $guarded = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $controller = $route->getDefault('_controller');

            if (!is_string($controller) || !class_exists($controller)) {
                continue;
            }

            if ((new ReflectionClass($controller))->getAttributes(NotInNativeApp::class) !== []) {
                $canonical = $route->getDefault('_canonical_route');
                $guarded[is_string($canonical) ? $canonical : $name] = true;
            }
        }

        $guarded = array_keys($guarded);
        sort($guarded);
        $requested = array_keys(self::GUARDED_REQUESTS);
        sort($requested);

        self::assertSame($requested, $guarded, 'GUARDED_REQUESTS must list exactly the #[NotInNativeApp] routes');
    }

    public function testEveryRouteThatSellsMembershipIsGuarded(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);

        $unguarded = [];

        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $controller = $route->getDefault('_controller');

            if (!is_string($controller)) {
                continue;
            }

            $class = explode('::', $controller)[0];

            if (!class_exists($class) || !str_starts_with($class, 'SpeedPuzzling\\Web\\Controller\\')) {
                continue;
            }

            // The admin pages are not reachable for a player, in the apps or anywhere else
            if (str_starts_with($class, 'SpeedPuzzling\\Web\\Controller\\Admin\\') || isset(self::EXEMPT_CONTROLLERS[$class])) {
                continue;
            }

            if (!$this->usesPurchaseDependency($class)) {
                continue;
            }

            if ((new ReflectionClass($class))->getAttributes(NotInNativeApp::class) === []) {
                $unguarded[$class] = $name;
            }
        }

        self::assertSame([], $unguarded, 'These controllers sell, unlock or reward membership: add #[NotInNativeApp] (or an exemption with its reason)');
    }

    public function testEveryLiveComponentThatSellsMembershipIsGuarded(): void
    {
        $unguarded = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../src/Component')->name('*.php') as $file) {
            $class = 'SpeedPuzzling\\Web\\Component\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (!class_exists($class) || !$this->usesPurchaseDependency($class)) {
                continue;
            }

            if (!in_array((new ReflectionClass($class))->getShortName(), NativeAppPurchaseGuardSubscriber::GUARDED_LIVE_COMPONENTS, true)) {
                $unguarded[] = $class;
            }
        }

        self::assertSame([], $unguarded, 'Add them to NativeAppPurchaseGuardSubscriber::GUARDED_LIVE_COMPONENTS');
    }

    public function testTheReferralCodeComponentIsRefusedInTheApps(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/_components/ReferralCodeInput', server: ['HTTP_USER_AGENT' => self::APP_USER_AGENTS['iOS']]);
        self::assertSame(404, $browser->getResponse()->getStatusCode());

        $browser->request('GET', '/en/_components/ReferralCodeInput', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertNotSame(404, $browser->getResponse()->getStatusCode(), 'control: the web reaches the component');
    }

    public function testAReferralLinkOpenedInTheAppsIsIgnored(): void
    {
        // PLAYER_REGULAR (code player1) is in the referral program (AffiliateFixture)
        $browser = $this->browser(null);

        $browser->request('GET', '/en/faq?ref=player1', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertResponseRedirects('/en/faq', null, 'control: the web takes the referral');
        self::assertNotNull($browser->getResponse()->headers->getCookies()[0] ?? null);

        foreach (self::APP_USER_AGENTS as $app => $userAgent) {
            $browser->request('GET', '/en/faq?ref=player1', server: ['HTTP_USER_AGENT' => $userAgent]);

            self::assertResponseIsSuccessful($app);
            foreach ($browser->getResponse()->headers->getCookies() as $cookie) {
                self::assertNotSame(ReferralCookieSubscriber::COOKIE_NAME, $cookie->getName(), $app);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function apps(): iterable
    {
        foreach (self::APP_USER_AGENTS as $app => $userAgent) {
            yield $app => [$userAgent];
        }
    }

    #[DataProvider('apps')]
    public function testTheMembershipPageShowsNoOfferToANonMember(string $userAgent): void
    {
        // Old enough for the free trial - the web shows its button and the plans
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 30);

        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertResponseIsSuccessful();
        $web = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('/en/buy-membership', $web, 'control: the web offers the plans');
        self::assertStringContainsString('/en/membership/start-free-trial', $web, 'control: and the free trial');

        $crawler = $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="native-membership"]'));
        // The page itself (its language switcher links it in every locale)
        $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: true);
    }

    #[DataProvider('apps')]
    public function testTheMembershipPageShowsAMemberTheirStatusOnly(string $userAgent): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertStringContainsString('/en/memberstip/billing-portal', (string) $browser->getResponse()->getContent(), 'control: the web offers the billing portal');

        $crawler = $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="native-membership"] .membership-status-icon--ok'));
        $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: true);
    }

    #[DataProvider('apps')]
    public function testTheMembersOnlyModalAndTheMenusOfferNothing(string $userAgent): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 30);

        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertGreaterThan(0, $crawler->filter('#membersExclusiveModal a[href="/en/membership"], #membersExclusiveModal form[action="/en/membership/start-free-trial"]')->count(), 'control: the web modal offers membership');
        self::assertCount(1, $crawler->filter('a[href="/en/referral-program"]'), 'control: the web menu has the referral program');

        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#membersExclusiveModal'), 'the modal still says what is for members');
        self::assertCount(1, $crawler->filter('header'), 'the apps get the web header until they have native chrome');
        self::assertCount(0, $crawler->filter('footer.site-footer'), 'but no footer');
        $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: false);
    }

    #[DataProvider('apps')]
    public function testTeasersOfMembersOnlyFeaturesOfferNothing(string $userAgent): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 30);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $pages = [
            $router->generate('badges_overview', ['_locale' => 'en']),
            $router->generate('player_achievements', ['_locale' => 'en', 'playerId' => PlayerFixture::PLAYER_REGULAR]),
            $router->generate('getting_started', ['_locale' => 'en']),
            $router->generate('player_profile', ['_locale' => 'en', 'playerId' => PlayerFixture::PLAYER_WITH_STRIPE]),
        ];

        foreach ($pages as $page) {
            $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
            self::assertResponseIsSuccessful($page);
            self::assertStringContainsString('href="/en/membership"', (string) $browser->getResponse()->getContent(), "control: the web links membership on {$page}");

            $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful($page);
            $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: false);
        }
    }

    #[DataProvider('apps')]
    public function testAProfileShowsNoReferralInTheApps(string $userAgent): void
    {
        // PLAYER_REGULAR is in the referral program: the own profile shows the supporters and the share link on the web
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $profile = $browser->getContainer()->get(RouterInterface::class)->generate('player_profile', ['_locale' => 'en', 'playerId' => PlayerFixture::PLAYER_REGULAR]);

        $browser->request('GET', $profile, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertStringContainsString('?ref=player1', (string) $browser->getResponse()->getContent(), 'control: the web shows the share link');

        $browser->request('GET', $profile, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: false);
    }

    #[DataProvider('apps')]
    public function testTheInsightsLocksOfferNothing(string $userAgent): void
    {
        $this->overrideFeatureFlagEnv('INSIGHTS_PUBLIC', true);
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR, registeredDaysAgo: 30);
        $this->growResults($browser, PlayerFixture::PLAYER_REGULAR, 40);

        $crawler = $browser->request('GET', '/en/insights', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.ins-lock form[action="/en/membership/start-free-trial"], .ins-lock a[href="/en/membership"]')->count(), 'control: the web locks offer membership');

        $crawler = $browser->request('GET', '/en/insights', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.ins-lock')->count(), 'the locks are still there');
        $this->assertNoPurchaseMarkup($browser, (string) $browser->getResponse()->getContent(), allowMembershipLink: false);
    }

    public function testEveryTemplateLinkingToAPurchaseGatesIt(): void
    {
        $pattern = '/path\(\'(membership|buy_membership|billing_portal|claim_voucher|start_free_trial|affiliate_dashboard|membership_switch_plan|membership_keep_plan)\'|_free_trial_start_form|<twig:ReferralCodeInput/';
        $ungated = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../templates')->name('*.twig')->notPath('emails') as $file) {
            $template = str_replace('\\', '/', $file->getRelativePathname());
            $source = $file->getContents();

            if (preg_match($pattern, $source) !== 1 || isset(self::WEB_ONLY_TEMPLATES[$template])) {
                continue;
            }

            if (!str_contains($source, 'is_web()')) {
                $ungated[] = $template;
            }
        }

        self::assertSame([], $ungated, 'These templates link to membership, a purchase or a referral without an is_web() gate (or a WEB_ONLY_TEMPLATES reason)');
    }

    private function assertNoPurchaseMarkup(KernelBrowser $browser, string $html, bool $allowMembershipLink): void
    {
        $router = $browser->getContainer()->get(RouterInterface::class);
        $translator = $browser->getContainer()->get(TranslatorInterface::class);

        $forbiddenPaths = [];

        foreach ($this->guardedRequests($browser, allLocales: true) as [, $url]) {
            $forbiddenPaths[] = explode('?', $url)[0];
        }

        if (!$allowMembershipLink) {
            foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
                $forbiddenPaths[] = $router->generate('membership', ['_locale' => $locale]);
            }
        }

        foreach (array_unique($forbiddenPaths) as $path) {
            foreach ([$path, implode('/', array_map(rawurlencode(...), explode('/', $path)))] as $variant) {
                self::assertStringNotContainsString('href="' . $variant . '"', $html, "a link to {$path}");
                self::assertStringNotContainsString('action="' . $variant . '"', $html, "a form to {$path}");
            }
        }

        foreach (
            [
            'stripe.com',
            'data-controller="membership-plan"',
            'membership_plan',
            'membership-referral',
            '?ref=',
            $translator->trans('membership.plans.secure_stripe', [], null, 'en'),
            $translator->trans('membership.have_voucher_code', [], null, 'en'),
            $translator->trans('membership.redeem_voucher', [], null, 'en'),
            $translator->trans('membership.choose_your_subscription', [], null, 'en'),
            $translator->trans('membership.modal.cta', [], null, 'en'),
            $translator->trans('badges.catalogue.become_member', [], null, 'en'),
            $translator->trans('collections.membership_required.unlock_link', [], null, 'en'),
            $translator->trans('free_trial.modal.button', ['%days%' => 10], null, 'en'),
            $translator->trans('menu.referral_program', [], null, 'en'),
            $translator->trans('referral.know_someone', [], null, 'en'),
            // Prices (6 EUR / 60 EUR a year, 150 / 1 500 CZK)
            $translator->trans('membership.price_per_month', ['%price%' => '6.00'], null, 'en'),
            $translator->trans('membership.price_per_year', ['%price%' => '60.00'], null, 'en'),
            ] as $marker
        ) {
            self::assertStringNotContainsString($marker, $html);
        }

        self::assertDoesNotMatchRegularExpression('/free.trial/i', strip_tags($html), 'no free trial offer');
    }

    /**
     * @param list<string> $except
     * @return list<array{string, string}> [method, url]
     */
    private function guardedRequests(KernelBrowser $browser, array $except = [], bool $allLocales = false): array
    {
        $router = $browser->getContainer()->get(RouterInterface::class);
        $requests = [];

        foreach (self::GUARDED_REQUESTS as $route => $calls) {
            if (in_array($route, $except, true)) {
                continue;
            }

            foreach ($calls as [$method, $parameters]) {
                foreach ($allLocales ? ['cs', 'de', 'en', 'es', 'fr', 'ja'] : ['en'] as $locale) {
                    $requests[] = [$method, $router->generate($route, ['_locale' => $locale] + $parameters)];
                }
            }
        }

        return $requests;
    }

    private function browser(null|string $playerId, null|int $registeredDaysAgo = null): KernelBrowser
    {
        $browser = self::createClient();

        if ($playerId !== null) {
            if ($registeredDaysAgo !== null) {
                $this->registeredDaysAgo($browser->getContainer()->get(Connection::class), $playerId, $registeredDaysAgo);
            }

            TestingLogin::asPlayer($browser, $playerId);
        }

        return $browser;
    }

    /**
     * Enough solo results for Insights to show its sections - and with them the locks (InsightsControllerTest)
     */
    private function growResults(KernelBrowser $browser, string $playerId, int $count): void
    {
        $connection = $browser->getContainer()->get(Connection::class);

        /** @var list<string> $times */
        $times = $connection->fetchFirstColumn(
            "SELECT id::text FROM puzzle_solving_time WHERE player_id = :player AND puzzling_type = 'solo' AND seconds_to_solve > 0 ORDER BY id",
            ['player' => $playerId],
        );
        self::assertNotEmpty($times);

        for ($i = 0; $i < $count; $i++) {
            $this->cloneSolvingTime($times[$i % count($times)], [
                'days_ago' => ($i * 7) % 360 + 1,
                'first_attempt' => $i % 2 === 0,
                'seconds_to_solve' => 1800 + ($i * 137) % 1500,
            ]);
        }

        $connection->executeStatement(
            "UPDATE puzzle_statistics SET median_time_solo = 2400, solved_times_solo_count = GREATEST(solved_times_solo_count, 10)
             WHERE puzzle_id IN (SELECT puzzle_id FROM puzzle_solving_time WHERE player_id = :player)",
            ['player' => $playerId],
        );
    }

    /**
     * @param class-string $class
     */
    private function usesPurchaseDependency(string $class): bool
    {
        $file = (new ReflectionClass($class))->getFileName();
        self::assertIsString($file);

        preg_match_all('/^use ([^;]+);/m', (string) file_get_contents($file), $matches);

        foreach ($matches[1] as $import) {
            foreach (self::PURCHASE_DEPENDENCIES as $dependency) {
                if (str_contains($import, $dependency)) {
                    return true;
                }
            }
        }

        return false;
    }
}
