# Account deletion ("Delete my account")

Self-service, e-mail-confirmed, permanent account deletion. Built 2026-08-18.

## User flow

1. **Settings → Delete account** (`settings_delete_account`; until 2026-12-17 the "Danger zone" at the bottom of Edit profile). Friendly copy,
   two CTAs: *Export my data first* (→ existing `export_puzzler_data` page) and
   *E-mail me the confirmation link* (POST `request_account_deletion`).
2. **Confirmation e-mail** (`emails/account_deletion.html.twig`, player's locale)
   with an *Export my data* button, the *Delete my account* button, and the
   "valid for 60 minutes / ignore if it wasn't you" footer.
3. **Link → last-chance page** `GET /delete-account/{token}` (`confirm_account_deletion`).
   Shows which account is about to go (e-mail + player name/code), **"This is what
   goes with it"** tiles (`GetAccountDeletionSummary`: owned solving times of every
   puzzling type, pieces solved, time spent, distinct puzzles across all
   collections — hidden when all zero), the export CTA again, an *I understand
   this is permanent* checkbox and the red button.
   Anonymous-capable like the password-reset page: the token is the proof, and the
   link is opened wherever the mail is read.
4. **`POST /delete-account/{token}`** (CSRF + checkbox) → if the browser is signed
   in as that very account it is logged out first (so the `logout` audit row still
   belongs to the account and cascades away with it), then `ConfirmAccountDeletion`
   runs `DeletePlayer` in the same transaction → redirect to the goodbye page.
5. **Goodbye page** `GET /account-deleted` (`account_deleted`).

Public instructions for all of this live at `/en/data-deletion` (`data_deletion`
route, all 6 locales, in the footer + sitemap, linked from the privacy policy) —
it is also the "User data deletion" URL given to Meta for Facebook login. Keep it
in sync when the flow or `DeletePlayerHandler` changes what is deleted.

**The public promise** (privacy policy §16 + `/data-deletion` §3, 2026-09-29): there is
no manual deletion any more — the account is closed by its owner, immediately, and
nothing about the person is kept except Stripe's payment records (payments, invoices,
receipts; accounting/tax law). Shared content stays for the other players, unlinked,
showing the name as plain text. Things that technically still remain and are *not*
spelled out on the public pages (keep this list honest when changing `DeletePlayerHandler`):

- the avatar file in object storage — GitHub issue #213 (bug, the promise stands),
- `auth_audit_log` rows **not** linked to the account (e.g. failed sign-ins typed with
  the address) — pruned after 24 months like everything else in that table,
- `email_audit_log.recipient_email` as a sha256 of the address (one-way, but not
  anonymous for someone who already knows the address),
