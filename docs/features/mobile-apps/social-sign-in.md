# Social sign-in in the apps (D8)

Status: built on branch `mobile-apps` (2026-12-02); confirmation page added the same day after the branch review (B2);
verified https callback on branch `mobile-links` (2026-12-02, V1-PLAN.md WP16 MUST - see "Verified https callback"). Decision of record: [README.md](README.md) D8. Web social login it
builds on: `docs/features/auth-hardening/README.md` (rules 1-5, cache-backed OAuth state, rule-4 interstitial).

## Problem

Google refuses OAuth inside an embedded WebView (`403 disallowed_useragent`), Facebook too, and Apple guideline 4.8
wants Sign in with Apple wherever other social logins are offered. The apps are Hotwire Native WebViews, so the web
buttons cannot work there. The provider flow has to run in the **system authentication session** (iOS
`ASWebAuthenticationSession`, Android Auth Tab / Custom Tabs), and the sign-in it proves has to be handed to the app's
WebView, where the session that matters lives.

## Flow

```
 App WebView (login / register page)        Native shell                System browser session           Provider
 ─────────────────────────────────────      ─────────────────           ──────────────────────           ────────
 tap "Continue with Google"
 ① POST /native/auth/google/begin ─────►  server: verifier V (random), Set-Cookie V (HttpOnly, SameSite=Strict, 10 min)
   ◄── {challenge: C = b64url(sha256(V))}
 ② bridge "social-sign-in" start
   {provider, challenge C, returnPath} ──►  builds its OWN URL from an
                                            allowlist: <base>/native/auth/google/start?challenge=C&return=R
                                            opens the auth session ──────► ③ GET /native/auth/google/start
                                                                           mints OAuth state (cache, 10 min):
                                                                           intent=NativeHandoff, challenge C, return R
                                                                           302 ──────────────────────────────► consent
                                                                           ④ /login/social/google/callback ◄── code+state
                                                                           (the SAME callback URL as the web)
                                                                           authenticators skip it (intent ≠ Login),
                                                                           SocialLoginCallbackController → native branch:
                                                                           code exchange + rules 1-4 (no browser login)
                                                                           pending P (cache, 5 min, single-use) =
                                                                             {login: userId | register: parked token,
                                                                              challenge C, provider, return R, nonce N,
                                                                              name / masked e-mail to show}
                                                                           303 /native/auth/google/confirm
                                                                             + Set-Cookie msp_native_confirm (id of P,
                                                                               HttpOnly, SameSite=Lax)
                                                                           failures: 303 straight to the scheme,
                                                                             ?error=<reason>&provider=google
                                                                           ④b our confirmation page: "Sign in to the
                                                                           MySpeedPuzzling app with this account?"
                                                                           <name, ja•••@gmail.com>  [Continue] Cancel
                                                                           POST Continue {N} + cookie → P consumed,
                                                                           hand-off H (cache, 2 min) minted only now =
                                                                             {P's account, challenge C, provider,
                                                                              return R, expiresAt}
                                            ◄── 303 com.myspeedpuzzling.app:/native-auth?token=T  (T = 256-bit random,
                                                 cache key = sha256(T))      Cancel: ?error=provider_cancelled
 ⑤ bridge reply {token T} / {error} / {cancelled}
 ⑥ Turbo form POST /native/auth/complete {provider, token T, return} + cookie V   (always answered with a 303)
   server: H by sha256(T), unexpired, sha256(V) == C, then consume H, clear cookie V
   login:    Security::login (provider authenticator, remember-me, session migration, audit "social:google")
             → 303 ReturnUrl R | my profile
   register: → 303 /register/social?token=…  (the existing rule-4 interstitial, now inside the WebView)
   failure:  → 303 /login?return=R with the web's own SocialLoginFailureReason message (session auth error)
 ⑦ Turbo follows the redirect chain and the shell gets the FINAL URL proposed - the same path as the password form
   (e.g. a return page that redirects to /refresh_historical_location closes the sign-in modal and reloads the tab)
```

`complete` is a form submission, not fetch + `Turbo.visit(location)`, on purpose: visiting a return page that itself
redirects to a historical location made Hotwire Android cold-boot that page in a loop (seen on the emulator,
2026-12-02); a form submission lets Turbo resolve the chain first, exactly as for the password form.

