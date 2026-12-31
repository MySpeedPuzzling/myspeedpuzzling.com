<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\AppleLoginAuthenticator;
use SpeedPuzzling\Web\Security\LoginEntryPoint;
use SpeedPuzzling\Web\Security\FacebookLoginAuthenticator;
use SpeedPuzzling\Web\Security\GoogleLoginAuthenticator;
use SpeedPuzzling\Web\Security\InternalApiAuthenticator;
use SpeedPuzzling\Web\Security\LoginFormAuthenticator;
use SpeedPuzzling\Web\Security\MicrosoftLoginAuthenticator;
use SpeedPuzzling\Web\Security\NativeWidgetTokenAuthenticator;
use SpeedPuzzling\Web\Security\LoginLinkFailureHandler;
use SpeedPuzzling\Web\Security\LoginLinkSuccessHandler;
use SpeedPuzzling\Web\Security\OAuth2User;
use SpeedPuzzling\Web\Security\OAuth2UserProvider;
use SpeedPuzzling\Web\Security\PatAuthenticator;
use SpeedPuzzling\Web\Security\PatUser;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Security\SignInCodeAuthenticator;
use SpeedPuzzling\Web\Security\SuspiciousResultsVoter;
use SpeedPuzzling\Web\Security\UserAccountProvider;
use SpeedPuzzling\Web\Value\OAuth2Scope;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;

