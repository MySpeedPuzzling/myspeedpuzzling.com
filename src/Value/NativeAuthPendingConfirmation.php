<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a social sign-in started by one of the apps proved in the system browser, waiting for the player's own click on
 * our confirmation page before it becomes a hand-off token (docs/features/mobile-apps/social-sign-in.md, "Confirmation
 * page"). Kept in the cache under the hash of a random id that only the system browser holds (an HttpOnly cookie), for
 * a few minutes, single-use.
 *
 * Without this step an app on the phone that starts the flow itself could open our start URL, let the provider answer
 * without asking (already signed in there) and receive the hand-off through the custom scheme - no click of the player
 * anywhere (RFC 8252 §8.6, client impersonation). The token is minted only by the Continue POST.
 *
 * `csrfNonce` is the confirmation form's synchronizer token: rendered into the page, compared on the POST. It does not
 * depend on the Origin / Referer headers, which an auth sheet may send differently from a browser tab.
 */
final readonly class NativeAuthPendingConfirmation
{
    public function __construct(
        public OauthProvider $provider,
        public string $challenge,
        public \DateTimeImmutable $expiresAt,
        public string $csrfNonce,
        public null|string $userId = null,
        public null|string $registrationToken = null,
        // Validated by ReturnUrl at the start route, validated again at complete (the point of use)
        public null|string $returnUrl = null,
        // What the page shows, so the player sees which account the app is about to get
        public null|string $displayName = null,
        public null|string $maskedEmail = null,
        // How the confirmation page hands the result to the app (`?? Scheme` for a payload cached before the field)
        public null|NativeAuthCallback $callback = null,
    ) {
        if (($userId === null) === ($registrationToken === null)) {
            throw new \InvalidArgumentException('A pending native sign-in carries either an account or a parked registration.');
        }
    }

    public function toHandoff(\DateTimeImmutable $expiresAt): NativeAuthHandoff
    {
        return new NativeAuthHandoff(
            provider: $this->provider,
            challenge: $this->challenge,
            expiresAt: $expiresAt,
            userId: $this->userId,
            registrationToken: $this->registrationToken,
            returnUrl: $this->returnUrl,
            callback: $this->callback,
        );
    }

    /**
     * "jan@example.com" → "ja•••@example.com": enough for the owner to recognise the address, not the whole of it.
     */
    public static function maskEmail(null|string $email): null|string
    {
        if ($email === null || !str_contains($email, '@')) {
            return null;
        }

        $at = (int) strrpos($email, '@');
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);

        if ($local === '' || $domain === '') {
            return null;
        }

        $visible = mb_strlen($local) <= 3 ? mb_substr($local, 0, 1) : mb_substr($local, 0, 2);

        return $visible . '•••@' . $domain;
    }
}
