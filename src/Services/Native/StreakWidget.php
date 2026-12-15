<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * STREAK_WIDGET_PUBLIC (docs/features/feature_flags.md): may the members' list name the home-screen widget with the
 * streak? Off until version 1.1.0, the first with "My puzzling", is in the stores: test builds may carry that number
 * without the widget. Once it is on, an older app still never reads about a widget it does not have.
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
        if ($this->public === false) {
            return false;
        }

        if ($this->platformDetector->isNativeApp() === false) {
            return true;
        }

        $version = PlatformDetector::appVersion((string) $this->requestStack->getCurrentRequest()?->headers->get('User-Agent', ''));

        return $version !== null && version_compare($version, self::FIRST_APP_VERSION, '>=');
    }
}
