<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AdminTwoFactor;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\AdminTwoFactor;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * "This browser gave the second factor": 30 days from the code, not prolonged by use. Good for one set-up of one admin
 * only (signed for the AdminTwoFactor's id), and it opens nothing without that admin being signed in.
 */
final readonly class AdminTwoFactorCookie
{
    public const string NAME = 'msp_admin_2fa';

    private const int LIFETIME_SECONDS = 30 * 86400;

    public function __construct(
        private AdminTwoFactorCrypto $crypto,
        private ClockInterface $clock,
    ) {
    }

    public function issue(AdminTwoFactor $twoFactor, Request $request): Cookie
    {
        $expiresAt = $this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS;

        return Cookie::create(self::NAME)
            ->withValue($expiresAt . '.' . $this->crypto->signDevice($twoFactor->id->toString(), $expiresAt))
            ->withExpires($expiresAt)
            ->withPath('/admin')
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    public function isValid(AdminTwoFactor $twoFactor, Request $request): bool
    {
        $value = $request->cookies->get(self::NAME);

        if (!is_string($value) || preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/D', $value, $match) !== 1) {
            return false;
        }

        $expiresAt = (int) $match[1];

        return $expiresAt > $this->clock->now()->getTimestamp()
            && hash_equals($this->crypto->signDevice($twoFactor->id->toString(), $expiresAt), $match[2]);
    }
}