return App::config([
    'security' => [
        'password_hashers' => [
            // Explicit argon2id ('auto' would pick bcrypt); migrate_from transparently
            // re-hashes imported Auth0 bcrypt ($2b$) hashes on first successful login
            \SpeedPuzzling\Web\Entity\UserAccount::class => [
                'algorithm' => 'argon2id',
                'migrate_from' => ['bcrypt'],
            ],
        ],
        'providers' => [
            'user_account_provider' => [
                'id' => UserAccountProvider::class,
            ],
            'oauth2_provider' => [
                'id' => OAuth2UserProvider::class,
            ],
            // Required by Symfony because the internal_api firewall must declare a provider,
            // but never actually invoked: InternalApiAuthenticator returns a SelfValidatingPassport
            // whose UserBadge closure produces the user inline. Kept as a dedicated dummy provider
            // so the config reads honestly — this firewall has its own user universe.
            'internal_api_provider' => [
                'memory' => [
                    'users' => [
                        InternalApiAuthenticator::USER_IDENTIFIER => [
                            'roles' => [InternalApiAuthenticator::ROLE],
                        ],
                        // INTERNAL_API_AI_TOKEN - the authenticator lets it in under /internal-api/ai/* only
                        InternalApiAuthenticator::AI_USER_IDENTIFIER => [
                            'roles' => [InternalApiAuthenticator::ROLE],
                        ],
                        // INTERNAL_API_VISION_TOKEN - the authenticator lets it in on VISION_ROUTES only
                        InternalApiAuthenticator::VISION_USER_IDENTIFIER => [
                            'roles' => [InternalApiAuthenticator::ROLE],
                        ],
                    ],
                ],
            ],
        ],
        'firewalls' => [
            'dev' => [
                'pattern' => '^/(_(profiler|wdt)|css|images|js)/',
                'security' => false,
            ],
            'stateless' => [
                // /-/asset-load-failure, /-/stale-document: sendBeacon telemetry from broken
                // clients - beacons carry no cookies-worth of context and must never start a session.
                // /api/v0/wjpf-pairing: server-to-server call from worldjigsawpuzzle.org,
                // authenticated by its own static token in the request - no user, no session.
                // /webhooks/app-store, /webhooks/google-play: the stores' in-app billing notifications (H §12.1), server
                // to server - Apple's JWS signature / Google's Pub/Sub OIDC token is the authentication.
                // /webhook/apple-sign-in: Sign in with Apple server-to-server notifications,
                // authenticated by Apple's signature on the posted token.
                // /-/time: the server's time for the clock sync of the online competitions' pages
                // (docs/features/online-competitions/README.md §5.2) - asked several times per page load.
                // /-/competitor-heartbeat: a competitor page's heartbeat while their round runs (reliability hardening T2,
                // CompetitorHeartbeatController) - a signed token in the body is the access right, no user, no session.
                // /{locale}/live-results-shell, /zadavani-vysledku-shell: the live result entry page's offline copy
                // (LiveResultsShellController) - the same for everybody, kept by the service worker; it must never carry
                // a cookie or anything of the person who fetched it. /puzzle-chess-copy (PuzzleChessCopyController): the same.
                // /display/{token}/state, /display/{token}/design (+ the page /display/{token}, D4): a competition display's
                // token in the path is the access right (D-displays-overlays.md §9.1) - no viewer, so nothing in the answer depends
                // on who opened the link (no blocklist, no allow list), and it never starts a session or sets a cookie.
                // /analytics-studio/{roundId}/state|analytics|predictions|round-predictions|entrant/{entryId}: the analytics studio's JSON
                // (docs/features/competitions-management/analytics-studio.md §1.3) - no viewer by construction, so every
                // answer is the same for everybody and can be cached per round (no blocklist, no allow list). NOT
                // /analytics-studio/{roundId}/staff-state (FU-ST): it stays on the main firewall - the session tells the event's staff.
                // /api/competition-standings/{standingId}: a published standing's public JSON (public_standing_state,
                // competition toolkit v2 S1) - the guest snapshot, the same for everybody (no blocklist, no allow list).
                // /embed/standing/{standingId}(/{locale}): a published standing as an <iframe> page for organisers' websites
                // (StandingEmbedController, real events L3) - the same for everybody, never a session or a cookie.
                // /api/leagues/{leagueId} and /embed/league/{leagueId}(/{locale}): a public league's JSON and <iframe> page
                // (leagues PUB, PublicLeagueStateController / LeagueEmbedController) - the guest view, the same for everybody.
                // /program/{token}(/state|/people|/key): the Broadcast's program page for OBS (OnlineProgram*Controller) - the
                // token in the path is the access right, never a session or a cookie.
                // /broadcast-seat/{token}(/state|/people|/key): a commentator seat's page by link (OnlineBroadcastSeat*Controller) - the same.
                // /native/widget/community_v1.json: the apps' home-screen widget snapshot (docs/features/mobile-apps/widget.md) -
                // public, shared-cached, the same for everybody: it must never refresh a signed-in visitor's session cookie.
                'pattern' => '^(/native/widget/community_v1\\.json$|/api/competition-standings/[0-9a-fA-F-]{36}$|/embed/standing/[0-9a-fA-F-]{36}(/(en|cs|es|ja|fr|de))?$|/api/leagues/[0-9a-fA-F-]{36}$|/embed/league/[0-9a-fA-F-]{36}(/(en|cs|es|ja|fr|de))?$|/(en|es|ja|fr|de)/live-results-shell$|/analytics-studio/[0-9a-fA-F-]{36}/(state|analytics|predictions|round-predictions|entrant/[0-9a-fA-F-]{36})$|/display/[1-9A-HJ-NP-Za-km-z]{22}(/state|/design)?$|/program/[A-Za-z0-9_-]{43}(/state|/people|/key)?$|/broadcast-seat/[A-Za-z0-9_-]{43}(/state|/people|/key)?$|/zadavani-vysledku-shell$|/((en|es|ja|fr|de)/)?puzzle-chess-copy$|/-/health-check|/-/asset-load-failure$|/-/stale-document$|/-/time$|/-/competitor-heartbeat$|/media/cache|/sitemap|/api/v0/wjpf-pairing$|/webhook/apple-sign-in$|/webhooks/app-store$|/webhooks/google-play$)',
                'stateless' => true,
                'security' => false,
            ],
            // The participant API of online competitions (docs/features/online-competitions/contracts/phase-1.md §6):
            // the personal link's token in the path is the access right - no session, no user, never a cookie (an
            // anonymous participant has no account). The controllers resolve the token themselves (OnlineAccess),
            // answer JSON only and rate-limit per token; the signed-in connect stays on `main`.
            'compete_api' => [
                'pattern' => '^/api/compete/',
                'stateless' => true,
                'security' => false,
            ],
            // The system browser redeeming a one-time ticket of the apps (NativeBrowserTicketController,
            // docs/features/mobile-apps/native-chrome.md WP13): never a session, nothing remembered - the controller
            // acts as the ticket's player for that one request only. /native/browser/open only redirects.
            'native_browser' => [
                'pattern' => '^/native/browser/',
                'stateless' => true,
                'security' => false,
            ],
            // The iPhone app itself telling a lock screen card's token (TakeLiveCardTokenController): no cookies, its own secret
            'live_card_token' => [
                'pattern' => '^/native/live-card/token$',
                'stateless' => true,
                'security' => false,
            ],
            'api' => [
                'pattern' => '^/api/v1/',
                'stateless' => true,
                'provider' => 'oauth2_provider',
                'oauth2' => true,
                'custom_authenticators' => [PatAuthenticator::class],
            ],
            'internal_api' => [
                'pattern' => '^/internal-api/',
                'stateless' => true,
                'provider' => 'internal_api_provider',
                'custom_authenticators' => [InternalApiAuthenticator::class],
            ],
            // The Android app's personal home-screen widget (docs/features/mobile-apps/widget.md "Personal widget"): its
            // read-only token only, no session, nothing remembered - a NativeWidgetUser (an ApiUser, so the blocklist
            // and private profiles apply as on the player's own pages). The provider is never asked: the authenticator
            // builds the user, and a stateless firewall refreshes nobody.
            'native_widget' => [
                'pattern' => '^/native/widget/me_v1\\.json$',
                'stateless' => true,
                'provider' => 'user_account_provider',
                'custom_authenticators' => [NativeWidgetTokenAuthenticator::class],
            ],
            'main' => [
                'pattern' => '^/',
                'lazy' => true,
                'provider' => 'user_account_provider',
                // LoginFormAuthenticator only supports POST /login. The social
                // authenticators (auth hardening PR 2) claim only their own
                // /login/social/{provider}/callback with a login-intent state;
                // per-provider feature flags gate them inside supports().
                'custom_authenticators' => [
                    LoginFormAuthenticator::class,
                    GoogleLoginAuthenticator::class,
                    MicrosoftLoginAuthenticator::class,
                    FacebookLoginAuthenticator::class,
                    AppleLoginAuthenticator::class,
                    // The 6-digit code from the sign-in e-mail: claims only
                    // POST /verify-code (auth UX redesign phase 2)
                    SignInCodeAuthenticator::class,
                ],
                // Magic sign-in link (D6): the rescue for anyone without a usable
                // password - forgotten, or filed by a password manager under the old
                // Auth0 sign-in domain. Single-use is added by SingleUseLoginLinkHandler
                // (D18), which decorates the handler this factory registers - Symfony's
                // own max_uses needs a PSR-6 pool and cannot express "issued by us".
                'login_link' => [
                    'check_route' => 'sign_in_link_check',
                    // Only a POST signs in. Mail providers fetch links before (Gmail
                    // pre-fetch) or at the moment (Outlook Safe Links "time of click")
                    // the reader clicks them; with GET sign-in that fetch consumed the
                    // single-use link and the person behind it was told it was already
                    // used (26 accounts in the 30 days before 2026-09-11, all Microsoft
                    // mailboxes). GET on the check route now renders a self-submitting
                    // form carrying the link parameters (SignInLinkCheckController);
                    // scanners fetch with bare HTTP clients and submit no forms. Second
                    // layer for any scanner that does: SingleUseLoginLinkHandler keeps
                    // a link usable for signInLinkReuseGraceSeconds after its first use.
                    'check_post_only' => true,
                    // The link dies when the address it was sent to changes, when the
                    // password changes (a reset must not leave older links usable), and
                    // with a sign-out (UserAccount::getRememberMeSignatureSecret() = the
                    // password hash + the sign-out generation): a held copy of a used
                    // link (the apps re-request a tapped link, the scanner grace window
                    // keeps it usable for a minute) must not sign a just-signed-out
                    // player back in. Generation 0 = exactly the password, so links
                    // already in mailboxes when the generation came kept working.
                    // Since Symfony 8.2 the link's signature carries the purpose
                    // "login_link" (its own key): links sent in the 30 minutes before
                    // the 8.2 deploy were refused once (the remember-me cookies keep
                    // their 8.1 signature - RememberMeSignatureWithoutPurposePass).
                    'signature_properties' => ['email', 'rememberMeSignatureSecret'],
                    'lifetime' => '%signInLinkLifetimeSeconds%',
                    'success_handler' => LoginLinkSuccessHandler::class,
                    'failure_handler' => LoginLinkFailureHandler::class,
                ],
                // Always-on sliding 30-day login, no "remember me" checkbox: every
                // successful sign-in (password, social, magic link) mints a signed
                // cookie, and SignatureRememberMeHandler re-issues it with a fresh
                // 30-day window each time it is consumed - an active user is never
                // signed out, an idle one after 30 days. The handler inherits this
                // firewall's provider, so a cookie for a deleted account degrades to
                // "invalid cookie, stay anonymous" (UserNotFoundException).
                'remember_me' => [
                    // 30 days. Shared with the session cookie and the session row
                    // (config/services.php) - SlidingLoginCookiesSubscriber renews
                    // them together, so they have to be the same number.
                    'lifetime' => '%loginLifetimeSeconds%',
                    // No checkbox in the login form - being kept signed in is the
                    // default for everyone (product decision, 2026-08-01)
                    'always_remember_me' => true,
                    // Signature-based (no token table): the cookie dies when the
                    // password or the address it belongs to changes, so a password
                    // reset or email change signs every device out. Null passwords
                    // (social-only accounts) hash as '' - supported by SignatureHasher.
                    // rememberMeSignatureSecret = the password hash + the sign-out
                    // generation (UserAccount::getRememberMeSignatureSecret()): every
                    // sign-out bumps it (RevokeRememberMeOnSignOutSubscriber), so no
                    // copy of a cookie minted before the sign-out - a request still in
                    // flight, a held badge poll - can sign the player back in. While
                    // the generation is 0 it is exactly the password, so the cookies
                    // signed with ['email', 'password'] before it existed stay valid.
                    // Never add a third entry: it would change every cookie's hash
                    // and sign everybody out (RememberMeTest::testACookieSignedBeforeTheSignOutGenerationExistedStillSignsIn).
                    'signature_properties' => ['email', 'rememberMeSignatureSecret'],
                    // 'auto' = secure whenever the request is HTTPS, matching the
                    // session cookie. Hard true would silently disable remember-me on
                    // plain-HTTP dev and in the functional test client.
                    'secure' => 'auto',
                    'samesite' => 'lax',
                    'httponly' => true,
                    'path' => '/',
                ],
                // Deliberately NO firewall-level login_throttling: brute-force
                // protection lives inside LoginFormAuthenticator (5/min per email+IP +
                // per-IP limiter, config/packages/rate_limiter.php), where it counts
                // password attempts only.
                'entry_point' => LoginEntryPoint::class,
                'logout' => [
                    'path' => 'logout',
                    'target' => '/',
                ],
            ],
        ],
        'access_control' => [
            [
                'path' => '^/api/docs',
                'roles' => [AuthenticatedVoter::PUBLIC_ACCESS],
            ],
            [
                'path' => '^/internal-api/',
                'roles' => [InternalApiAuthenticator::ROLE],
            ],
            // "Me" endpoints need a user behind the token: a PAT, or an OAuth2
            // token issued through the authorization-code flow. A client_credentials
            // token is authenticated too (as the bundle's ClientCredentialsUser, no
            // roles) so IS_AUTHENTICATED_FULLY let it through to providers that
            // assert an ApiUser - and it died with a 500 instead of this 403.
            [
                'path' => '^/api/v1/me',
                'roles' => [PatUser::ROLE, OAuth2User::ROLE],
            ],
            // The public profile of a player (GET /players/{id}): profile:read, any
            // OAuth2 token - a client_credentials token sees public profile data
            // too. The regex ends at the id segment so it cannot shadow the
            // per-scope rules for /players/{id}/results|statistics|collections.
            [
                'path' => '^/api/v1/players/[^/]+/?$',
                'roles' => [OAuth2Scope::ProfileRead->role()],
            ],
            [
                'path' => '^/api/v1/players/.*/results',
                'roles' => [OAuth2Scope::ResultsRead->role()],
            ],
            [
                'path' => '^/api/v1/players/.*/statistics',
                'roles' => [OAuth2Scope::StatisticsRead->role()],
            ],
            [
                'path' => '^/api/v1/players/.*/collections',
                'roles' => [OAuth2Scope::CollectionsRead->role()],
            ],
            // The puzzle library (summary, wishlist, unsolved puzzles, lend/borrow,
            // sell/swap) is collections:read - "read the puzzle library"; the owner's
            // visibility settings are applied inside the providers, never as 403.
            [
                'path' => '^/api/v1/players/.*/(library|wishlist|unsolved-puzzles|lend-borrow|sell-swap)',
                'roles' => [OAuth2Scope::CollectionsRead->role()],
            ],
            // Competition management (docs/features/api/README.md "Competition management"): a user behind the token,
            // like /me - a client_credentials token is refused here with a 403, before any id is looked at. The
            // operations add the competitions:write scope (or a PAT) and the organiser check (404). Must stay above
            // ^/api/v1/competitions - the first matching rule wins.
            [
                'path' => '^/api/v1/competitions/[^/]+/manage',
                'roles' => [PatUser::ROLE, OAuth2User::ROLE],
            ],
            [
                'path' => '^/api/v1/competitions',
                'roles' => [AuthenticatedVoter::IS_AUTHENTICATED_FULLY],
            ],
            // The puzzle catalog is public data, but never an anonymous API: any
            // valid token (PAT, auth-code, client_credentials) - members-only parts
            // of the response are gated per token owner inside the providers.
            [
                'path' => '^/api/v1/puzzles',
                'roles' => [AuthenticatedVoter::IS_AUTHENTICATED_FULLY],
            ],
            // Admin access, not merely "signed in": every controller under
            // src/Controller/Admin also carries #[IsGranted(ADMIN_ACCESS)], but a
            // firewall-level rule is what covers the one somebody forgets to
            // annotate. IS_AUTHENTICATED_FULLY would be both weaker (any signed-in
            // visitor passes it) and wrong under always-on remember-me: a visitor
            // signed back in from the 30-day cookie holds a RememberMeToken, which
            // is not "full fledged", so they were sent to /login - and, being
            // signed in already, straight on to my_profile from there.
            // The one corner of /admin open to community moderators as well as admins: the
            // review queues, a puzzle's direct edit and its history (/admin/puzzles/{id}/...).
            // Must stay above ^/admin - the first matching rule wins.
            [
                'path' => '^/admin/puzzle(s/|-((change|merge)-requests|approvals|boxes))',
                'roles' => [PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS],
            ],
            // The artists (docs/features/artists/README.md "Moderator tools") - list, rename, merge, delete for admins
            // and moderators. Must stay above ^/admin as well.
            [
                'path' => '^/admin/artists',
                'roles' => [PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS],
            ],
            // The time verification queue (docs/features/suspicious-time-review.md) - admins and moderators.
            // Must stay above ^/admin as well.
            [
                'path' => '^/admin/time-verification',
                'roles' => [SuspiciousResultsVoter::REVIEW_SUSPICIOUS_TIMES],
            ],
            // "Passed to the team" (docs/features/moderation-escalation.md) - what the moderators were not sure about and
            // what came of it, for admins and moderators. The page only: handing an item back (/admin/escalations/{id}/…)
            // stays admin-only under ^/admin. Must stay above ^/admin as well.
            [
                'path' => '^/admin/escalations$',
                'roles' => [PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS],
            ],
            // Unknown barcodes (docs/features/barcode-scanner/scan-misses.md) - the codes players scanned that found no
            // puzzle, for admins and moderators. Must stay above ^/admin as well.
            [
                'path' => '^/admin/unknown-barcodes$',
                'roles' => [PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS],
            ],
            [
                'path' => '^/admin',
                'roles' => [AdminAccessVoter::ADMIN_ACCESS],
            ],
            [
                'path' => '^/',
                'roles' => [AuthenticatedVoter::PUBLIC_ACCESS],
            ],
        ],
    ],
]);
