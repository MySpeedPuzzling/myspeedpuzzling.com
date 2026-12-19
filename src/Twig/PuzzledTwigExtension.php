<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\HintType;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_visible()` for templates that link to the viewer's Puzzled 2026 story (the menu row): the gate
 * (PuzzledStoryAvailability - every signed-in player; a year without a solve yet gets the community tier).
 * `puzzled_has_year()`: the viewer's year has a solve - the entry card's words differ without one.
 * `puzzled_community_card_shown()`: a guest's card on the guest Home (web homepage, the apps' welcome page) - the
 * community's story at the same URL (PuzzledFeature::isCommunityStoryFor()); a signed-in viewer has their own card. The controllers ask PuzzledFeature directly. `puzzled_entry_shown()`: the entry card on the Hub and the own profile - visible, and not hidden by the
 * player with its × (HintType::Puzzled2026Entry); the menu row keeps `puzzled_visible()`.
 *
 * `puzzled_emblem(key)`: the public path of a personality's emblem, null when it ships without one (an emblem that
 * failed the image gate is cut, never shown broken - the slide draws a plain accent disc instead).
 */
final class PuzzledTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledStoryAvailability $puzzledStoryAvailability,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private string $puzzledEmblemDirectory,
        readonly private IsHintDismissed $isHintDismissed,
        readonly private PuzzledFeature $puzzledFeature,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_visible', $this->isVisible(...)),
            new TwigFunction('puzzled_entry_shown', $this->isEntryShown(...)),
            new TwigFunction('puzzled_has_year', $this->hasYear(...)),
            new TwigFunction('puzzled_community_card_shown', $this->isCommunityCardShown(...)),
            new TwigFunction('puzzled_emblem', $this->emblem(...)),
        ];
    }

    public function isVisible(): bool
    {
        return $this->puzzledStoryAvailability->isStoryFor($this->retrieveLoggedUserProfile->getProfile());
    }

    public function isEntryShown(): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->puzzledStoryAvailability->isStoryFor($profile) === false) {
            return false;
        }

        return ($this->isHintDismissed)($profile->playerId, HintType::Puzzled2026Entry) === false;
    }

    public function hasYear(): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null && $this->puzzledStoryAvailability->hasYear($profile);
    }

    public function isCommunityCardShown(): bool
    {
        return $this->puzzledFeature->isCommunityStoryFor($this->retrieveLoggedUserProfile->getProfile());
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
