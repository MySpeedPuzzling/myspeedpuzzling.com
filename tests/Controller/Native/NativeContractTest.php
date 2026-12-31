<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Tests\ConfiguresSocialLoginProviders;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The native contract (V1-PLAN.md §5.3, docs/features/mobile-apps/native-chrome.md "Contract"): what an installed app
 * relies on and keeps relying on for years. A breaking change gets a new name, never a changed meaning - so this test
 * fails when a pinned tab URL, path-configuration property, bridge component, user-agent marker or callback disappears.
 * It checks that each pinned item still exists, never that nothing else exists: other work adds components beside these.
 */
final class NativeContractTest extends WebTestCase
{
    use ConfiguresSocialLoginProviders;

    private const string ROOT = __DIR__ . '/../../..';

    /** The tab start URLs compiled into the shells (ios Tabs.swift, android MainTabs.kt) */
    public const array TABS = ['home', 'puzzles', 'add', 'community', 'profile'];

    /** Path-configuration properties the shells act on, each with a value the server serves today */
    public const array PATH_PROPERTIES = [
        'context' => ['default', 'modal'],
        'pull_to_refresh_enabled' => [true, false],
        'presentation' => ['replace_root'],
        // iOS only (the sign-out landing, NativePathConfiguration); Android's shell has no such property
        'animated' => [false],
        'open_externally' => [true],
        'form_result' => [true],
        'add_form' => [true],
        // Read by Hotwire itself: the address is compared by its path only (NativePathConfiguration::FORM_LEADS_TO_ROUTES)
        'query_string_presentation' => ['replace'],
        // The navigation drawer (native-chrome.md "Navigation drawer"): Android's menu as a side sheet, MspWebSideSheetFragment
        'uri' => ['hotwire://fragment/web', 'hotwire://fragment/web/modal/sheet', 'hotwire://fragment/search', 'hotwire://fragment/web/modal/drawer'],
        // The native search screen (docs/features/site-search.md): Android's search fragment falls back to the web one
        // in a shell without it; iOS opens its SearchScreen by `view_controller`. The drawer falls back to the bottom sheet
        'fallback_uri' => ['hotwire://fragment/web', 'hotwire://fragment/web/modal/sheet'],
        'view_controller' => ['search'],
        // The long-press link menu (native-chrome.md "Link menu"): the site's URLs whose links get none
        'link_menu' => [false],
        // iOS sheets: the menu sheet at half height, the Puzzled 2026 story full screen and not swiped away
        // (NativePathConfiguration::FULL_SCREEN_STORY_ROUTES)
        'modal_style' => ['medium', 'full'],
        'modal_dismiss_gesture_enabled' => [false],
    ];

    /** Path-configuration properties only one shell reads */
    private const array IOS_ONLY_PROPERTIES = ['animated', 'view_controller', 'modal_style', 'modal_dismiss_gesture_enabled'];
    private const array ANDROID_ONLY_PROPERTIES = ['uri', 'fallback_uri'];

