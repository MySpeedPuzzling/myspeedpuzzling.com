<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ProfileLink;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The address a player shares: `/@code` (docs/features/profile-link.md). A few codes from before the 3-8 letters and
 * digits rule do not fit the route - those players keep the long address.
 */
readonly final class ProfileLinkUrl
{
    public const int CODE_MIN_LENGTH = 3;
    public const int CODE_MAX_LENGTH = 8;
    public const string SITE = 'myspeedpuzzling.com';
    public const string CODE_REQUIREMENT = '[0-9A-Za-z]{3,8}';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function fits(string $code): bool
    {
        return preg_match('/^' . self::CODE_REQUIREMENT . '$/D', $code) === 1;
    }

    /**
     * The address as it is drawn into a picture, without its scheme ("myspeedpuzzling.com/@anna") - null for a code the
     * short link does not take. Always the real site: a picture outlives the place it was made at
     */
    public static function drawn(string $code): null|string
    {
        $path = self::path($code);

        return $path === null ? null : self::SITE . $path;
    }

    /**
     * "/@anna" - null for a code the short link does not take
     */
    public static function path(string $code): null|string
    {
        return self::fits($code) ? '/@' . strtolower($code) : null;
    }

    public function of(string $playerId, string $code): string
    {
        if (self::fits($code) === false) {
            return $this->urlGenerator->generate('player_profile', ['playerId' => $playerId], UrlGeneratorInterface::ABSOLUTE_URL);
        }

        return $this->urlGenerator->generate('profile_link', ['code' => strtolower($code)], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
