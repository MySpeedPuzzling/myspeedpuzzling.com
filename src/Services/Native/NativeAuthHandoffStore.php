<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Cache\CacheItemPoolInterface;
use SpeedPuzzling\Web\Value\NativeAuthCallback;
use SpeedPuzzling\Web\Value\NativeAuthHandoff;
use SpeedPuzzling\Web\Value\NativeAuthPendingConfirmation;

/**
 * The single-use hand-off tokens of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md). Same pool
 * and the same reasoning as SocialLoginStateStore (short-lived single-use secrets of the OAuth flows live in cache, not
 * in a table): the cache entry expires by itself, and `expiresAt` in the payload is checked against the app clock on top.
 *
 * Only sha256(token) is used as the key, so whoever can read the cache still holds no token. Consuming is
 * get-then-delete, not atomic - harmless here: a claim also needs the verifier cookie of the one WebView that started
 * the flow, so two racing claims can only come from that same WebView.
 *
 * Before a token exists, the sign-in waits for the player's click on the confirmation page (NativeAuthConfirmController):
 * a pending confirmation, keyed by sha256 of a random id that only the system browser holds (cookie), single-use, five
 * minutes - well inside the verifier cookie's and the parked registration's ten.
 */
final readonly class NativeAuthHandoffStore
{
    public const int TTL_SECONDS = 120;

    public const int CONFIRMATION_TTL_SECONDS = 300;

    /** As long as the OAuth state and the verifier cookie (ten minutes) */
    public const int FLOW_TTL_SECONDS = 600;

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
     * @return string the id for the system browser's cookie (64 hex characters, 256 bits)
     */
    public function parkConfirmation(NativeAuthPendingConfirmation $pending): string
    {
        $id = bin2hex(random_bytes(32));

        $item = $this->socialLoginStateCache->getItem(self::confirmationKey($id));
        $item->set($pending);
        $item->expiresAfter(self::CONFIRMATION_TTL_SECONDS);

        $this->socialLoginStateCache->save($item);

        return $id;
    }

    public function peekConfirmation(null|string $id): null|NativeAuthPendingConfirmation
    {
        if (!self::isWellFormed($id)) {
            return null;
        }

        $item = $this->socialLoginStateCache->getItem(self::confirmationKey($id));
        $payload = $item->isHit() ? $item->get() : null;

        return $payload instanceof NativeAuthPendingConfirmation ? $payload : null;
    }

    /**
     * @return bool false when it was already gone (used in the meantime)
     */
    public function consumeConfirmation(null|string $id): bool
    {
        if (!self::isWellFormed($id) || $this->peekConfirmation($id) === null) {
            return false;
        }

        return $this->socialLoginStateCache->deleteItem(self::confirmationKey($id));
    }

    /**
     * The callback mode a start chose, kept by the OAuth state it minted (not inside OauthFlowState: that payload is
     * shared with the web's social login, and an instance from before a deploy cannot unserialize a new property).
     */
    public function rememberMode(string $oauthState, NativeAuthCallback $callback): void
    {
        $item = $this->socialLoginStateCache->getItem(self::modeKey($oauthState));
        $item->set($callback->value);
        $item->expiresAfter(self::FLOW_TTL_SECONDS);

        $this->socialLoginStateCache->save($item);
    }

    public function modeFor(null|string $oauthState): NativeAuthCallback
    {
        if ($oauthState === null || $oauthState === '') {
            return NativeAuthCallback::Scheme;
        }

        $item = $this->socialLoginStateCache->getItem(self::modeKey($oauthState));

        return NativeAuthCallback::fromQueryValue($item->isHit() ? $item->get() : null);
    }

    /** `begin` asked this challenge's shell for the https callback (a later scheme start = the shell's fallback). */
    public function rememberHttpsOffer(string $challenge): void
    {
        $item = $this->socialLoginStateCache->getItem(self::offerKey($challenge));
        $item->set(true);
        $item->expiresAfter(self::FLOW_TTL_SECONDS);

        $this->socialLoginStateCache->save($item);
    }

    public function wasOfferedHttps(string $challenge): bool
    {
        return $this->socialLoginStateCache->getItem(self::offerKey($challenge))->isHit();
    }

    private static function modeKey(string $oauthState): string
    {
        return 'native_auth_mode_' . hash('sha256', $oauthState);
    }

    private static function offerKey(string $challenge): string
    {
        return 'native_auth_offer_' . hash('sha256', $challenge);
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

    private static function confirmationKey(string $id): string
    {
        return 'native_auth_confirmation_' . hash('sha256', $id);
    }
}
