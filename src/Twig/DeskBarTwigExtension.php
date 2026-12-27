<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DeskBarWord;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `desk_bar_word()`: the word of the computer's top bar the open page belongs to (DeskBarWord), null for none.
 */
final class DeskBarTwigExtension extends AbstractExtension
{
    public function __construct(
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
            new TwigFunction('desk_bar_word', $this->word(...)),
        ];
    }

    public function word(): null|string
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        if ($attributes === null || !is_string($route)) {
            return null;
        }

        $playerId = $attributes->get('playerId');

        return DeskBarWord::ofPage(
            $route,
            is_string($playerId) ? $playerId : null,
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        )?->value;
    }
}