- `puzzle_moderation_decision` (moderators only): decider id/name/code copied on purpose,
- event entries: an entry the **organiser** made (their participant list, an import) or one holding **official
  results** stays under the name entered there, unlinked (the organiser's record). The entries the player added
  themselves ("I'm going") without official results - current ones and those they left before - keep nothing personal:
  name, country, e-mail, organiser's note and tokens are cleared, also the name the link log copied
  (`ParticipantLinksOfDeletedAccount`, participant-linking.md §11, since 2026-12-03),
- online-competition evidence photos: those of the self-added entries the deletion empties go right after the commit
  (`DeleteOnlineMediaOfParticipant` per entry, `DispatchAfterCurrentBusStamp`; a store failure never stops the
  deletion - what fails goes with the retention prune). Those of entries the organiser made or holding official
  results stay until the retention prune (periodic photos 30 days, the rest 12 months), or go at once on request
  through `DELETE /internal-api/competition-participants/{id}/online-media` (consent withdrawn,
  `docs/features/online-competitions/media-consent-withdrawal.md`). **Open decision (Jan, privacy policy #539):** keep
  those as the entry's evidence until the retention ends (the policy must then say so), or delete them with the
  account too (the same dispatch for every entry of the account),
- WJPF keeps our player UUID in their database (their write is permanent),
- database backups (7 days) and Loki logs (30 days), Sentry events (Sentry's retention).

Expired / invalid links get their own outcome page ("nothing has been deleted,
request a new link from your profile settings"). A link that was used already says only that nothing was deleted *just
now*: its account may be gone. All of these pages, the other-account question and the goodbye page are pages that say
one thing (`_one_thing.html.twig`); going on with another account's deletion is its quiet red form.

## Why the link does not delete on GET

Mail clients and link scanners (Outlook SafeLinks, Apple Mail Privacy Protection,
Gmail image/link proxies) prefetch URLs found in mail. A GET that deletes would
delete accounts nobody asked to delete. The e-mailed link therefore only opens the
last-chance page; the destructive step is a POST behind CSRF + an explicit
checkbox.

## In the apps, and a link of another account (2026-12-07)

App Store guideline 5.1.1(v): a player must be able to delete the account inside the app. The deletion starts in the
app (Me → Settings → Delete account); the e-mailed link now opens the app too (`NativeAppLinks::ROUTES`
`confirm_account_deletion` → tab Me, the AASA, the Android App Links filter, both shells' `carriesSecret` -
`docs/features/mobile-apps/links-and-quick-actions.md` "E-mailed account links"), so the confirmation stays in the app
when the mail is read on the phone. Same page; in the apps its deletion form goes through Turbo (the web keeps the
plain form), so every answer to the POST is a redirect or a 422 - a plain WebView POST answered with a page broke the
tab's Hotwire session (walk 2026-12-07, mobile-apps/links-and-quick-actions.md "Account deletion link"). The goodbye
page reports the sign-out to the app's tabs (`auth-state`): on iOS it stays in front and the other tabs start over, on
Android the sign-out lands at Home within 2 s (walked), so the goodbye page is hardly seen there.

**"Your account has been deleted" on the guest Home (2026-12-07, Jan: "the recommended way").** The shell contract
stays as it is; the place Android lands on says it instead. When the account an app is signed in to deletes itself
(`ConfirmAccountDeletionController`: the own account signed out before the delete, an app user agent), the deletion's
303 carries `AccountDeletedNoticeCookie` - `msp_account_deleted=1`, a flag only (no id, e-mail, name or code),
`Max-Age` 120 s, HttpOnly, SameSite=Lax, `Path=/native/`, Secure on https. The session cannot carry it: the deletion
signs out and the session goes with the account. The guest Home (`NativeWelcomeController`, `native_welcome` and
`native_signed_out`) shows a calm `role="status"` notice at the top - the goodbye page's own texts
(`account_deletion.deleted.headline` + `.done`, all 6 locales) in its green alert - while the cookie lasts
(`private, no-store`). **A grace, not a single use** (the rule "no state change on GET": Hotwire iOS 1.3.1 #274
re-requests a redirect's target, restore visits, Android's start-over of the tab in front): the first show does not
clear the cookie but re-sets it as `shown` with `Max-Age` 10 s; a `shown` cookie is never re-set, so the grace never
grows, then the WebView drops it and Home is the plain one (a reload within those seconds says it again - fine). Only
for app user agents: the web never gets the cookie, and a web request carrying one neither shows nor touches it (no
`Set-Cookie`, so its cache headers stay). Signed in again: a sign-in starts every tab over from its start URL, and
`NativeTabController` clears the cookie on a signed-in player's redirect (also the welcome page's own redirect to the
hub), so a later sign-out landing on `native_signed_out` never claims a deletion. Not set when the link was opened
signed out (no landing, still no cookie - #164) nor for another account (B stays signed in). `native_welcome` is never
kept as a page copy (`NativeSnapshotPolicy::NEVER_KEPT_ROUTES`), so Back or a tab switch cannot bring the notice back
from a copy, and the "shown again" refresh replaces only `#msp-account-notices`, which the notice is not part of.
**Which builds**: server-side only, so it needs no new binary - but only shells with the `auth-state` bridge component
start the tabs over on a sign-out and land on the guest Home (all current internal builds have it); a shell without it
never lands there by itself, so its player sees the goodbye page and no notice. On iOS the goodbye page stays in front;
the Home tab started over in the background renders the notice then, so the player sees it when they open Home - fine.
Back: no shell or navigation change - the shells start the tabs over as before (the Me tab on its sign-in gate), so
nothing should lead back to the deleted account's You page (read from the code, not walked yet - docs/TODO.md).
Tests: `tests/Controller/Native/AccountDeletedNoticeTest.php`.

**A link of another account** (`ConfirmAccountDeletionController`, web and apps): the link deletes only the account it
was issued for, but in the app there is no address bar, so a player signed in to account B who opens A's link (a shared
phone, a family member's mailbox) could believe it deletes their own. Signed in to another account than the link's, the
page asks first - "This link deletes another account": you're signed in as B, the link deletes A - with **Continue to
delete A** and **Delete nothing, stay signed in as B** (→ the profile, the link stays unused). Continue is a POST with a
session-backed CSRF token bound to this link (`account_deletion_other_account_<sha256 of the token>`); it records the
consent in the session (token hash + the account signed in now, 10 minutes) and 303s back to the link, which then shows
the last-chance page with "Only A will be deleted. You stay signed in as B." The deletion POST (CSRF + checkbox, as
before) without that recorded consent goes back to the question (303) and deletes nothing; a crafted query, a Continue
token of another link, or a consent given while signed in as another account do not count. After the deletion B stays
signed in and the consent is removed; the goodbye page then says "The account A has been deleted. You're still
signed in as B." with Back to my profile (`AccountDeletedController`, a one-time marker the deletion puts in the session
right before the redirect - read once, only for the account that left it and within 2 minutes, so a redirect never
followed does not keep A's address in B's session; the own-account and signed-out goodbye page is unchanged). The
goodbye page keeps B's saved language (`KEEPS_PLAYER_LOCALE`, like the link's page). The account links' tokens never
reach Sentry or the logs (`OnlineTokenRedactor`: `/delete-account/…`, `/password-reset/…` by the routes' loose shape,
16+ characters, also truncated, with junk appended or with a twice-encoded slash). Signed out or signed in to the link's own account nothing changed (no session
touched for an anonymous visitor). The one web change: a browser signed in to another account used to delete in one
step. Tests: `AccountDeletionOtherAccountTest` (web + iOS + Android user agents), `EmailedAccountLinksTest`.

The route keeps the signed-in player's saved language (`UserLocaleListener::KEEPS_PLAYER_LOCALE`): it negotiates its
own locale, which used to overwrite it.

**Not built - confirming with a code instead of the link.** The sign-in mail's 6-digit code (`SignInCodePending`, HMAC
on `login_link_request`) could be reused so the danger zone asks for "the code from the e-mail" right there. That needs
new columns on `account_deletion_request` (code hash, tries, used-at - a migration), the code in the deletion mail (6
locales), a code form + controller with its own limiter, and the same other-account rules - not a small change, and with
the link opening the app the confirmation already stays in the app. Revisit if the review asks for it or players read
their mail on another device than the app.

