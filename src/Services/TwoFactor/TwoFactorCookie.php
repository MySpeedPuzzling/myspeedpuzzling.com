<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\TwoFactor;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * "This browser gave the second factor": 30 days from the code, not prolonged by use. Good for one set-up of one account
 * only (named and signed for the TwoFactor's id, so two accounts on one device do not push each other out), and it opens
 * nothing without that account being signed in.
 */
final readonly class TwoFactorCookie
{
    private const string NAME_PREFIX = 'msp_2fa_';

    private const int TRUSTED_SECONDS = 30 * 86400;

    // A form open while the 30 days end is still accepted: the code is asked on the next page, never instead of saving
    private const int GRACE_SECONDS = 86400;

    public function __construct(
        private TwoFactorCrypto $crypto,
        private ClockInterface $clock,
    ) {
    }

    public static function nameFor(TwoFactor $twoFactor): string
    {
        return self::NAME_PREFIX . str_replace('-', '', $twoFactor->id->toString());
    }

    public function issue(TwoFactor $twoFactor, Request $request): Cookie
    {
        $expiresAt = $this->clock->now()->getTimestamp() + self::TRUSTED_SECONDS;

        return Cookie::create(self::nameFor($twoFactor))
            ->withValue($expiresAt . '.' . $this->crypto->signDevice($twoFactor->id->toString(), $expiresAt))
            ->withExpires($expiresAt + self::GRACE_SECONDS)
            ->withPath('/')
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX);
    }

    /**
     * $opensPage: a page about to be opened - the only moment to ask for the code. Everything a page already open does
     * (saving its form, its pickers and frames) has the grace day.
     */
    public function isValid(TwoFactor $twoFactor, Request $request, bool $opensPage = true): bool
    {
        $value = $request->cookies->get(self::nameFor($twoFactor));

        if (!is_string($value) || preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/D', $value, $match) !== 1) {
            return false;
        }

        $expiresAt = (int) $match[1];
        $validUntil = $opensPage ? $expiresAt : $expiresAt + self::GRACE_SECONDS;

        return $validUntil > $this->clock->now()->getTimestamp()
            && hash_equals($this->crypto->signDevice($twoFactor->id->toString(), $expiresAt), $match[2]);
    }
}
