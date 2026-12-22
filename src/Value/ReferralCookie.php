<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\PendingReferral;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The referral link this browser (or app) opened last: `CODE|<unix time of the click>`. A guest has nothing else; once
 * signed in it is copied to the account (PendingReferral), where the newest link wins - hence the time. A cookie from
 * before 2026-12-22 holds the code alone.
 */
final readonly class ReferralCookie
{
    public const string NAME = 'referral_ref';

    public function __construct(
        public string $code,
        public null|DateTimeImmutable $clickedAt,
    ) {
    }

    public static function fromRequest(Request $request): null|self
    {
        $value = $request->cookies->get(self::NAME);

        if (!is_string($value) || $value === '') {
            return null;
        }

        [$code, $time] = [...explode('|', $value, 2), ''];

        if ($code === '') {
            return null;
        }

        return new self($code, preg_match('/^\d{1,11}$/', $time) === 1 ? new DateTimeImmutable('@' . $time) : null);
    }

    public static function create(string $code, DateTimeImmutable $clickedAt): Cookie
    {
        return Cookie::create(self::NAME)
            ->withValue($code . '|' . $clickedAt->getTimestamp())
            // Real time: the browser expires the cookie on its own clock
            // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
            ->withExpires(new DateTimeImmutable('+' . PendingReferral::LIFETIME_DAYS . ' days'))
            ->withPath('/')
            ->withHttpOnly(true)
            ->withSameSite('lax');
    }
}
