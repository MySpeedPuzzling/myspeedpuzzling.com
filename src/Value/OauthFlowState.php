<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Server-side OAuth state payload (cache-backed, single-use). Session storage
 * is not an option: Apple's form_post callback is a cross-site POST that
 * arrives without SameSite=Lax session cookies, and the anonymous start route
 * must not create sessions (#164).
 */
final readonly class OauthFlowState
{
    public function __construct(
        public OauthProvider $provider,
        public OauthFlowIntent $intent,
        public null|string $pkceVerifier = null,
        // Link intent only: the authenticated account the identity attaches to
        public null|string $userId = null,
        // Login intent only: where the visitor was headed before signing in,
        // already validated by ReturnUrl. It rides here rather than in the
        // session for the same reason everything else does - Apple's callback
        // arrives without SameSite=Lax cookies, so a session written at the
        // start of the flow is simply unreadable when the provider comes back.
        public null|string $returnUrl = null,
        // NativeHandoff intent only: the S256 challenge of the verifier cookie in
        // the app's WebView - the hand-off token is bound to it
        public null|string $nativeChallenge = null,
        // NativeHandoff intent only: how the result goes back to the app (claimed https URL or the custom scheme).
        // Read it as `$state->nativeCallback ?? NativeAuthCallback::Scheme`: a state cached before the field
        // existed has it uninitialised
        public null|NativeAuthCallback $nativeCallback = null,
    ) {
    }
}
