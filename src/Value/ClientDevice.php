<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a request came from, as coarse as the analytics need it (docs/features/activity-analytics.md "Apps and web
 * devices"): which app, or which kind of device the website was open on - the players an app could still win. Read from
 * the user agent, which itself is never stored with it.
 *
 * An iPad's Safari says it is a Mac since iPadOS 13, so most iPads on the web are counted as computers.
 */
enum ClientDevice: string
{
    case IosApp = 'ios_app';
    case AndroidApp = 'android_app';
    case WebIos = 'web_ios';
    case WebAndroid = 'web_android';
    case WebComputer = 'web_computer';

    public static function fromRequest(Request $request): self
    {
        return self::fromUserAgent((string) $request->headers->get('User-Agent', ''));
    }

    public static function fromUserAgent(string $userAgent): self
    {
        return match (PlatformDetector::fromUserAgent($userAgent)) {
            Platform::Ios => self::IosApp,
            Platform::Android => self::AndroidApp,
            Platform::Web => match (true) {
                // Before Android: Windows Phone-like agents name both, an iPhone never names Android
                preg_match('~iPhone|iPad|iPod~', $userAgent) === 1 => self::WebIos,
                str_contains($userAgent, 'Android') => self::WebAndroid,
                default => self::WebComputer,
            },
        };
    }

    public function platform(): Platform
    {
        return match ($this) {
            self::IosApp => Platform::Ios,
            self::AndroidApp => Platform::Android,
            default => Platform::Web,
        };
    }
}
