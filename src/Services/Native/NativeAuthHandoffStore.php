<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Cache\CacheItemPoolInterface;
use SpeedPuzzling\Web\Value\NativeAuthHandoff;

/**
 * The single-use hand-off tokens of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md). Same pool
 * and the same reasoning as SocialLoginStateStore (short-lived single-use secrets of the OAuth flows live in cache, not
 * in a table): the cache entry expires by itself, and `expiresAt` in the payload is checked against the app clock on top.
 *
 * Only sha256(token) is used as the key, so whoever can read the cache still holds no token. Consuming is
 * get-then-delete, not atomic - harmless here: a claim also needs the verifier cookie of the one WebView that started
 * the flow, so two racing claims can only come from that same WebView.
 */
final readonly class NativeAuthHandoffStore
{
    public const int TTL_SECONDS = 120;

    public function __construct(
        private CacheItemPoolInterface $socialLoginStateCache,
    ) {
    }

    /**
     * @return string the token for the app (64 hex characters, 256 bits)
     */
    public function issue(NativeAuthHandoff $handoff): string
    {
        $token = bin2hex(random_bytes(32));

        $item = $this->socialLoginStateCache->getItem(self::key($token));
        $item->set($handoff);
        $item->expiresAfter(self::TTL_SECONDS);

        $this->socialLoginStateCache->save($item);

        return $token;
    }

    public function peek(null|string $token): null|NativeAuthHandoff
    {
        if (!self::isWellFormed($token)) {
            return null;
        }

        $item = $this->socialLoginStateCache->getItem(self::key($token));
        $payload = $item->isHit() ? $item->get() : null;

        return $payload instanceof NativeAuthHandoff ? $payload : null;
    }

    /**
     * @return bool false when the token was already gone (claimed in the meantime)
     */
    public function consume(null|string $token): bool
    {
        if (!self::isWellFormed($token) || $this->peek($token) === null) {
            return false;
        }

        return $this->socialLoginStateCache->deleteItem(self::key($token));
    }

    /**
     * @phpstan-assert-if-true string $token
     */
    private static function isWellFormed(null|string $token): bool
    {
        return $token !== null && preg_match('/^[a-f0-9]{64}$/', $token) === 1;
    }

    private static function key(string $token): string
    {
        return 'native_auth_handoff_' . hash('sha256', $token);
    }
}