## Token design

Mirrors `ResetPasswordRequest` (split token, D8/D18 rationale in
`docs/features/auth-migration`):

- `account_deletion_request` table (`AccountDeletionRequest` entity): `selector`
  (unique, queryable), `hashed_verifier` (sha256 of the verifier — a DB leak alone
  can never forge a working link), `requested_at`, `expires_at`,
  `user_account_id` **ON DELETE CASCADE**.
- `AccountDeletionToken` value object: 64 hex chars = 32 selector + 32 verifier.
- **Lifetime 60 minutes** (`AccountDeletionRequest::LIFETIME_MINUTES`, single
  source for the expiry the row carries and the e-mail promises).
- A new request **replaces** any older open request for the account (a fresh
  click always yields a fresh, working link — the caller is authenticated, so
  there is no enumeration reason for silent throttling). Mail volume is guarded
  by the `account_deletion_request` rate limiter (3 / 15 min per account).
- Expired rows older than a week are garbage-collected opportunistically on the
  next request (same as password reset).
- Deletion consumes the token implicitly: the account row goes, the request rows
  cascade with it.

## Messages / handlers

| Message | Handler | Does |
|---|---|---|
| `RequestAccountDeletion(userId)` | `RequestAccountDeletionHandler` | finds the `UserAccount` (throws `UserAccountNotFound`), removes older requests, mints + stores the token, records `AuthAuditEventType::AccountDeletionRequested`, **returns the `AccountDeletionToken`** |
| `SendAccountDeletionLink(userId, token, fallbackLocale)` | `SendAccountDeletionLinkHandler` | mails the link (+ export link) in the player's locale; separate handler so the row is committed before any mail goes out |
| `ConfirmAccountDeletion(token)` | `ConfirmAccountDeletionHandler` | `ValidateAccountDeletionToken` → dispatches the existing `DeletePlayer` (nested, same transaction); an account without a player row is removed directly |

