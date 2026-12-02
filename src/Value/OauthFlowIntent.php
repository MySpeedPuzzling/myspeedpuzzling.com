<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What an OAuth callback is supposed to do, carried in the server-side state
 * payload: `Login` runs the account-resolution rules 1-4 (per-provider
 * authenticators), `Link` attaches the identity to an already-proven account
 * (rule 5, handled by the callback controller because Apple's cross-site POST
 * arrives without session cookies). `NativeHandoff` is a login started by one
 * of the apps in the system browser: the callback runs rules 1-4 like `Login`,
 * but never signs the browser in - it hands the result to the app's WebView
 * (docs/features/mobile-apps/social-sign-in.md, NativeSocialSignInCallback).
 */
enum OauthFlowIntent: string
{
    case Login = 'login';
    case Link = 'link';
    case NativeHandoff = 'native_handoff';
}
