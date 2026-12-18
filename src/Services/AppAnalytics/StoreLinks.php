<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use SpeedPuzzling\Web\Value\AppLinkSource;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;

/**
 * The apps' store pages with the place the link stands in as the campaign, so the stores' own reports say how many
 * installs came from it: App Store Connect "Campaigns" (`pt` + `ct`), Play Console "Third-party referrals" (`referrer`
 * with utm_source + utm_campaign).
 */
readonly class StoreLinks
{
    public function __construct(
        private AppLaunch $appLaunch,
        private string $appStoreAppId,
        // The provider token of App Store Connect (App Analytics -> Campaigns); without it Apple ignores `ct`
        private string $appStoreProviderToken,
        private string $googlePlayPackageName,
    ) {
    }

    /**
     * Null on a computer (there is no one store to send it to) and for an app that is not public or not configured.
     */
    public function forDevice(ClientDevice $device, AppLinkSource $source): null|string
    {
        return match ($device) {
            ClientDevice::WebIos => $this->appStore($source),
            ClientDevice::WebAndroid => $this->googlePlay($source),
            default => null,
        };
    }

    /**
     * The store page itself, without a campaign: the address search engines know the listing by (footer badges,
     * JSON-LD `sameAs`). Null for an app that is not public or not configured.
     */
    public function appStorePage(): null|string
    {
        if ($this->appStoreAppId === '' || $this->appLaunch->isPublic(Platform::Ios) === false) {
            return null;
        }

        return 'https://apps.apple.com/app/id' . rawurlencode($this->appStoreAppId);
    }

    /**
     * The App Store id for Safari's Smart App Banner (`apple-itunes-app`); null while the iPhone app is not public.
     */
    public function appStoreAppId(): null|string
    {
        if ($this->appStoreAppId === '' || $this->appLaunch->isPublic(Platform::Ios) === false) {
            return null;
        }

        return $this->appStoreAppId;
    }

    public function googlePlayPage(): null|string
    {
        if ($this->googlePlayPackageName === '' || $this->appLaunch->isPublic(Platform::Android) === false) {
            return null;
        }

        return 'https://play.google.com/store/apps/details?' . http_build_query(['id' => $this->googlePlayPackageName]);
    }

    public function appStore(AppLinkSource $source): null|string
    {
        if ($this->appStoreAppId === '' || $this->appLaunch->isPublic(Platform::Ios) === false) {
            return null;
        }

        $campaign = $this->appStoreProviderToken === '' ? [] : ['pt' => $this->appStoreProviderToken];

        return sprintf('https://apps.apple.com/app/id%s?%s', rawurlencode($this->appStoreAppId), http_build_query([...$campaign, 'ct' => $source->value, 'mt' => '8']));
    }

    public function googlePlay(AppLinkSource $source): null|string
    {
        if ($this->googlePlayPackageName === '' || $this->appLaunch->isPublic(Platform::Android) === false) {
            return null;
        }

        return 'https://play.google.com/store/apps/details?' . http_build_query([
            'id' => $this->googlePlayPackageName,
            'referrer' => http_build_query(['utm_source' => 'myspeedpuzzling', 'utm_medium' => 'link', 'utm_campaign' => $source->value]),
        ]);
    }
}