`DeletePlayer` / `DeletePlayerHandler` remain the single place that knows how to
anonymise/remove a player's data (files included, see below).

## Moderation records of a deleted admin / moderator

Admins and moderators can delete their own account like anyone else. What they
*did* stays on record, just no longer linked to them - every "who acted" column is
nullable and nulled (the other players' side of the story must not disappear with
the person who moderated it):

| Record | Column | On deletion |
|---|---|---|
| `moderation_action` (warn / mute / ban / listing removed) | `admin_id` | `ON DELETE SET NULL` + nulled by the handler; admin history shows "Deleted user" |
| `conversation_report`, `feature_request_comment_report` | `resolved_by_id` | nulled by the handler; report detail shows "Deleted user" |
| `puzzle_change_request`, `puzzle_merge_request`, `oauth2_client_request` | `reviewed_by_id` | `ON DELETE SET NULL` (the "by …" is simply left out) |
| `puzzle` | `approved_by_id` | `ON DELETE SET NULL` |
| `puzzle_merge_audit` | `performed_by_id` | `ON DELETE SET NULL` |
| `competition`, `competition_series` | `approved_by_player_id`, `rejected_by_player_id` | nulled by the handler |
| `puzzle_moderation_decision` | - | no FK by design: decider id/name/code are a copy and stay |

A player's *own* change requests (`puzzle_change_request.reporter_id`) cascade
with them; the decisions about them live on in `puzzle_moderation_decision`.
Moderator appointments are a column on the player (`moderator_since`) and go with it.

**When adding a column that references `player`:** pick `onDelete: 'CASCADE'`
(the row is the player's own data) or `nullable` + `onDelete: 'SET NULL'` (the row
belongs to someone else / is an audit record). A plain FK blocks every deletion of a
player it points to - that is how `moderation_action.admin_id` made admins
undeletable until 2026-09-30 (`DeletePlayerHandlerTest::testDeletingAnAdminKeepsTheirModerationActionsWithoutThem`).

## Files in object storage (#213)

The privacy policy promises that nothing but Stripe's payment records survives an
account deletion, so the player's files go too.

**How:** `DeletePlayerHandler` reads the paths while the rows still exist (the
avatar, the finished-puzzle photos of the solving times it removes) and dispatches
`DeletePlayerStoredFiles(playerId, paths)` with a `DispatchAfterCurrentBusStamp`.
The stamp holds the message until the *outermost* dispatch has finished - which
includes the `doctrine_transaction` commit, also when `DeletePlayer` runs nested in
`ConfirmAccountDeletion` - and drops it when anything rolls back, so a failed
deletion never loses a file (`DeletePlayerStoredFilesHandlerTest::testRolledBackDeletionRequestsNothing`,
via the test-only `Tests\TestDouble\DeletePlayerThenFail`). The message is routed
`async`, so object storage is never in the way of the deletion itself.

`DeletePlayerStoredFilesHandler`:

- does nothing (warning) while the player row still exists - a second guard against
  a message that did not come from a committed deletion;
- deletes the listed paths **plus every object under `players/<id>/`** that no row
  references (`Query\GetStoredFileReferences` checks every storage-key column):
  finished photos replaced by an earlier edit and result share images from before
  2026-10-18 (`players/<id>/results/…`, a cache regenerated on demand);
