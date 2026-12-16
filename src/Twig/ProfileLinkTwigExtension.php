<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `profile_link_url(playerId, code)` - the address a player shares, `/@code` (docs/features/profile-link.md)
 */
final class ProfileLinkTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ProfileLinkUrl $profileLinkUrl,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('profile_link_url', $this->profileLinkUrl->of(...)),
        ];
    }
}
