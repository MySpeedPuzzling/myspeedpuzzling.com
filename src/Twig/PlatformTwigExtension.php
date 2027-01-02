<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\StoreLinks;
use SpeedPuzzling\Web\Services\Native\CancelOnPages;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\Native\StreakWidget;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\Platform;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Functions, not globals: Twig resolves globals once per Environment, and in FrankenPHP worker mode one Environment
 * serves many requests - a `platform` global would keep the first visitor's shell.
 */
final class PlatformTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PlatformDetector $platformDetector,
        readonly private AppLaunch $appLaunch,
        readonly private StreakWidget $streakWidget,
        readonly private StoreLinks $storeLinks,
        readonly private CancelOnPages $cancelOnPages,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('is_native_app', $this->platformDetector->isNativeApp(...)),
            new TwigFunction('is_web', $this->platformDetector->isWeb(...)),
            new TwigFunction('is_ios', $this->platformDetector->isIos(...)),
            new TwigFunction('is_android', $this->platformDetector->isAndroid(...)),
            new TwigFunction('is_android_browser', $this->platformDetector->isAndroidBrowser(...)),
            new TwigFunction('native_bridge_component', $this->platformDetector->hasBridgeComponent(...)),
            new TwigFunction('photo_field_attributes', $this->photoFieldAttributes(...)),
            // Does the app that asks show this route as a sheet or over the whole screen?
            new TwigFunction('native_modal_route', fn (string $route): bool => NativePathConfiguration::isModal($route, $this->platformDetector->detect())),
            // A Cancel that only leads away: the apps' pages have Back instead (form/_end.html.twig asks, no page does)
            new TwigFunction('page_shows_cancel', $this->cancelOnPages->areShown(...)),
            new TwigFunction('sells_membership', $this->platformDetector->sellsMembership(...)),
            new TwigFunction('shows_referral_program', $this->platformDetector->showsReferralProgram(...)),
            // Is the app in its store - may the website link to it (path('get_app'), web only)?
            new TwigFunction('ios_app_is_public', fn (): bool => $this->appLaunch->isPublic(Platform::Ios)),
            new TwigFunction('android_app_is_public', fn (): bool => $this->appLaunch->isPublic(Platform::Android)),
            // The store pages without a campaign (followed links, JSON-LD) - null while that app is not public
            new TwigFunction('app_store_page', $this->storeLinks->appStorePage(...)),
            new TwigFunction('google_play_page', $this->storeLinks->googlePlayPage(...)),
            new TwigFunction('app_store_app_id', $this->storeLinks->appStoreAppId(...)),
            // May the members' list name the home-screen widget with the streak?
            new TwigFunction('streak_widget_is_out', $this->streakWidget->isOut(...)),
        ];
    }

    /**
     * For a file field that takes one photo and has no "Take photo" of its own. The Android app offers its camera only for a field
     * that accepts pictures, and only with photo-camera does it ask for the permission first: an older app's camera fails
     * without a word, so there the field stays as it is, and so does everywhere else (docs/features/result-photos.md
     * "Camera on Android")
     *
     * @return array{accept?: string}
     */
    private function photoFieldAttributes(): array
    {
        return $this->platformDetector->isAndroid() && $this->platformDetector->hasBridgeComponent('photo-camera') ? ['accept' => 'image/*'] : [];
    }
}
