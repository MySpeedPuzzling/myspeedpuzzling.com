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
 *
 * `puzzled_emblem(key)`: the public path of a personality's emblem, null when it ships without one (an emblem that
 * failed the image gate is cut, never shown broken - the slide draws a plain accent disc instead).
 */
final class PuzzledTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledFeature $puzzledFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private string $puzzledEmblemDirectory,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_visible', $this->isVisible(...)),
            new TwigFunction('puzzled_emblem', $this->emblem(...)),
        ];
    }

    public function isVisible(): bool
    {
        return $this->puzzledFeature->isVisibleTo($this->retrieveLoggedUserProfile->getProfile());
    }

    public function emblem(string $personality): null|string
    {
        if (preg_match('/^[a-z_]+$/D', $personality) !== 1) {
            return null;
        }

        return is_file(rtrim($this->puzzledEmblemDirectory, '/') . '/' . $personality . '.svg')
            ? 'img/puzzled/personality/' . $personality . '.svg'
            : null;
    }
}
