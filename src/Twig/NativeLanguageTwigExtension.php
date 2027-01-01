<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Native\NativeLanguage;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class NativeLanguageTwigExtension extends AbstractExtension
{
    /** On top of the pages without pull-to-refresh: a reload would stop their clock, their video or a live entry */
    private const array RUNNING_ROUTES = ['puzzle_chess', 'stopwatch', 'stopwatch_puzzle', 'online_watch', 'online_stage_watch', 'online_live', 'live_results_event', 'live_results_scan', 'online_broadcast_watch'];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('native_language', $this->language(...)),
            new TwigFunction('native_keeps_page', $this->keepsPage(...)),
        ];
    }

    /** The chosen language this page was rendered for ('' = never chosen) - assets/native_language.js */
    public function language(): string
    {
        $request = $this->requestStack->getMainRequest();

        return $request === null ? '' : NativeLanguage::chosen($this->retrieveLoggedUserProfile->getProfile(), $request) ?? '';
    }

    /** A page a reload would cost something on (a running clock, the camera, a draft) - the same list pull-to-refresh skips */
    public function keepsPage(): bool
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        // The add form is left out: it counts once something is typed (assets/native_language.js)
        return in_array($route, [...self::RUNNING_ROUTES, ...NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES], true);
    }
}
