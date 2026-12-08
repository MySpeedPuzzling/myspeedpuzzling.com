<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_visible()` for templates that link to the viewer's Puzzled 2026 story (the menu row, the profile banner,
 * the homepage card): a link to a page that 404s for the viewer is never rendered. The controllers ask PuzzledFeature
 * directly.
 */
final class PuzzledTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledFeature $puzzledFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_visible', $this->isVisible(...)),
        ];
    }

    public function isVisible(): bool
    {
        return $this->puzzledFeature->isVisibleTo($this->retrieveLoggedUserProfile->getProfile());
    }
}