- deletes the player's result share images kept on local disk (`ResultImageCache`,
  48 hours, the same `players/<id>/` directory there);
- deletes the photos they uploaded to events' Community tabs (`competitions/<event>/community/…`,
  docs/features/galleries.md §4.7): `DeletePlayerHandler` reads their paths and deletes the rows
  before the player row, the paths travel in `DeletePlayerStoredFiles::$paths`;
- goes through `FailoverS3Adapter`, so a file still waiting in the upload spool
  (S3 was down when it was uploaded) is dropped from the spool too and the drain
  cron never uploads it later; a delete S3 refuses is queued in the spool for retry;
- never throws: any failure is logged at warning with the exception; a missing
  object counts as deleted.

**Deliberately kept:**

| What | Why |
|---|---|
| Photos of pair/team times handed over to another registered member (`players/<deleted id>/…`) | The result lives on for the other puzzlers; the photo belongs to the shared time. Still referenced, so the sweep skips it. |
| Puzzle box photos the player uploaded when adding a puzzle (`puzzle.image`) | Catalogue data, like the puzzle itself (which stays, with `added_by_user_id` nulled). |
| Change-request images (`proposal-…`) | Moderation/catalogue history, not personal data; an approved one is the puzzle's image. |
| Competition/series logos | Belong to the event, which stays. |
| Official photos the player uploaded for an event's team (`competitions/<event>/photos/…`) | The event's photos, like its logo: they stay, `event_photo.official_uploader_id` becomes null (docs/features/galleries.md §4.7). Their galleries go (rows only - the photos in them are the results'). |

Nothing else is stored per player: sell/swap and marketplace listings, chat
messages and conversations have no uploads.

**imgproxy / images-cache:** only the original is deleted. Resized variants the
`images-cache` nginx already holds stay on its disk until they fall out
(`inactive=30d`, `max_size` in lily.srv's `nginx-imgproxy.conf`) - they are no longer
linked from anywhere once the player row is gone, and browsers/CDN keep their
`immutable` copies anyway. No purge needed.

**Known gap (pre-existing, see `docs/TODO.md` "Image storage"):** `EditProfileHandler`
never deletes the previous avatar when a new one is uploaded, so replaced avatars
pile up. The cleanup command below removes them; the handler fix belongs to the
general "delete the old key when an image is replaced" item.

### One-off cleanup of orphaned avatars

`myspeedpuzzling:storage:delete-orphaned-avatars [--delete]` - lists every object
under `avatars/` that no row references (`Services\Storage\OrphanedAvatarFinder`),
skipping objects younger than 24 h (`EditProfileHandler` uploads before its
transaction commits). **Dry run by default**; `--delete` dispatches
`DeleteOrphanedAvatar` per path, whose handler re-checks the reference right before
deleting. Safe to re-run.

On production (as root on lily, never from a laptop):

```bash
cd /srv/myspeedpuzzling
# 1. dry run - read the list, spot-check a few keys
docker compose run --rm --no-deps messenger-consumer bin/console myspeedpuzzling:storage:delete-orphaned-avatars | tee /root/orphaned-avatars-$(date +%F).txt
# 2. delete
docker compose run --rm --no-deps messenger-consumer bin/console myspeedpuzzling:storage:delete-orphaned-avatars --delete
```

## Console command

`myspeedpuzzling:player:delete <identifier> [--force]` — the identifier may be a
player UUID, a player code, or an e-mail (login e-mail first, profile e-mail as
fallback); resolution lives in `Services\ResolvePlayerByIdentifier`. The command
prints who is about to be deleted and asks for confirmation unless `--force` is
given (non-interactive runs need `--force`).

## Security notes

- Request endpoint: `IS_AUTHENTICATED_FULLY` + session-backed CSRF (`RequestAccountDeletionController::CSRF_TOKEN_ID`) + per-account rate limit.
- Confirm page: `_auth_page` route default (locale negotiated from the browser,
  `no-store`), no session started for anonymous visitors (#164), and its CSRF id
  `confirm_account_deletion` is in `stateless_token_ids` (`config/packages/csrf.php`)
  for the same reason. `Referrer-Policy: same-origin` keeps the token URL off any
  third-party Referer. Deliberately **not** `no-referrer` (which the password-reset
  page uses): per the Fetch spec, `no-referrer` makes the browser send
  `Origin: null` on the page's own same-origin form POST, so the stateless
  same-origin CSRF check is left with `Sec-Fetch-Site` alone — fine on current
  browsers, but a dead button on Safari < 16.4 (there is no double-submit CSRF
  JS in this app). `same-origin` shows the URL only to this server, which issued
  the token anyway.
- The audit trail gets `account_deletion_requested` (visible on the
  recent-activity page); "deleted" cannot be audited per account by definition —
  `DeletePlayerHandler` logs it.

## Files

- Entity/repo: `Entity/AccountDeletionRequest`, `Repository/AccountDeletionRequestRepository`
- Value/exceptions/service: `Value/AccountDeletionToken`, `Exceptions/{InvalidAccountDeletionToken,AccountDeletionTokenExpired}`, `Services/ValidateAccountDeletionToken`, `Value/AccountDeletedNoticeCookie` (the apps' guest Home notice)
- Query/result: `Query/GetAccountDeletionSummary`, `Results/AccountDeletionSummary`
- Controllers: `RequestAccountDeletionController`, `ConfirmAccountDeletionController`, `AccountDeletedController`, `Native/NativeWelcomeController` (the notice), `Native/NativeTabController` (clears it signed in)
- In-app store subscription (H §17, 2026-12-02): the danger zone and the last-chance page warn a player whose membership a store bills (`GetLivingStoreSubscription`, `account/_store_subscription_deletion_notice.html.twig` - on the last-chance page inside the form, right above the tick box and the button) - Apple keeps billing until cancelled (cancel first; the App Store sheet through the bridge in the iOS app, else its web page), Google's subscription is cancelled by the deletion without a refund; in the iOS app the other store is never named
- Sign in with Apple (V1-PLAN WP15, 2026-12-02): every Apple sign-in stores Apple's refresh token on the identity (`oauth_identity.apple_refresh_token`, `OauthIdentity::rememberAppleRefreshToken()`); `DeletePlayerHandler` hands it to `RevokeAppleSignInTokens`, handled after the deletion committed (never queued) by `AppleSignInTokenRevoker` (`appleid.apple.com/auth/revoke`) - best effort, a failure is a warning and never blocks the deletion; identities whose last Apple sign-in predates the column have nothing to revoke (`AppleSignInTokenRevocationTest`)
- Templates: `settings/delete_account.html.twig`, `account_deletion_confirm.html.twig`, `account_deletion_other_account.html.twig` (the other-account question), `account_deletion_dead_link.html.twig`, `account_deleted.html.twig`, `native/welcome.html.twig` (the notice), `emails/account_deletion.html.twig`
- Translations: `messages.*.yml` (`edit_profile.danger_zone.*`, `account_deletion.*`, `account_activity.event.account_deletion_requested`), `emails.*.yml` (`account_deletion.*`) — all six locales
- Config: `rate_limiter.php` (`account_deletion_request`)
- Stored files: `Message/DeletePlayerStoredFiles` + handler, `Message/DeleteOrphanedAvatar` + handler, `Query/GetStoredFileReferences`, `Services/Storage/OrphanedAvatarFinder`, `ConsoleCommands/DeleteOrphanedAvatarsConsoleCommand`; tests `tests/MessageHandler/DeletePlayerStoredFilesHandlerTest`, `tests/Services/Storage/OrphanedAvatarFinderTest`
- Tests: `tests/Value/AccountDeletionTokenTest`, `tests/MessageHandler/{Request,Send…Link,Confirm}AccountDeletion…HandlerTest`, `tests/Controller/{Request,Confirm}AccountDeletionControllerTest`, `tests/Controller/AccountDeletionOtherAccountTest`, `tests/Controller/Native/AccountDeletedNoticeTest`, `tests/Services/ResolvePlayerByIdentifierTest`, `tests/Query/GetAccountDeletionSummaryTest`
