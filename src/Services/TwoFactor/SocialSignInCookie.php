<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Entity\UserAccount;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * "This browser is signed in through Google, Microsoft, Apple or Facebook": their own second factor is enough, so a player
 * is not asked for ours. A cookie, as the remember-me cookie outlives the session that knew it. Good for one set-up of
 * one account until it signs out anywhere (UserAccount::$rememberMeGeneration, as the remember-me cookie), and it opens
 * nothing without that account being signed in. Only accounts with two-factor get it.
 */
final readonly class SocialSignInCookie
{
    public const string NAME_PREFIX = 'msp_2fa_social_';

    // The longest browsers keep a cookie; the sign-in itself ends after 30 days without a visit
    private const int LIFETIME_SECONDS = 400 * 86400;

    public function __construct(
        private TwoFactorCrypto $crypto,
        private ClockInterface $clock,
    ) {
    }

    public function issue(TwoFactor $twoFactor, UserAccount $user, Request $request): Cookie
    {
        return Cookie::create(self::nameFor($twoFactor))
            ->withValue($this->crypto->signSocialSignIn($twoFactor->id->toString(), $user->rememberMeGeneration))
            ->withExpires($this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS)
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    public function isValid(TwoFactor $twoFactor, UserAccount $user, Request $request): bool
    {
        $value = $request->cookies->get(self::nameFor($twoFactor));

        return is_string($value)
            && hash_equals($this->crypto->signSocialSignIn($twoFactor->id->toString(), $user->rememberMeGeneration), $value);
    }

    private static function nameFor(TwoFactor $twoFactor): string
    {
        return self::NAME_PREFIX . str_replace('-', '', $twoFactor->id->toString());
    }
}