    /**
     * Bridge components: the web controller declaring `static component = '<name>'` and both shells registering it.
     * Message shapes: docs/features/mobile-apps/native-chrome.md "Contract".
     */
    public const array BRIDGE_COMPONENTS = [
        'social-sign-in',
        'auth-state',
        'button',
        'system-browser',
        'share',
        'haptic',
        // Push notifications (docs/features/mobile-apps/push-notifications.md) - Android registers it only with a
        // Firebase config in the build
        'push',
        // In-app purchases (docs/features/mobile-apps/store-billing-bridge.md) - registered only in a build with store
        // billing on (MSP_STORE_BILLING / -Pmsp.storeBilling)
        'store-subscription',
        // The top bar of Jan's decision (native-chrome.md "Top bar"): only a name, the server sends that bar to it
        'top-bar',
        // Back asks before typed text is lost (native-chrome.md "Back over unsaved text"), from 1.2.0
        'leave-guard',
        // Count badges on the top bar's Messages and Notifications (native-chrome.md "Top bar"): a name, plus the
        // `button` fields `badge` / `badgeLabel` and its `badges` message
        'nav-badges',
        // The app's page in the system settings - the camera refused once (docs/features/mobile-apps/rc-fixes.md)
        'app-settings',
        // The store's own rating window after a saved result (docs/features/mobile-apps/review-prompt.md): `ask`, no data,
        // no reply - native_review_prompt_controller.js
        'review-prompt',
        // The list behind ⋯ as Apple's menu / Google's sheet (docs/design-system/action-lists.md "In the apps"): `open` with the
        // lines, the reply is the tapped one - native_action_list.js, from 1.5.0
        'action-list',
        // The native search screen (docs/features/site-search.md): `connect` {placeholder, scanTitle, scanLocked, query}
        // answered by {action: query|submit|scan}; `fill` {query} - native_search_controller.js
        'search',
        // A link to another tab's start URL (`/native/tab/<name>`) switches to that tab - only a name; the welcome
        // page's "Browse puzzles" (native-chrome.md "Links to a tab")
        'tab-links',
        // A long press on a link opens the shell's menu - Open, Share, Copy link (native-chrome.md "Link menu"): iOS
        // only a name (html.native-link-menu lets WebKit ask the shell), Android `show` {url, title} answered by
        // {action: open} - native_link_menu_controller.js
        'link-menu',
        // A result's share sheet: Copy image / Save image (native-chrome.md "Image actions") - `copy` / `save`
        // {imageUrl (a path), title} answered by {result: copied|saved|denied|unsupported|failed, confirmed?} -
        // result_share_controller.js; only a shell advertising it gets the two buttons
        'image-actions',
        // Pictures straight from the page, several at once (share-studio.md): `connect` answered by {saves, stories}; `picture`
        // {batch, index, count, type, part, parts, data} by {result: received|refused}; `share` / `save` {batch} and `story`
        // {batch, appId} by {result: opened|completed|cancelled|saved|denied|unsupported|unavailable|failed, tells?} -
        // assets/native_pictures.js. Only a shell advertising it has the month recap
        'picture-share',
        // The personal home-screen widget's read-only token (widget.md "Personal widget"): `connect` {token, account},
        // both null signed out, no reply - native_widget_controller.js
        'widget',
        // The language chosen in the menu (native-chrome.md "Choosing the language"): `connect` {language}, null = never
        // chosen, no reply - native_app_language_controller.js
        'app-language',
        // The page's name in the bar once its heading is out of sight (native-chrome.md "The page's name in the bar"):
        // `state` {name, gone}, no reply - native_page_name_controller.js
        'page-name',
    ];

    /** Bridge components only the Android shell registers (docs/features/mobile-apps/rc-fixes.md: system Back) */
    public const array ANDROID_BRIDGE_COMPONENTS = [
        'overlay',
        // Android's top bar lifts to a grey on scroll; the web tints a docked strip the same grey only for it
        // (native-chrome.md "Glass top bar", TopBarLift.kt)
        'top-bar-lift',
        // The shell says when its tab is shown again (event `msp:shown-again`, ShownAgain.kt): Android's WebViews stay
        // `visible` while their tab is hidden (native-chrome.md "Fresh when shown again")
        'shown-again',
        // A long press on a picture of the site: Share, Save, Copy image (native-chrome.md "Image menu") - `show`
        // {imageUrl (a path), title}, native_image_menu_controller.js. iOS needs none: WebKit has its own menu
        'image-menu',
        // The navigation drawer (native-chrome.md "Navigation drawer"): only a name - the server sends the ☰ as a leading
        // `button` (`side: left`, `style: drawer`) and opens the menu by the path configuration's `modal/drawer` uri
        'nav-drawer',
        // The file picker's camera works (PhotoCamera.kt: the CAMERA permission asked first, `capture` = the camera at
        // once) - only a name; the add form's "Take photo" tile shows in the app only then (docs/features/result-photos.md)
        'photo-camera',
    ];

    public function testEveryTabStartUrlStillAnswers(): void
    {
        $browser = self::createClient();

        foreach (self::TABS as $tab) {
            $browser->request('GET', '/native/tab/' . $tab);
            self::assertResponseRedirects(message: "/native/tab/{$tab}");
        }

        foreach (['ios/MySpeedPuzzling/Tabs.swift', 'android/app/src/main/kotlin/com/myspeedpuzzling/app/MainTabs.kt'] as $shellFile) {
            $source = (string) file_get_contents(self::ROOT . '/' . $shellFile);

            foreach (self::TABS as $tab) {
                self::assertStringContainsString('"' . $tab . '"', $source, "{$shellFile} lost the tab {$tab}");
            }
        }
    }

