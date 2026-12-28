<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\PageAppearance;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\AppearanceSetting;
use SpeedPuzzling\Web\Value\PageLook;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookup;

/**
 * The five steps of the look (docs/features/dark-mode.md), each where it decides, and who is told
 */
final class PageAppearanceTest extends KernelTestCase
{
    private const string BROWSER = 'Mozilla/5.0 (Macintosh)';

    private const string APP_BEFORE = 'MySpeedPuzzling iOS/1.3.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button share]';

    private const string APP = 'MySpeedPuzzling iOS/1.4.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button appearance share]';

    // On the web the choice decides; without one, or with a word nobody knows, the device
    #[TestWith([self::BROWSER, 'homepage', null, PageLook::Automatic])]
    #[TestWith([self::BROWSER, 'homepage', 'auto', PageLook::Automatic])]
    #[TestWith([self::BROWSER, 'homepage', 'light', PageLook::Light])]
    #[TestWith([self::BROWSER, 'homepage', 'dark', PageLook::Dark])]
    #[TestWith([self::BROWSER, 'homepage', 'Dark; x', PageLook::Automatic])]
    // A page not found has no route
    #[TestWith([self::BROWSER, null, 'dark', PageLook::Dark])]
    // Pages that never turn
    #[TestWith([self::BROWSER, 'online_control_room', 'dark', PageLook::Light])]
    #[TestWith([self::BROWSER, 'admin_dashboard', 'dark', PageLook::Light])]
    #[TestWith([self::APP, 'online_control_room', null, PageLook::Light])]
    // In the apps the shell turns the page, whatever was chosen - in an app that can
    #[TestWith([self::APP, 'homepage', 'light', PageLook::Automatic])]
    // Light with the site's own links, until the events of February 2027 are over
    #[TestWith([self::BROWSER, 'results_desk', 'dark', PageLook::Light])]
    #[TestWith([self::BROWSER, 'participants_sheet', 'dark', PageLook::Light])]
    #[TestWith([self::APP, 'homepage', 'dark', PageLook::Automatic])]
    #[TestWith([self::APP_BEFORE, 'homepage', 'dark', PageLook::Light])]
    public function testTheLook(string $userAgent, null|string $route, null|string $cookie, PageLook $look): void
    {
        self::assertSame($look, $this->appearance('everybody', $userAgent, $route, $cookie)->look());
    }

    #[TestWith(['nobody', true, false])]
    #[TestWith(['admins', false, false])]
    #[TestWith(['admins', true, true])]
    #[TestWith(['everybody', false, true])]
    // A typing mistake in the setting closes it
    #[TestWith(['everyone', true, false])]
    #[TestWith(['', true, false])]
    public function testForWhomItIsOpen(string $darkMode, bool $admin, bool $offered): void
    {
        $appearance = $this->appearance($darkMode, cookie: 'dark', admin: $admin);

        self::assertSame($offered, $appearance->isOffered());
        self::assertSame($offered ? PageLook::Dark : PageLook::Light, $appearance->look());
    }

    public function testClosedAsksNobodyAndNothing(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('isGranted');
        $sheets = $this->createMock(EntrypointLookup::class);
        $sheets->expects(self::never())->method('entryExists');

        self::assertSame(PageLook::Light, $this->appearance('nobody', cookie: 'dark', security: $security, sheets: $sheets)->look());
    }

    public function testNothingTurnsWhileTheBuildHasNoDarkSheet(): void
    {
        $sheets = self::createStub(EntrypointLookup::class);
        $sheets->method('entryExists')->willReturn(false);
        $appearance = $this->appearance('everybody', self::APP, sheets: $sheets);

        self::assertSame(PageLook::Light, $appearance->look());
        self::assertFalse($appearance->isToldToShell());
    }

    #[TestWith([self::BROWSER, 'homepage', 'everybody', false])]
    #[TestWith([self::APP_BEFORE, 'homepage', 'everybody', false])]
    #[TestWith([self::APP, 'homepage', 'nobody', false])]
    #[TestWith([self::APP, 'homepage', 'everybody', true])]
    // It stays light itself, but the shell keeps the choice for the next page
    #[TestWith([self::APP, 'admin_dashboard', 'everybody', true])]
    public function testWhichPagesTellTheShell(string $userAgent, string $route, string $darkMode, bool $told): void
    {
        self::assertSame($told, $this->appearance($darkMode, $userAgent, $route)->isToldToShell());
    }

    /**
     * The error page is drawn for a request of its own, without the route
     */
    public function testAnErrorOfAnOnlineEventPageStaysLight(): void
    {
        $requestStack = $this->requestStack(self::BROWSER, 'online_control_room', 'dark');
        $requestStack->push(Request::create('/'));
        $appearance = $this->appearance('everybody', requestStack: $requestStack);

        self::assertTrue($appearance->neverTurns());
        self::assertSame(AppearanceSetting::Dark, $appearance->setting());
    }

    private function appearance(
        string $darkMode,
        string $userAgent = self::BROWSER,
        null|string $route = 'homepage',
        null|string $cookie = null,
        bool $admin = false,
        null|Security $security = null,
        null|EntrypointLookup $sheets = null,
        null|RequestStack $requestStack = null,
    ): PageAppearance {
        $requestStack ??= $this->requestStack($userAgent, $route, $cookie);

        if ($security === null) {
            $security = self::createStub(Security::class);
            $security->method('isGranted')->willReturn($admin);
        }

        if ($sheets === null) {
            $sheets = self::createStub(EntrypointLookup::class);
            $sheets->method('entryExists')->willReturn(true);
        }

        return new PageAppearance(
            $requestStack,
            self::getContainer()->get(OnlineEventPages::class),
            new PlatformDetector($requestStack, self::getContainer()->get(StoreBillingSettings::class)),
            $security,
            $sheets,
            $darkMode,
        );
    }

    private function requestStack(string $userAgent, null|string $route, null|string $cookie): RequestStack
    {
        $request = Request::create('/', cookies: $cookie === null ? [] : ['msp_look' => $cookie]);
        $request->headers->set('User-Agent', $userAgent);

        if ($route !== null) {
            $request->attributes->set('_route', $route . '.en');
            $request->attributes->set('_canonical_route', $route);
        }

        $requestStack = new RequestStack();
        $requestStack->push($request);

        return $requestStack;
    }
}
