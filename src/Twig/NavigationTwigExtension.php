<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Navigation\NavigationPlace;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedbackMovedHint;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `nav_place()` - the place (home | puzzles | add | community | me) of the current page for the web's desktop bar and
 * phone tab bar (NavigationPlace); `nav_sub_place()` - the desktop bar's link inside it (marketplace | ladder | events).
 * No statement: the viewer comes from the profile the header has loaded already.
 * `feedback_moved_hint()` - whether the "Send feedback moved here" hint is still on (FeedbackMovedHint, the app's clock).
 */
final class NavigationTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('nav_place', $this->place(...)),
            new TwigFunction('nav_sub_place', $this->subPlace(...)),
            new TwigFunction('feedback_moved_hint', fn (): bool => FeedbackMovedHint::isShownAt($this->clock->now())),
        ];
    }

    public function subPlace(): null|string
    {
        return NavigationPlace::subPlaceForRoute($this->route());
    }

    public function place(): null|string
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return null;
        }

        $route = $this->route();
        $routeParams = $request->attributes->get('_route_params');
        $playerId = is_array($routeParams) ? ($routeParams['playerId'] ?? null) : null;

        return NavigationPlace::forRoute(
            $route,
            is_string($playerId) ? $playerId : null,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        )?->value;
    }

    private function route(): null|string
    {
        $request = $this->requestStack->getMainRequest();
        $route = $request?->attributes->get('_canonical_route') ?? $request?->attributes->get('_route');

        return is_string($route) ? $route : null;
    }
}
