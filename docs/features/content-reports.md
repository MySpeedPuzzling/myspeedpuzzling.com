# Reporting profiles, results, listings and chats ("Report")

Built 2026-12-02 for the app store reviews (Apple 1.2 user-generated content, Google Play UGC policy): people can report
offensive content, block abusive players, and we act on reports. Together with the player blocklist
(`docs/features/player-blocklist.md`) and the chat reports this covers every place where one player's content reaches
another.

## What can be reported, where

| What | Where the action is | Reported against |
|---|---|---|
| A player's profile (name, avatar, bio, links) | the ⋯ menu of the player header (`player/_header_actions_menu.html.twig`), next to "Block this player" | the player |
| A result's comment (the owner's own caption) | in the result detail: ⋯ for the opened attempt (`puzzle_result/_menu.html.twig`), a link beside the comment of another one (`_attempt_more.html.twig`), only for somebody else's result | whoever tracked it (null for an imported event result) |
| A result's photo (since 2026-12-07) | "Report photo" in the photo viewer's ⋯ / ⋮ menu (`result_photos/_viewer.html.twig`; the same viewer on the puzzle's and the player's "See all" photo grids - result-photos.md "As built: phase 3"), only for somebody else's result shown to others | whoever tracked it |
| Another player's comment on a result (since 2026-12-09, docs/features/home-feed/phase-4-comments.md, type `result_comment`, by the comment's id) | "Report comment" in the comment's ⋯ menu in the thread (`result_comments/_comment.html.twig`), only for a comment shown to the reporter that is not their own - a Hidden Puzzler's too; own, unseen or shadowed = 404 (`ReportContentController::checkResultComment()`) | the comment's author (named to the moderators even when masked for the reporter) |
| A question, answer or tip about a puzzle (since 2026-12-10, docs/features/home-feed/phase-5-puzzle-qa.md, type `puzzle_qa_entry`, by the entry's id) | "Report" in the entry's ⋯ menu (`puzzle_qa/_menu.html.twig`), only for an entry shown to the reporter that is not their own - a Hidden Puzzler's too (`GetPuzzleQa::isReportableBy()`); the copy keeps the kind, the text, the question's text for an answer and the puzzle | the entry's author (a deleted account's tombstone has none) |
| A marketplace listing | the flag on the marketplace card (`marketplace/_listing_card.html.twig`) and on the seller's list (`sell-swap/_item_card.html.twig`) | the seller |
| A gallery's words - title, description (since 2026-12-08, docs/features/galleries.md "As built (G3)") | "Report gallery" in the footer of the gallery page (`gallery/page.html.twig`), next to "Block this player"; its photos are reported as their results ("Report photo") | the gallery's owner |
| A photo uploaded to an event - Community or Official (since 2026-12-08, docs/features/galleries.md "As built (E3)") | "Report photo" in the ⋯ menu under each Community upload and in the photo viewer's ⋯ / ⋮ menu (Community and Official tabs of `event_photos/page.html.twig`), only for a photo the player sees that is not their own; a guest's leads to sign in, and the page's footer names the support e-mail for people in a photo without an account | the Community uploader (nobody for an Official photo - it is the event's) |
| A puzzle somebody brings to an event (since 2026-12-17, docs/features/collections/event-collections.md) | "Report" in the ⋯ menu of a card on the event's list, one line per person when several bring it; never one's own | whoever added it |
| A chat | "Report conversation" in the chat (`report_conversation`, its own `ConversationReport` row, unchanged) - e-mailed since 2026-12-07, see "Chat reports" | the other participant |
| A feature-request comment | unchanged: `FeatureRequestCommentReport` (no admin queue yet - see Open) | |

Finish photos are a surface since 2026-12-07: a player can show a result's photos to others ("Show to others",
`docs/features/result-photos.md` "As built: phase 2"). Avatars are covered by the profile report. Puzzle box
pictures go through the catalogue's own review ("Suggest a change" → wrong picture).

Signed-in players only (the form is `IS_AUTHENTICATED_REMEMBERED`); guests find the e-mail on the Help and support page
(`contact` route).

## Flow

- `GET|POST /{_locale}/report/{player|result|result_comment|puzzle_qa_entry|listing|gallery|event_photo|event_puzzle}/{id}` (`ReportContentController`, route `report_content`): the form
  opens in the shared modal (`modal-frame`) - links need no id, so the player menu works in the header and the compact
  bar; a full page otherwise (`?return=` through `ReturnUrl`). Reason (`ContentReportReason`; "Inappropriate picture"
  for a profile and a result, not a listing) + optional details ≤ 1000. `?photo=1..5` on a result (the viewer sends the
  place of the photo shown) = "Report this photo", "Inappropriate picture" chosen; the handler keeps that photo's stored
  path in `content_report.photo_path` (the copy says "Reported photo: #N of M" and lists every photo), so the
  moderators see which one even after the player rearranged them. The same reporter + result while pending = nothing
  new, whichever photo (per result, as before). Valid → `ReportContent`; modal = toast + modal closed, page = flash +
  redirect; invalid = 422. The details (and the reason of a chat report) stay on the device until sent, per reported
  thing and reporter, gone with the sign-out (`kept-words`). Not for a photo: `?photo=N` names a place, and after the
  player rearranged them another photo stands there - words about one would come back for another.