    /**
     * The menu under the page (side-menu.md): its address is written into the apps like the tabs' - without a language
     */
    public function testTheAddressOfTheSideMenuStillAnswers(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/side-menu');

        self::assertResponseRedirects('/native/en/side-menu');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function platforms(): iterable
    {
        yield 'ios' => ['ios'];
        yield 'android' => ['android'];
    }

    #[DataProvider('platforms')]
    public function testThePathConfigurationKeepsItsProperties(string $platform): void
    {
        $browser = self::createClient();
        $browser->request('GET', "/native/path-configuration/{$platform}_v1.json");
        self::assertResponseIsSuccessful();

        /** @var array{rules: list<array{patterns: list<string>, properties: array<string, mixed>}>} $configuration */
        $configuration = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $served = [];

        foreach ($configuration['rules'] as $rule) {
            foreach ($rule['properties'] as $name => $value) {
                $served[$name][] = $value;
            }
        }

        foreach (self::PATH_PROPERTIES as $name => $values) {
            if (($platform === 'ios' && in_array($name, self::ANDROID_ONLY_PROPERTIES, true)) || ($platform === 'android' && in_array($name, self::IOS_ONLY_PROPERTIES, true))) {
                continue;
            }

            foreach ($values as $value) {
                self::assertContains($value, $served[$name] ?? [], "{$platform}: the property {$name} lost the value " . var_export($value, true));
            }
        }
    }

    public function testEveryPinnedBridgeComponentExistsOnTheWebAndInBothShells(): void
    {
        // The web side asks for a component by a BridgeComponent controller, `sendToNative('<name>'`,
        // `hasNativeBridgeComponent('<name>')` (assets) or `native_bridge_component('<name>')` (templates)
        $web = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/assets', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.js')) {
                $web .= file_get_contents($file->getPathname());
            }
        }
        $templates = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($templates as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.twig')) {
                $web .= file_get_contents($file->getPathname());
            }
        }

        preg_match_all("/(?:static component = |sendToNative\\(|hasNativeBridgeComponent\\(|native_bridge_component\\()'([a-z-]+)'/", $web, $matches);
        $webNames = array_unique($matches[1]);

        $ios = '';
        // The app's own folder and its feature folders (StoreBilling/)
        foreach ([...(glob(self::ROOT . '/ios/MySpeedPuzzling/*.swift') ?: []), ...(glob(self::ROOT . '/ios/MySpeedPuzzling/*/*.swift') ?: [])] as $file) {
            $ios .= file_get_contents($file);
        }
        $android = (string) file_get_contents(self::ROOT . '/android/app/src/main/kotlin/com/myspeedpuzzling/app/MspApplication.kt');

        foreach (self::BRIDGE_COMPONENTS as $name) {
            self::assertContains($name, $webNames, "Nothing on the web asks for the bridge component {$name}");
            self::assertStringContainsString('override class var name: String { "' . $name . '" }', $ios, "iOS lost the bridge component {$name}");
            self::assertStringContainsString('BridgeComponentFactory("' . $name . '"', $android, "Android lost the bridge component {$name}");
        }

        foreach (self::ANDROID_BRIDGE_COMPONENTS as $name) {
            self::assertContains($name, $webNames, "Nothing on the web asks for the bridge component {$name}");
            self::assertStringContainsString('BridgeComponentFactory("' . $name . '"', $android, "Android lost the bridge component {$name}");
        }
    }

    /**
     * The card on the lock screen (lock-screen.md), apps 1.6.0: the web's half of the name. The apps' halves are built on their
     * own - once they are here, `live-card` moves to BRIDGE_COMPONENTS
     */
    public function testTheWebNamesTheLiveCard(): void
    {
        self::assertStringContainsString("static component = '" . PlatformDetector::LIVE_CARD_COMPONENT . "'", (string) file_get_contents(self::ROOT . '/assets/controllers/native_live_card_controller.js'));
    }

    /**
     * Names from 1.4.0 on that the server reads in PHP or an app registers by its constant: the menu under the page
     * (`side-menu`), the dark look (`appearance`: `connect` {look}, dark-mode.md; `appearance-purple`, only a name), and on the iPhone alone the number on the
     * icon (`icon-number`, only a name: the app takes the number away again, push-notifications.md)
     */
    public function testBothAppsNameTheMenuAndTheLook(): void
    {
        $android = self::ROOT . '/android/app/src/main/kotlin/com/myspeedpuzzling/app/';
        $application = (string) file_get_contents($android . 'MspApplication.kt');

        foreach (['side-menu' => 'SideMenu', 'appearance' => 'AppearanceComponent', 'appearance-purple' => 'PurpleAppearanceCapability'] as $name => $class) {
            $sources = implode('', array_map(file_get_contents(...), glob($android . '*.kt') ?: []));
            self::assertStringContainsString('const val NAME = "' . $name . '"', $sources, "Android renamed {$name}");
            self::assertStringContainsString("BridgeComponentFactory({$class}.NAME", $application, "Android lost {$name}");
        }

        $ios = implode('', array_map(file_get_contents(...), glob(self::ROOT . '/ios/MySpeedPuzzling/*.swift') ?: []));

        foreach (['side-menu', 'appearance', 'appearance-purple', 'icon-number'] as $name) {
            self::assertStringContainsString('override class var name: String { "' . $name . '" }', $ios, "iOS lost {$name}");
        }
    }

    /**
     * A re-tap of the tab in front on its first screen scrolls to the top on every tab (native-chrome.md "Tab re-tap").
     * Both shells would tap a page's `a[data-native-tab-retap]` instead - no page has one since the Me tab's double tap
     * to the own profile went (Jan 2026-12-13)
     */
    public function testNoPageTurnsATabReTapIntoALink(): void
    {
        $carriers = [];
        $templates = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS));

        foreach ($templates as $file) {
            if ($file instanceof \SplFileInfo && preg_match('/<[a-z][^>]*\sdata-native-tab-retap/', (string) file_get_contents($file->getPathname())) === 1) {
                $carriers[] = substr($file->getPathname(), strlen(self::ROOT . '/templates/'));
            }
        }

        self::assertSame([], $carriers);
    }

    /**
     * The home-screen widget (docs/features/mobile-apps/widget.md): installed widgets fetch the snapshot and open the
     * tap's landing URL for years
     */
    public function testTheWidgetEndpointsStillAnswer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/widget/community_v1.json');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['version'] ?? null);

        $browser->request('GET', '/native/widget/open');
        self::assertResponseRedirects();

        // The personal widget (widget.md "Personal widget"): its JSON answers 401 without the token (the widget then
        // asks to sign in to the app), and its taps carry ?show=
        $browser->request('GET', '/native/widget/me_v1.json');
        self::assertResponseStatusCodeSame(401);
        foreach (['me', 'following', 'me&period=month', 'me&period=year'] as $show) {
            $browser->request('GET', '/native/widget/open?show=' . $show);
            self::assertResponseRedirects();
        }
    }

    public function testTheUserAgentFormat(): void
    {
        $ios = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in auth-state]';
        $android = 'MySpeedPuzzling Android/1.0.0; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in auth-state]; Mozilla/5.0 (Linux; Android 15; wv)';

        self::assertSame(Platform::Ios, PlatformDetector::fromUserAgent($ios));
        self::assertSame(Platform::Android, PlatformDetector::fromUserAgent($android));
        self::assertSame('1.0.0', PlatformDetector::appVersion($ios));
        self::assertSame('1.0.0', PlatformDetector::appVersion($android));
        // Builds before the build token: no build
        self::assertNull(PlatformDetector::appBuild($ios));
        self::assertNull(PlatformDetector::appBuild($android));

        // The build number is its own token after our prefix, which stays unchanged (`MySpeedPuzzling iOS/1.0.0;`)
        $iosWithBuild = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in auth-state]';
        $androidWithBuild = 'MySpeedPuzzling Android/1.0.0; build/1123; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in auth-state]; Mozilla/5.0 (Linux; Android 15; Pixel 8 Build/AP3A.241005.015; wv)';
        self::assertSame(Platform::Ios, PlatformDetector::fromUserAgent($iosWithBuild));
        self::assertSame(Platform::Android, PlatformDetector::fromUserAgent($androidWithBuild));
        self::assertSame('1.0.0', PlatformDetector::appVersion($iosWithBuild));
        self::assertSame('1.0.0', PlatformDetector::appVersion($androidWithBuild));
        self::assertSame('1116', PlatformDetector::appBuild($iosWithBuild));
        self::assertSame('1123', PlatformDetector::appBuild($androidWithBuild));
        self::assertTrue(PlatformDetector::requestHasBridgeComponent(Request::create('/', server: ['HTTP_USER_AGENT' => $iosWithBuild]), 'auth-state'));
        self::assertTrue(PlatformDetector::requestHasBridgeComponent(Request::create('/', server: ['HTTP_USER_AGENT' => $androidWithBuild]), 'social-sign-in'));

        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $ios]);
        $browser->request('GET', '/en/faq');
        self::assertTrue(PlatformDetector::requestHasBridgeComponent($browser->getRequest(), 'auth-state'));
        self::assertFalse(PlatformDetector::requestHasBridgeComponent($browser->getRequest(), 'button'));
    }

    protected function tearDown(): void
    {
        $this->restoreSocialLoginEnv();
        parent::tearDown();
    }

    /**
     * The social sign-in's `begin` answer and the `start` message the page sends the shell (social-sign-in.md
     * "Callback policy"): `callback` (https|scheme) and the boolean `schemeFallback` - new shells switch to the custom
     * scheme after a cancel only when it is true or absent (R3-2)
     */
    public function testTheSocialSignInBeginAnswer(): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google);

        $shells = [
            'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]',
            'MySpeedPuzzling Android/1.0.0; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in]; Mozilla/5.0 (Linux; Android 15; wv)',
        ];

        foreach ($shells as $userAgent) {
            self::ensureKernelShutdown();
            $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
            $browser->request('POST', '/native/auth/google/begin');
            self::assertResponseIsSuccessful();

            /** @var array<string, mixed> $answer */
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsString($answer['challenge'] ?? null);
            self::assertContains($answer['callback'] ?? null, ['https', 'scheme']);
            self::assertIsBool($answer['schemeFallback'] ?? null, 'schemeFallback is a JSON boolean');
        }

        $controller = (string) file_get_contents(self::ROOT . '/assets/controllers/native_social_sign_in_controller.js');
        foreach (['provider', 'challenge', 'returnPath', 'callback', 'schemeFallback'] as $field) {
            self::assertMatchesRegularExpression('/\b' . $field . '\b/', $controller, "The start message lost {$field}");
        }
        self::assertStringContainsString("this.send('start'", $controller);
    }

    /**
     * The share sheet's Copy image / Save image (native-chrome.md "Image actions"): the page sends `copy` / `save` with a
     * site path in `imageUrl`, both shells answer the same event with `result` - the words the page reads
     */
    public function testTheImageActionsMessages(): void
    {
        $web = (string) file_get_contents(self::ROOT . '/assets/controllers/result_share_controller.js');
        self::assertStringContainsString("sendToNative('image-actions', 'copy', { imageUrl:", $web);
        self::assertStringContainsString("sendToNative('image-actions', 'save', { imageUrl:", $web);

        foreach (['copied', 'saved', 'denied', 'unsupported'] as $result) {
            self::assertStringContainsString("'" . $result . "'", $web, "The page no longer reads the result {$result}");
        }
        self::assertStringContainsString('reply.confirmed', $web);

        $android = (string) file_get_contents(self::ROOT . '/android/app/src/main/kotlin/com/myspeedpuzzling/app/ImageActionsComponent.kt');
        $ios = (string) file_get_contents(self::ROOT . '/ios/MySpeedPuzzling/ImageActionsComponent.swift');

        foreach (['"copy"', '"save"', '"copied"', '"saved"', '"failed"', 'imageUrl'] as $word) {
            self::assertStringContainsString($word, $android, "Android: {$word}");
            self::assertStringContainsString($word, $ios, "iOS: {$word}");
        }
        self::assertStringContainsString('"unsupported"', $android);
        self::assertStringContainsString('"confirmed":true', $android);
        self::assertStringContainsString('"denied"', $ios);
        self::assertStringContainsString('replyTo(event', $android);
        self::assertStringContainsString('reply(to: event', $ios);
    }

    public function testTheSocialSignInCallback(): void
    {
        // Read at run time: the constant is the thing pinned here
        self::assertSame('com.myspeedpuzzling.app:/native-auth', new \ReflectionClassConstant(NativeAuthBinding::class, 'CALLBACK_URI')->getValue());
    }
}