What each piece knows: the **verifier V** lives only in the app's WebView cookie jar (per-app on both platforms, never
shared with the system browser, never in a URL, not readable by JS). The **challenge C** travels in the clear through the
system browser. The **token T** travels through the custom scheme. `complete` needs T **and** V.

### Why the verifier is a WebView cookie, not an app-generated value in the URL (refinement of the brief)

The brief suggested `complete?token=…&verifier=…` with a verifier the native code generates. That stops another app that
grabs T through the custom scheme, but not **session swap / login CSRF**: an attacker runs the flow as *themselves* (any
HTTP client), ends with their own T and V, and gets a victim to open `complete?token=T&verifier=V` (a link in a chat
message inside the app). The server cannot tell that request from the real app, and the victim's app is now signed in to
the attacker's account. Binding to an HttpOnly cookie that only our server sets, in the WebView that started the flow,
closes both: a scheme hijacker has T but not V, a session-swap attacker cannot plant their V in the victim's WebView.
It also keeps crypto out of the native code (the native side only passes C through). If the app process is killed while
the sheet is open, the pending bridge reply is gone with it: the player taps the button again (a fresh begin).

### Confirmation page

The callback no longer answers with the hand-off. It parks what it proved as a **pending confirmation** and sends the
system browser to our own page, `/native/auth/{provider}/confirm` (`NativeAuthConfirmController`,
`templates/native/confirm_sign_in.html.twig`): "Sign in to the MySpeedPuzzling app with this account?" with the
player's name and masked e-mail (rule 4: "Create a MySpeedPuzzling account in the app with this e-mail?" and the masked
address), a **Continue** button and a **Cancel** button styled as a link. Only the Continue POST mints the hand-off token
- with the same two minutes, single use and verifier binding as before - and answers the 303 to the custom scheme.

- **Why** (RFC 8252 §8.6, client impersonation): without it, an app on the phone that starts the flow by itself could
  open our start URL in a Custom Tab, the provider could answer without asking (its user is signed in there already)
  and our callback would redirect to the custom scheme with a token - no click of the player anywhere. The verifier
  binding does not help: the attacker *is* the client that started the flow. Now the sheet stops on our page until the
  player taps Continue, and Google also always shows its account chooser in the apps' flow (`prompt=select_account`,
  `SocialLoginProviders::nativeAuthorizationOptions()`, the web and connect flows unchanged).
- **Binding to the browser:** the pending sign-in lives in the cache (pool of `SocialLoginStateStore`), keyed by sha256
  of a random 256-bit id that only this browser holds in the HttpOnly cookie `msp_native_confirm` (`__Host-` on https),
  5 minutes, single-use. **SameSite=Lax**, not Strict: the browser arrives through a redirect chain that started at the
  provider, and a Strict cookie set on that chain would be withheld from the page itself. No Symfony session: Apple's
  callback is a cross-site POST, a session cookie would not come with it and a new session would replace the browser's
  web session.
- **CSRF:** a synchronizer token - a random nonce stored with the pending sign-in, rendered as a hidden field, compared
  with `hash_equals` - plus the cookie. It does not depend on Origin / Referer (auth sheets may send them differently
  from a tab). Any POST - Continue, Cancel, a wrong or missing nonce - uses the pending sign-in up: a second Continue
  mints nothing. A POST without the cookie (another browser, a cross-site form) finds nothing.
- **The page:** standalone (the site's stylesheet, the logo, a card - no `app.js`, no Turbo: a fetch-based submission
  could not follow the 303 to the custom scheme; no header, footer or analytics in the sheet), `no-store`,
  `noindex`, `frame-ancestors 'none'` + `X-Frame-Options: DENY` (no click-jacking of Continue), 6 locales
  (`native_app.confirm_sign_in.*`, locale negotiated like every auth page).
- **Failures** (provider error, rule-3 refusal, …) still go straight to the scheme - they carry no token.
- **Not verified on a device yet:** the POST → 303 → custom scheme hop in ASWebAuthenticationSession and the Auth Tab /
  Custom Tab (a real provider round trip is not possible locally; STATUS.md "Open").

### Verified https callback

The custom scheme can be claimed by any app on the phone. Shells that can receive a **claimed https URL** get the result
there instead: `https://<site>/native/auth/callback?token=…|error=…` (`NativeAuthCallback::Https`, route
`native_auth_callback`). Only our app can receive it:

- **iOS 17.4+**: `ASWebAuthenticationSession(url:callback: .https(host: <base host>, path: "/native/auth/callback"))`.
  Apple allows an https callback only for a host associated with the app as **web credentials** domain
  (`webcredentials:` in `MySpeedPuzzling.entitlements`, `webcredentials.apps` in
  `/.well-known/apple-app-site-association` - [links-and-quick-actions.md](links-and-quick-actions.md)). The session
  catches the URL before it loads. A session that cannot start, or ends with an error other than the player's cancel,
  starts over once with the custom scheme. What iOS does when the association is missing is not known without a device:
  if it simply shows our callback page, the player closes the sheet (= cancelled) - then the kill switch below helps.
- **Android with Auth Tab** (`CustomTabsClient.isAuthTabSupported()` for the default browser, Chrome 137+):
  `AuthTabIntent.launch(launcher, url, host, "/native/auth/callback")`. Chrome hands the redirect to the Auth Tab only
  after checking `/.well-known/assetlinks.json` lists this app's signing certificate. If that check fails
  (`RESULT_VERIFICATION_FAILED` / `_TIMED_OUT` - e.g. the Play App Signing fingerprint is not yet in
  `ANDROID_APP_CERT_SHA256`), `NativeSignIn` starts over at once with the custom scheme: the sign-in never gets lost.

**Negotiation**: `begin` answers `{challenge, callback: "https"|"scheme"}` (server switch `NATIVE_AUTH_HTTPS_CALLBACK`,
default on - `docs/features/feature_flags.md`); the page passes `callback` to the shell; the shell adds `callback=https`
to the start URL it builds **only when it can receive it** (iOS 17.4+ / Auth Tab, an https base URL). The start route
stores the mode in `OauthFlowState::$nativeCallback`, the callback copies it into the pending confirmation, and **every
exit uses it** (`NativeAuthAppRedirect`): the token after Continue, Cancel, provider errors, rule-3 refusals, the
rate-limit exit of `start`. The confirmation page's form and the callback's redirect to it carry `?callback=` only for the
one exit with nothing stored (the pending sign-in expired or used - it carries no token); a token always goes where the
stored pending sign-in says, never where the URL says. No flag = `Scheme` - old binaries unchanged.

**The page at the https callback**: if a browser does not hand the URL to the app (no association, a copied URL), it
shows "Signing in did not reach the app - go back and try again" (200, `no-store`, `Referrer-Policy: no-referrer`,
`noindex`, standalone, the token never echoed). It never forwards anywhere: forwarding to the custom scheme would hand the
token to whichever app claims it.

**The confirmation page stays in both modes**: in scheme mode it is the defence against client impersonation (below);
in https mode it costs one tap and is kept until the scheme mode can be switched off (then it can go for https flows).

### Registration (rule 4)