- **A gallery** (`type=gallery`, galleries G3): the reporter must be able to see it - `GalleryAccess::mayReport()`, the
  gallery matrix decided for the reporter (not the request's viewer): a gallery "Anyone with the link" only with
  `?proof=` (`GalleryReportProof`, an HMAC of its id + current token that the gallery page renders - never the token;
  a reset closes it), "Only people I choose" / "On my profile" by who the reporter is, never blocked either way, never hidden,
  never their own - else the 404 an unknown id gets, checked **before the form renders** (GET too) and again in the
  handler. No "Inappropriate picture" for a gallery (its words). A guest's "Report gallery" goes to sign in with the
  report's address as `return`. The copy keeps the owner, the gallery id, source and visibility, title and description,
  never the token; the admin section reads the gallery live (`ReportedGallery`: hidden or not, who sees it, "Open the
  gallery" for link / profile ones) and offers **Hide gallery** / **Show again** (`admin_hide_gallery` →
  `HideGalleryByModerators` / `ShowGalleryAgainByModerators`, moderation actions `gallery_hidden` /
  `gallery_shown_again` on the owner's history; the report stays pending, as with Remove photo). A hidden gallery
  answers the one 404 to everybody but its owner, who sees a banner.
- **An event photo** (`type=event_photo`, galleries E3): the reporter must see it as the event's Photos page shows it to
  them - `GetEventPhotos::seenBy()`: a publicly visible event, not removed, not hidden by its team, not held for a reveal
  while the hold is on, not their own, no block either way with its uploader (read from `user_block` for the reporter's
  id, so the handler asks the same) - else the 404 an unknown id gets, checked **before the form renders** and again in
  the handler. The copy names the photo id + kind, the event and the uploader (admins only); `photo_path` = the stored
  path. Admin: the photo as it is now (`ReportedEventPhoto`: hidden by the team, deleted by its uploader while the report
  waits) with "Open the event's photos" and **Remove photo** (`admin_remove_event_photo` → `RemoveEventPhotoByModerators`:
  row deleted, `DeleteEventPhotoFiles` after the commit, moderation action `event_photo_removed` on the uploader's
  history - nobody for an Official photo; the report stays pending, as with the result's Remove photo). No cache purge
  (galleries.md Q 8): a copy already served can be delivered from the images cache / Cloudflare to somebody who has its
  address until it expires (`docs/TODO.md` "Purge by URL on removal"). **The uploader's delete keeps the evidence**: while
  a report about the photo waits, Delete hides it for everybody (`removed_by_uploader_at`) and keeps the row and object;
  resolving or dismissing the last pending report deletes both (`ResolveContentReportHandler`).
- **A puzzle people bring to an event** (`type=event_puzzle`): the reporter must see the entry on the list as it is shown to
  them (`ReportableEventPuzzle`: the list itself, no block either way, not secret, not their own) - else the 404 an unknown
  id gets, before the form renders and again in the handler. No "Inappropriate picture" (the picture is the catalogue's).
  The copy names the event, the puzzle and who added it; a moderator takes it off on the event's list.
- **"Shows me without my consent"** (`ContentReportReason::Privacy`) is offered on every report form (since
  2026-12-08, with event photos); admins handle it with the same 24 h promise.
- **Block this player from a gallery** (`block_by_content`, `POST /{_locale}/block/gallery/{id}` + the proof): the
  server finds the owner and blocks them (`BlockUser`) - also a private owner with no profile to block from (App Store
  1.2); only from a gallery the player may see (the report's rule), so a bare uuid never names an owner on the
  blocklist page, which shows a private owner masked for the blocker as "Hidden Puzzler" (no code, name, picture or
  country; "Unblock" goes by the block's own id - E3). **From a Community upload** (`/{_locale}/block/event_photo/{id}`, E3): the uploader - also one credited "A
  puzzler" - by the report's rule (`seenBy()`), back to the page it came from; an Official photo has nobody to block
  (404).
- `ReportContentHandler`: loads the reported thing (404 `ReportedContentNotFound` when it is gone **or the reporter's
  own**), stores a `content_report` row with a **plain-text copy of what was reported** (`contentSnapshot`: name/bio/
  links, puzzle + time + comment + photo path, listing type/price/comment) - no foreign key to the subject, so a sold or
  deleted listing still shows what was wrong. The same reporter + subject while pending = nothing new; more than
  `MAX_REPORTS_PER_DAY` (20) from one player in 24 h = ignored (info log). Every new report **e-mails
  `SupportContact::EMAIL`** (`emails/content_report.html.twig`, async like every mail).
- Admins: section "Profiles, results and listings" on `/admin/moderation` (`GetContentReports`, pending / all tabs as
  the chat reports): the copy, links to the profile / result / seller's list, "Moderation history & actions" (warn,
  mute, marketplace ban - the existing tools), "Remove listing" for a listing (the existing `admin_remove_listing`,
  without `report_id` - that one is a chat report id), for a result **every photo** of it (the reported one marked) with
  "Remove photo" (`admin_remove_result_photo`, admins: the photo taken off the result - the next one becomes the
  cover - the stored object deleted, a `result_photo_removed` moderation action; renditions already served stay cached
  up to a year: `docs/features/result-photos.md` "As built: phase 2"), then Resolved / Dismiss with a note
  (`ResolveContentReport`, CSRF `resolve_content_report`).
- Account deletion (`DeletePlayerHandler::anonymizeReportsAndModeration()`): reports **about** the player are **kept**
  (Jan 2026-12-02: safety and repeat offenders - a reported player must not wipe the record by leaving; legitimate
  interest, stated in the privacy policy draft section 18) with their reason, details and content snapshot - only
  `reported_player_id` becomes null. On every other report the deleted player's reporter / resolver link becomes null.
  Chat reports the same way: the `conversation_report` rows and the conversation stay, the conversation's player link
  becomes null with the name kept on it (`initiator_name` / `recipient_name`), the report's `reporter_id` /
  `resolved_by_id` become null; moderation actions keep the record without `target_player_id` / `admin_id`. No
  foreign key cascades a report away (none has `ON DELETE CASCADE`) - nothing about a deleted player is deleted.

## Chat reports

"Report conversation" (`ReportConversationController` → `ReportConversation` → `ReportConversationHandler`) keeps its
own table and admin pages from the marketplace work (`conversation_report`, `docs/features/marketplace/07-admin-moderation.md`):
the free-text reason (trimmed, cut to `ReportConversationHandler::MAX_REASON_LENGTH` = 500 characters like the
form's `maxlength`), listed in the first section of `/admin/moderation` (`GetReports`, pending / all) with a detail
page `admin_report_detail` that links to the conversation log (`admin_conversation_log`) and the warn / mute /
marketplace ban tools. Since 2026-12-07 a chat report **also e-mails `SupportContact::EMAIL`** from the handler,
with the same template as the other reports (`emails/content_report.html.twig`, Reported: chat, subject
`MySpeedPuzzling report: chat`): the reporter's words under "What they wrote" (autoescaped + `nl2br`; never in the
subject - it is free text), who reported, the other participant (name, #code, id - a player without a name by the
code once; a deleted account by the stored name + "(deleted account)"), under "The chat (no messages ...)" the
conversation id, when it started, the puzzle and listing id of a marketplace chat, and "Open the report" = the
report's admin page. **No message text** - the chat is private between two people; a moderator reads it on the admin
conversation log behind admin access.

Every chat report is stored and listed, as before; the **e-mail** is held back while the same reporter has a pending
report of the same chat from the last 24 h (stored, no e-mail - an older one waiting does not hold it back, so the
team hears again at most once a day) and when the reporter has `ReportContentHandler::MAX_REPORTS_PER_DAY` (20) or more
**stored** chat reports in the last 24 h (stored, info log, no e-mail) - re-reporting cannot flood the support inbox.
**Resolving or dismissing a chat report closes the same reporter's other pending reports of that chat** with the same
status and note (`ResolveReportHandler`) - one case, a clean queue, and no leftover duplicate silences a later
report's e-mail.

A deleted account on either side keeps the report on both admin pages (`GetReports` LEFT JOINs both players): the
reported side shows the name stored on the conversation + "(deleted account)", without warn / mute / marketplace ban
(nobody left to act on) - only Resolve / Dismiss; a deleted reporter shows as "Deleted account", and the reported player
is still found (the reporter was the side of the chat without a player). So the e-mail's link never 404s.
`ReportConversationHandlerTest` pins the e-mail, the escaping, that the messages stay out, the hold-back while a
recent report waits, resolve-then-report-again, the daily limit, the length cut, the nameless and deleted-account
cases; `ModerationDashboardControllerTest` renders both pages for them.

## Open

- No admin tool removes a profile's avatar/bio or a result's comment - today an admin warns/mutes or edits by SQL.
  Apple expects offending content gone within about a day: worth a "Clear avatar / bio / comment" admin action.
- `FeatureRequestCommentReport` rows are written but no page lists them - fold them into this queue
  (`subjectType` `feature_request_comment`) or give them a section.
- No key-menu badge for pending reports (`GetAdminQueueCounts`) - the e-mail is the signal for now.
- Two chat reports sent at the same moment by the same player (a double submit) can both pass the "nothing waiting"
  check and send two e-mails - accepted (no lock for it).
- Other surfaces with one player's text that have no Report yet: ratings, partner-finder listings, pair/team names,
  organisation page sections.
- (Decided 2026-12-02) Reports about a deleted account are kept without the link; no retention limit is set yet - a
  prune after N years would be the next step if Jan wants one.
