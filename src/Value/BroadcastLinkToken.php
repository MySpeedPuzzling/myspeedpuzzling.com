<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A secret link of the Broadcast (venue-parts.md §3 "As built: A0"): the program page for OBS (`/program/{token}`) and a
 * commentator seat by link (`/broadcast-seat/{token}`). 32 random bytes written URL-safe (43 characters); **only its
 * hash is stored** (`hashOf()`, SHA-256 hex) - the link is shown once, Regenerate kills the old one.
 */
final readonly class BroadcastLinkToken
{
    public const int LENGTH = 43;

    private function __construct(
        public string $token,
        public string $hash,
    ) {
    }

    public static function generate(): self
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return new self($token, self::hashOf($token));
    }

    /**
     * The stored form of a token a request brings - null for anything that cannot be one (no lookup for it)
     */
    public static function hashOfRequested(string $token): null|string
    {
        return strlen($token) === self::LENGTH && preg_match('/^[A-Za-z0-9_-]+$/', $token) === 1 ? self::hashOf($token) : null;
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }
}
