<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * STREAK_WIDGET_PUBLIC (docs/features/feature_flags.md): may the members' list name the home-screen widget with the
 * streak? "My puzzling" needs an app of version 1.1.0 - an app that old never reads a promise it cannot keep, whatever
 * the switch says, and the website names it once that version is in the stores.
 */
readonly class StreakWidget
{
    private const string FIRST_APP_VERSION = '1.1.0';

    public function __construct(
        private PlatformDetector $platformDetector,
        private RequestStack $requestStack,
        private bool $public,
    ) {
    }

    public function isOut(): bool
    {
        if ($this->platformDetector->isNativeApp() === false) {
            return $this->public;
        }

        $version = PlatformDetector::appVersion((string) $this->requestStack->getCurrentRequest()?->headers->get('User-Agent', ''));

        return $version !== null && version_compare($version, self::FIRST_APP_VERSION, '>=');
    }
}
