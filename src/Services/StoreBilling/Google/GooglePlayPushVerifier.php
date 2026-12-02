<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Google;

use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidGooglePlayPush;
use SpeedPuzzling\Web\Exceptions\JwksUnavailable;
use SpeedPuzzling\Web\Services\SocialLogin\CachedJwks;

/**
 * Authenticates a Pub/Sub push (H §12.3, row G7): `Authorization: Bearer <OIDC JWT>` signed by Google - RS256 against
 * Google's published keys, `iss` accounts.google.com, `aud` = the audience configured on our push subscription, `email`
 * = the push service account, `email_verified` true, not expired.
 *
 * Google's keys come through CachedJwks - pool-backed, no instance state (worker mode: nothing to reset): refetched only
 * for an unknown key id, at most once per CachedJwks::REFETCH_INTERVAL_SECONDS, so forged tokens never turn into a flood
 * of requests to Google. firebase/php-jwt's clock is a static, set for the one decode() only.
 *
 * Empty configuration accepts nothing: no audience or service account e-mail = every push is rejected.
 */
final readonly class GooglePlayPushVerifier
{
    public const string JWKS_CACHE_KEY = 'google_pubsub_push_jwks';
    private const string JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    private const array ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function __construct(
        private CachedJwks $jwks,
        private ClockInterface $clock,
        private string $audience,
        private string $serviceAccountEmail,
    ) {
    }

    /**
     * @throws InvalidGooglePlayPush
     */
    public function verify(null|string $authorizationHeader): void
    {
        if ($this->audience === '' || $this->serviceAccountEmail === '') {
            throw new InvalidGooglePlayPush('Google Play push authentication is not configured.');
        }

        if ($authorizationHeader === null || preg_match('/^Bearer\s+(\S+)$/', $authorizationHeader, $matches) !== 1) {
            throw new InvalidGooglePlayPush('No bearer token.');
        }

        $jwt = $matches[1];
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            throw new InvalidGooglePlayPush('Not a JWT.');
        }

        $header = json_decode((string) base64_decode(strtr($segments[0], '-_', '+/'), true), true);
        $unverified = json_decode((string) base64_decode(strtr($segments[1], '-_', '+/'), true), true);

        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256' || !is_string($header['kid'] ?? null) || $header['kid'] === '') {
            throw new InvalidGooglePlayPush('Unexpected token header.');
        }

        // Cheap checks on the unverified claims first - a forged token never makes us fetch Google's keys
        $this->assertClaims(is_array($unverified) ? $unverified : []);

        try {
            $keys = $this->jwks->rs256Keys(self::JWKS_CACHE_KEY, self::JWKS_URL, $header['kid']);
        } catch (JwksUnavailable $exception) {
            throw new InvalidGooglePlayPush('Could not fetch Google keys.', previous: $exception);
        }

        $previousTimestamp = JWT::$timestamp;
        JWT::$timestamp = $this->clock->now()->getTimestamp();

        try {
            $verified = JWT::decode($jwt, $keys);
        } catch (\Throwable $exception) {
            throw new InvalidGooglePlayPush('Token verification failed.', previous: $exception);
        } finally {
            JWT::$timestamp = $previousTimestamp;
        }

        /** @var array<string, mixed> $claims */
        $claims = json_decode((string) json_encode($verified), true);

        if (!is_int($claims['exp'] ?? null)) {
            throw new InvalidGooglePlayPush('Token has no expiry.');
        }

        $this->assertClaims($claims);
    }

    /**
     * @param array<mixed> $claims
     *
     * @throws InvalidGooglePlayPush
     */
    private function assertClaims(array $claims): void
    {
        if (!in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new InvalidGooglePlayPush('Unexpected issuer.');
        }

        if (($claims['aud'] ?? null) !== $this->audience) {
            throw new InvalidGooglePlayPush('Unexpected audience.');
        }

        if (($claims['email'] ?? null) !== $this->serviceAccountEmail) {
            throw new InvalidGooglePlayPush('Unexpected service account.');
        }

        if (($claims['email_verified'] ?? null) !== true) {
            throw new InvalidGooglePlayPush('Service account e-mail not verified.');
        }
    }
}
