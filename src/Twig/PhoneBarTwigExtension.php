<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PhoneBar;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PhoneBarPlace;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `phone_bar_is_on()`: whether the page has the website's bar for phones (PhoneBar). `phone_bar_place()`: the place that is
 * lit on it (PhoneBarPlace), null for none.
 */
final class PhoneBarTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PhoneBar $phoneBar,
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('phone_bar_is_on', $this->phoneBar->isOn(...)),
            new TwigFunction('phone_bar_place', $this->place(...)),
        ];
    }

    public function place(): null|string
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        if ($attributes === null || !is_string($route)) {
            return null;
        }

        $playerId = $attributes->get('playerId');

        return PhoneBarPlace::ofPage(
            $route,
            is_string($playerId) ? $playerId : null,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        )?->value;
    }
}
