# Social sign-in in the apps (D8)

Status: built on branch `mobile-apps` (2026-12-02). Decision of record: [README.md](README.md) D8. Web social login it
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
                                                                           hand-off H (cache, 2 min) =
                                                                             {login: userId | register: parked token,
                                                                              challenge C, provider, return R, expiresAt}
                                            ◄── 303 com.myspeedpuzzling.app:/native-auth?token=T  (T = 256-bit random,
                                                 cache key = sha256(T))      failures: ?error=<reason>&provider=google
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
| `native_auth_start` `/native/auth/{provider}/start` | system browser | GET | provider available, challenge format, rate limit `native_auth_ip`, `return` → `ReturnUrl::tryFrom()` |
| `social_login_callback` (existing) | system browser | GET/POST | state (single-use), intent `NativeHandoff` |
| `native_auth_complete` `/native/auth/complete` | WebView | POST (Turbo form), always 303 | app user agent only, rate limit `native_auth_complete_ip`, hand-off + cookie binding |

All `no-store`, under `/native/` (robots.txt disallows it), `_auth_page` (locale negotiation of the auth funnel).
Custom scheme: `com.myspeedpuzzling.app` (the app id, reverse-DNS as RFC 8252 §7.1 recommends), callback
`com.myspeedpuzzling.app:/native-auth`.

## Old app versions

The web side shows the native buttons only when the shell advertises the bridge component **`social-sign-in`** (the user
agent carries `bridge-components: [… social-sign-in …]`, read server-side by `PlatformDetector::hasBridgeComponent()` /
Twig `native_bridge_component()`). A shell without it keeps the stop-gap: no social buttons in the apps. `begin` and
`complete` are useless without the component, so no old binary can reach a dead end.

## Native pieces

- **iOS** (`ios/MySpeedPuzzling/SocialSignInComponent.swift`): `BridgeComponent` "social-sign-in"; validates provider
  (allowlist) and challenge (`^[A-Za-z0-9_-]{43}$`), builds the start URL from `Environment.baseURL`, runs
  `ASWebAuthenticationSession(callbackURLScheme: "com.myspeedpuzzling.app")` with
  `prefersEphemeralWebBrowserSession = false` (Safari's cookies: often already signed in to Google). The scheme is
  **not** registered in `CFBundleURLTypes`: the session intercepts it on its own, and a registration would only let any web
  page or app open us with it.
- **Android** (`SocialSignInComponent.kt`, `NativeSignIn.kt`, `MainActivity`): Auth Tab (`androidx.browser` 1.9
  `AuthTabIntent`, Chrome 137+) - the result returns to the launching activity only, so no other app can catch the
  redirect. Older browsers fall back to a Custom Tab; then the redirect arrives through an intent filter on `MainActivity`
  (`com.myspeedpuzzling.app:/native-auth`) and is accepted only while a sign-in is pending. The launcher is registered when
  `MainActivity` is constructed (Activity Result API rule), and `MainActivity` is `singleTask`: a `singleInstance`
  activity gets no activity results (the tab runs in another task, the result is an instant cancel), and the Auth Tab
  answers only through that result. "Cancelled" is decided when the activity is back in front with nothing delivered.
- Both reply `{token}` / `{error, provider}` / `{cancelled: true}` to the web component; the web side does the rest.

## Threat model

| Threat | Defence |
|---|---|
| **Token theft by another app** (Android Custom Tab fallback: any app can register the scheme; iOS: none, the session owns the scheme) | T alone is useless: `complete` also needs the HttpOnly cookie V from our app's WebView cookie jar. Auth Tab (primary on Android) returns the result to our activity only. |
| **Scheme hijack** (malicious app registers `com.myspeedpuzzling.app`) | Same as above. Unsolicited callbacks (no pending sign-in) are ignored by both shells. |
| **Session swap / login CSRF** (attacker's own T+V pushed to a victim) | V is an HttpOnly, SameSite=Strict cookie set only by `begin` in the victim's own WebView; `__Host-` prefix on https (no subdomain can plant it). A link cannot carry it. `complete` is a POST from our page, never a GET. |
| **Replay** | Hand-off single-use (consumed on success), 2 min TTL (cache TTL + `expiresAt` against the app clock), OAuth state single-use (10 min). Cache consume is get-then-delete, not atomic: two concurrent completes need the same V, i.e. the same WebView - a self-race, harmless. A wrong V does not consume (a hijacker cannot burn the real app's token). |
| **Brute force of T** | 256-bit random, stored only as sha256 key; rate limits on begin/start (`native_auth_ip`) and complete (`native_auth_complete_ip`). |
| **Open redirect** | `return` validated by `ReturnUrl::tryFrom()` at start (before it enters the state) and again at complete (point of use). Native opens only its own base URL with an allowlisted provider - never a URL from page JS. Error codes from the scheme are mapped with `SocialLoginFailureReason::tryFrom()`, never echoed. |
| **CSRF on begin** | Can only rotate the victim's own V (aborts an in-flight sign-in), reveals nothing cross-origin. |
| **Account-linking rules** | Unchanged: the native branch calls the same `SocialAccountResolver` (rules 1-4, rule-3 refusals with the same generic messages and audit codes). |
| **Malicious app on the device starts its own flow** | Out of scope (RFC 8252 §8.11): such an app could open our start URL itself; on iOS the system prompt names the app that asks to sign in. The hand-off still lands only in the app that holds V. |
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
- Universal links / App Links for the e-mailed sign-in link (D8 second half).