The resolver parks the provider profile and throws `SocialRegistrationRequired`. The native branch turns that into a
hand-off of kind *register* carrying the parked registration token; `complete` answers with
`/register/social?token=…`, so the existing interstitial (terms, newsletter, "I already have an account → sign in and
connect") runs unchanged **inside the WebView**, where its cookies (session, the link browser-binding nonce) belong. The
parked token is only revealed after the cookie binding held. Chosen over running the interstitial in the system browser:
there it would need a second hand-off after the POST, and "I already have an account" would sign the *browser* in.

### Already signed in

`complete` never switches accounts: when the WebView is already signed in it burns the hand-off and answers with the
return location (the buttons are only shown on the sign-in pages, which signed-in players do not see).

## Endpoints

| Route | Where | Method | Guard |
|---|---|---|---|
| `native_auth_begin` `/native/auth/{provider}/begin` | WebView | POST, JSON | app user agent only (404 otherwise), provider available, rate limit `native_auth_ip` |
| `native_auth_start` `/native/auth/{provider}/start` | system browser | GET | provider available, challenge format, rate limit `native_auth_ip` (over it: 303 to the scheme with `provider_error`, the sheet closes with a message), `return` → `ReturnUrl::tryFrom()`; Google with `prompt=select_account` |
| `social_login_callback` (existing) | system browser | GET/POST | state (single-use), intent `NativeHandoff` |
| `native_auth_confirm` `/native/auth/{provider}/confirm` | system browser | GET (page) / POST (Continue, Cancel) | pending sign-in by the `msp_native_confirm` cookie, form nonce, single-use; mints the hand-off only on Continue |
| `native_auth_complete` `/native/auth/complete` | WebView | POST (Turbo form), always 303 | app user agent only, rate limit `native_auth_complete_ip`, hand-off + cookie binding |
| `native_auth_callback` `/native/auth/callback` | system browser (normally never reached - the sheet catches it) | GET | page only: "go back to the app", no forward, no token echoed |

All `no-store`, under `/native/` (robots.txt disallows it), `_auth_page` (locale negotiation of the auth funnel).
Custom scheme: `com.myspeedpuzzling.app` (the app id, reverse-DNS as RFC 8252 §7.1 recommends), callback
`com.myspeedpuzzling.app:/native-auth`. Claimed https callback: `https://<site>/native/auth/callback`.

## Old app versions

The web side shows the native buttons only when the shell advertises the bridge component **`social-sign-in`** (the user
agent carries `bridge-components: [… social-sign-in …]`, read server-side by `PlatformDetector::hasBridgeComponent()` /
Twig `native_bridge_component()`). A shell without it keeps the stop-gap: no social buttons in the apps. `begin` and
`complete` are useless without the component, so no old binary can reach a dead end.

## Native pieces

- **iOS** (`ios/MySpeedPuzzling/SocialSignInComponent.swift`): `BridgeComponent` "social-sign-in"; validates provider
  (allowlist) and challenge (`^[A-Za-z0-9_-]{43}$`), builds the start URL from `Environment.baseURL`, runs
  `ASWebAuthenticationSession(callbackURLScheme: "com.myspeedpuzzling.app")` with
  `prefersEphemeralWebBrowserSession = false` (Safari's cookies: often already signed in to Google); on iOS 17.4+ and
  when the page asks for it, `.https(host:path:)` instead (above). The scheme is
  **not** registered in `CFBundleURLTypes`: the session intercepts it on its own, and a registration would only let any web
  page or app open us with it.
- **Android** (`SocialSignInComponent.kt`, `NativeSignIn.kt`, `MainActivity`): Auth Tab (`androidx.browser` 1.9
  `AuthTabIntent`, Chrome 137+) - the result returns to the launching activity only; with the https callback (above)
  the redirect itself is verified for this app. Older browsers fall back to a Custom Tab; then the redirect arrives through an intent filter on `MainActivity`
  (`com.myspeedpuzzling.app:/native-auth`) and is accepted only while a sign-in is pending. The launcher is registered when
  `MainActivity` is constructed (Activity Result API rule), and `MainActivity` is `singleTask`: a `singleInstance`
  activity gets no activity results (the tab runs in another task, the result is an instant cancel), and the Auth Tab
  answers only through that result. "Cancelled" is decided when the activity is back in front with nothing delivered.
- Both reply `{token}` / `{error, provider}` / `{cancelled: true}` to the web component; the web side does the rest.

## Threat model

| Threat | Defence |
|---|---|
| **Token theft by another app** (Android Custom Tab fallback: any app can register the scheme; iOS: none, the session owns the scheme) | T alone is useless: `complete` also needs the HttpOnly cookie V from our app's WebView cookie jar. Auth Tab (primary on Android) returns the result to our activity only; in https mode the redirect URL itself can only be received by our app (verified association). |
| **Scheme hijack** (malicious app registers `com.myspeedpuzzling.app`) | Same as above. Unsolicited callbacks (no pending sign-in) are ignored by both shells. |
| **Session swap / login CSRF** (attacker's own T+V pushed to a victim) | V is an HttpOnly, SameSite=Strict cookie set only by `begin` in the victim's own WebView; `__Host-` prefix on https (no subdomain can plant it). A link cannot carry it. `complete` is a POST from our page, never a GET. |
| **Replay** | Hand-off single-use (consumed on success), 2 min TTL (cache TTL + `expiresAt` against the app clock), OAuth state single-use (10 min). Cache consume is get-then-delete, not atomic: two concurrent completes need the same V, i.e. the same WebView - a self-race, harmless. A wrong V does not consume (a hijacker cannot burn the real app's token). |
| **Brute force of T** | 256-bit random, stored only as sha256 key; rate limits on begin/start (`native_auth_ip`) and complete (`native_auth_complete_ip`). |
| **Open redirect** | `return` validated by `ReturnUrl::tryFrom()` at start (before it enters the state) and again at complete (point of use). Native opens only its own base URL with an allowlisted provider - never a URL from page JS. Error codes from the scheme are mapped with `SocialLoginFailureReason::tryFrom()`, never echoed. |
| **CSRF on begin** | Can only rotate the victim's own V (aborts an in-flight sign-in), reveals nothing cross-origin. |
| **Account-linking rules** | Unchanged: the native branch calls the same `SocialAccountResolver` (rules 1-4, rule-3 refusals with the same generic messages and audit codes). |
| **Malicious app on the device starts its own flow** (RFC 8252 §8.6, client impersonation: it calls `begin` itself, holds its own V and C, opens our start URL in a Custom Tab; the provider answers silently for the player signed in there; the scheme redirect reaches the attacker, who completes with its own V) | **Our confirmation page** (above): no token exists until the player taps Continue on our page in the sheet, which names the account; Google always shows its account chooser in this flow (`prompt=select_account`). On iOS the system prompt also names the app that asks. **Claimed https callback** (built 2026-12-02, "Verified https callback" above): a flow in https mode delivers T to a URL only our app can receive - a malicious app that starts such a flow gets nothing (the token lands in our app, which has no pending sign-in, and it is bound to the attacker's V anyway); on iOS an app can use an `.https` callback only for its own associated domains. **Remaining risk - the downgrade**: while the server accepts scheme mode (old binaries, iOS < 17.4, Android without Auth Tab) a malicious app can start a flow *without* `callback=https` and still needs the player's Continue on our confirmation page, which names the account. Closing it completely = refusing scheme mode on the server once no supported shell needs it (a decision for Jan: it would end social sign-in on iOS 17.0-17.3 and on Android phones whose browser has no Auth Tab). |
| **CSRF / click-jacking on the confirmation page** | Continue needs the HttpOnly cookie of the browser that came back from the provider and the page's nonce (synchronizer token); never framed (`frame-ancestors 'none'`, `X-Frame-Options: DENY`). |
| **Logging in the system browser** | Never happens: the native branch does not authenticate the browser; the start route does not bail out when Safari happens to hold a web session. |

## Failure paths

- Sheet closed by the user → native `{cancelled}` → back on /login: "You cancelled signing in with Google. Nothing was
  changed."
- Provider error / cancel at the provider / code exchange failure / provider outage / rule-3 refusal / no e-mail →
  callback 303 to `…:/native-auth?error=<SocialLoginFailureReason>&provider=…` → the same copy as on the web login page.
  Failures are audited (`login_failure`, `social:<provider>`, `metadata.native = true`) like the web ones.
- Expired/unknown token, missing cookie, verifier mismatch → "Signing in with Google took too long or was opened twice.
  Please try again." (`state_invalid`); a mismatch is logged at info.
- `begin` unreachable (offline) → a message above the buttons (`auth.social.native_failed`), buttons usable again.
- Every path ends back on the sign-in page with a message and the buttons usable again - no dead end. An OAuth state
  that expired while the user sat at the provider (10 min) cannot be told apart from a web one: the sheet shows the web
  login page with "took too long" and the user closes it (→ "cancelled" in the app).

## Provider consoles

**No change needed**: the system browser uses the existing web callback URLs `/login/social/{provider}/callback`.

## Not covered (follow-ups)

- A new player (rule 4) lands on the registration welcome page after the interstitial, not on the `return` page - the
  same as on the web (the parked registration carries no return URL).
- Android debug (`.debug`) and release builds on one device claim the same scheme; only the Custom Tab fallback can
  then show a chooser (the Auth Tab returns to the launching app).

- "Connect" buttons in edit-profile (link flow, rule 5) in the apps: still the web flow → hidden in the apps.
- Native Sign in with Apple sheet (`ASAuthorizationAppleIDProvider`) instead of Apple's web flow: needs the app id as an
  id_token audience; later.
- ~~Universal links / App Links for the e-mailed sign-in link (D8 second half)~~ - built on `mobile-links`
  ([links-and-quick-actions.md](links-and-quick-actions.md)).
- Refusing scheme mode on the server (the downgrade above) once the https callback is device-verified and the
  supported-shell question is decided.
