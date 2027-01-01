<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Which shell the current request comes from (docs/features/mobile-apps/README.md D3). The apps are Hotwire Native
 * shells: their user agent carries `Hotwire Native iOS; Turbo Native iOS;` (Android: `… Android;`) and our own
 * `MySpeedPuzzling iOS/1.0.0; build/1116;` / `MySpeedPuzzling Android/…` prefix - any one of them is enough. assets/app.js,
 * assets/live_entry.js and live_results_controller.js test the same markers.
 */
final readonly class PlatformDetector
{
    private const array IOS_MARKERS = ['Hotwire Native iOS', 'Turbo Native iOS', 'MySpeedPuzzling iOS'];

    private const array ANDROID_MARKERS = ['Hotwire Native Android', 'Turbo Native Android', 'MySpeedPuzzling Android'];

    /**
     * The bridge component of in-app membership purchases (H §15): only a binary that carries it gets the paywall and
     * the links to it - a reviewed binary without it can never start selling (D5, D7).
     */
    public const string STORE_SUBSCRIPTION_COMPONENT = 'store-subscription';

    /**
     * The bridge component that takes finished pictures straight from the page, several at once (from version 1.2.0,
     * docs/features/mobile-apps/share-studio.md): only an app with it gets the month recap.
     */
    public const string PICTURE_SHARE_COMPONENT = 'picture-share';

    /**
     * The bridge component of the dark look (docs/features/dark-mode.md): only an app that can paint its own bars dark
     * gets it.
     */
    public const string APPEARANCE_COMPONENT = 'appearance';

    /**
     * Sent beside `appearance` by an app whose dark bars are purple like the site's dark look; without it they are coral
     * and so is the page (PageAppearance::darkSheet()).
     */
    public const string PURPLE_APPEARANCE_COMPONENT = 'appearance-purple';

    /**
     * The first app version with the referral program (its code field on the paywall, its page and its menu item): new
     * business in an app comes with a reviewed version (D7). 1.3.1 went to testers only, the stores get it with 1.4.0,
     * whose notes for the reviewer describe it.
     */
    public const string REFERRAL_PROGRAM_APP_VERSION = '1.3.1';

    /**
     * The app shows a card on the lock screen (docs/features/mobile-apps/lock-screen.md), from 1.6.0
     */
    public const string LIVE_CARD_COMPONENT = 'live-card';

    public function __construct(
        private RequestStack $requestStack,
        private StoreBillingSettings $storeBillingSettings,
    ) {
    }

    public function detect(): Platform
    {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            return Platform::Web;
        }

        return self::fromRequest($request);
    }

    public static function fromRequest(Request $request): Platform
    {
        return self::fromUserAgent((string) $request->headers->get('User-Agent', ''));
    }

    public static function fromUserAgent(string $userAgent): Platform
    {
        foreach (self::IOS_MARKERS as $marker) {
            if (str_contains($userAgent, $marker)) {
                return Platform::Ios;
            }
        }

        foreach (self::ANDROID_MARKERS as $marker) {
            if (str_contains($userAgent, $marker)) {
                return Platform::Android;
            }
        }

        return Platform::Web;
    }

    /**
     * Whether an app shell's own HTTP client asks, beside its web view. Hotwire Native Android shares the web view's
     * cookies with OkHttp and repeats an interrupted page load with it, to look for a redirect: such a request is signed
     * in but carries no app user agent, so it looks like the web - while nobody sees the page. Whatever a page view
     * changes or uses up for a player (language, activity, a one-time modal) leaves these requests out.
     */
    public static function isAppHttpClient(Request $request): bool
    {
        return preg_match('~okhttp/|CFNetwork/|Dalvik/~', (string) $request->headers->get('User-Agent', '')) === 1;
    }

    /**
     * The app's own version from our user-agent prefix (`MySpeedPuzzling iOS/1.0.0;`), null for a browser or a shell
     * without it (the prototype builds). The format is part of the native contract (V1-PLAN.md §5.3).
     */
    public static function appVersion(string $userAgent): null|string
    {
        if (preg_match('~MySpeedPuzzling (?:iOS|Android)/([0-9][0-9A-Za-z.+-]{0,30})~', $userAgent, $matches) !== 1) {
            return null;
        }

        return rtrim($matches[1], '.');
    }

    /**
     * The app's build number (iOS `CFBundleVersion`, Android `versionCode`) from the token right after our prefix
     * (`MySpeedPuzzling iOS/1.0.0; build/1116;`), so testers can tell builds of one version apart. Null for builds
     * before the token existed and for browsers. Only digits, case-sensitive and anchored on our prefix: an Android
     * WebView's own `Build/AP3A…` never counts.
     */
    public static function appBuild(string $userAgent): null|string
    {
        if (preg_match('~MySpeedPuzzling (?:iOS|Android)/[^;\s]+; build/([0-9]{1,10})(?![0-9A-Za-z])~', $userAgent, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The version as people read it: `1.0.0 (1116)` with the build, `1.0.0` without, null without our prefix.
     */
    public static function appVersionWithBuild(string $userAgent): null|string
    {
        $version = self::appVersion($userAgent);

        if ($version === null) {
            return null;
        }

        $build = self::appBuild($userAgent);

        return $build === null ? $version : sprintf('%s (%s)', $version, $build);
    }

    /**
     * Whether the app shell advertises a Hotwire Native bridge component - its user agent carries
     * `bridge-components: [a b]` (assets/native_bridge.js reads the same list on the client). A web browser never does.
     */
    public function hasBridgeComponent(string $name): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request !== null && self::requestHasBridgeComponent($request, $name);
    }

    public static function requestHasBridgeComponent(Request $request, string $name): bool
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');

        if (self::fromUserAgent($userAgent)->isNativeApp() === false) {
            return false;
        }

        if (preg_match('/bridge-components: \[([^\]]*)\]/', $userAgent, $matches) !== 1) {
            return false;
        }

        return in_array($name, preg_split('/\s+/', trim($matches[1])) ?: [], true);
    }

    /**
     * Whether this shell can lead a player to buying membership: the web (Stripe), or an app that sells in the app.
     * Members-only locks link to the membership page only then.
     */
    public function sellsMembership(): bool
    {
        return $this->isWeb() || $this->sellsInApp();
    }

    /**
     * An app whose binary carries the `store-subscription` component (its paywall) on a platform whose store billing is
     * switched on (StoreBillingSettings::sellsIn() - off until that store's products exist).
     */
    public function sellsInApp(): bool
    {
        return $this->hasBridgeComponent(self::STORE_SUBSCRIPTION_COMPONENT)
            && $this->storeBillingSettings->sellsIn($this->detect());
    }

    /**
     * Whether the referral program is shown here: the web, and an app that sells membership from the version on it was
     * reviewed with (docs/features/referral-program.md "In the apps"). Older apps remember links all the same.
     */
    public function showsReferralProgram(): bool
    {
        if ($this->isWeb()) {
            return true;
        }

        $version = self::appVersion((string) $this->requestStack->getCurrentRequest()?->headers->get('User-Agent', ''));

        return $version !== null
            && version_compare($version, self::REFERRAL_PROGRAM_APP_VERSION, '>=')
            && $this->sellsInApp();
    }

    /**
     * The `accept` of a file input that names file extensions ("xlsx", "csv"), false = no attribute. The Android app
     * gets none: Hotwire Native hands the first entry to Android as a MIME type, no app opens a type called ".xlsx" and
     * the picker says "No apps can perform this action". The server checks the file's extension anyway.
     *
     * @param list<string> $extensions
     */
    public function acceptExtensions(array $extensions): string|false
    {
        return $this->isAndroid() ? false : '.' . implode(',.', $extensions);
    }

    public function isNativeApp(): bool
    {
        return $this->detect()->isNativeApp();
    }

    public function isWeb(): bool
    {
        return $this->detect() === Platform::Web;
    }

    public function isIos(): bool
    {
        return $this->detect() === Platform::Ios;
    }

    public function isAndroid(): bool
    {
        return $this->detect() === Platform::Android;
    }

    /**
     * A browser on an Android phone, where the sign-in of our app does not count. Never the app itself
     */
    public function isAndroidBrowser(): bool
    {
        return $this->isWeb() && str_contains((string) $this->requestStack->getCurrentRequest()?->headers->get('User-Agent', ''), 'Android');
    }
}
