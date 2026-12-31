<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DeskBarWord;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `desk_bar_word()`: the word of the computer's top bar the open page belongs to (DeskBarWord), null for none.
 * `tablet_bar_is_on()`: whether the page has that bar from 576 px already (docs/design-system/top-bar.md) - every page of the
 * website but those of online events, the displays, the Results desk and the participants sheet (their error pages too), which
 * stay as they are until the events of February 2027 are over.
 */
final class DeskBarTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlatformDetector $platformDetector,
        readonly private OnlineEventPages $onlineEventPages,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('desk_bar_word', $this->word(...)),
            new TwigFunction('tablet_bar_is_on', $this->isOnTablets(...)),
        ];
    }

    public function isOnTablets(): bool
    {
        $route = $this->route();

        return $this->platformDetector->isWeb() && ($route === null || !$this->onlineEventPages->staysLight($route));
    }

    public function word(): null|string
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $this->route();

        if ($attributes === null || $route === null) {
            return null;
        }

        $playerId = $attributes->get('playerId');

        return DeskBarWord::ofPage(
            $route,
            is_string($playerId) ? $playerId : null,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        )?->value;
    }

    private function route(): null|string
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        return is_string($route) ? $route : null;
    }
}
