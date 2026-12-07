# Reporting profiles, results, listings and chats ("Report")

Built 2026-12-02 for the app store reviews (Apple 1.2 user-generated content, Google Play UGC policy): people can report
offensive content, block abusive players, and we act on reports. Together with the player blocklist
(`docs/features/player-blocklist.md`) and the chat reports this covers every place where one player's content reaches
another.

## What can be reported, where

| What | Where the action is | Reported against |
|---|---|---|
| A player's profile (name, avatar, bio, links) | the ⋯ menu of the player header (`player/_header_actions_menu.html.twig`), next to "Block this player" | the player |
| A result's comment | under the comment in the result detail (`puzzle_result/_body.html.twig`), only for somebody else's result | whoever tracked it (null for an imported event result) |
| A marketplace listing | the flag on the marketplace card (`marketplace/_listing_card.html.twig`) and on the seller's list (`sell-swap/_item_card.html.twig`) | the seller |
| A chat | "Report conversation" in the chat (`report_conversation`, its own `ConversationReport` row, unchanged) - e-mailed since 2026-12-07, see "Chat reports" | the other participant |
| A feature-request comment | unchanged: `FeatureRequestCommentReport` (no admin queue yet - see Open) | |

Finish photos are **not** a surface: they are shown only to whoever may edit the time (`_player_solvings.html.twig`
`is_owner`, `puzzle_result/_body.html.twig` `isEditableBy`). Avatars are covered by the profile report. Puzzle box
pictures go through the catalogue's own review ("Suggest a change" → wrong picture).

Signed-in players only (the form is `IS_AUTHENTICATED_REMEMBERED`); guests find the e-mail on the Help and support page
(`contact` route).

## Flow

- `GET|POST /{_locale}/report/{player|result|listing}/{id}` (`ReportContentController`, route `report_content`): the form
  opens in the shared modal (`modal-frame`) - links need no id, so the player menu works in the header and the compact
  bar; a full page otherwise (`?return=` through `ReturnUrl`). Reason (`ContentReportReason`; "Inappropriate picture"
  only for a profile) + optional details ≤ 1000. Valid → `ReportContent`; modal = toast + modal closed, page = flash +
  redirect; invalid = 422.
- `ReportContentHandler`: loads the reported thing (404 `ReportedContentNotFound` when it is gone **or the reporter's
  own**), stores a `content_report` row with a **plain-text copy of what was reported** (`contentSnapshot`: name/bio/
  links, puzzle + time + comment + photo path, listing type/price/comment) - no foreign key to the subject, so a sold or
  deleted listing still shows what was wrong. The same reporter + subject while pending = nothing new; more than
  `MAX_REPORTS_PER_DAY` (20) from one player in 24 h = ignored (info log). Every new report **e-mails
  `SupportContact::EMAIL`** (`emails/content_report.html.twig`, async like every mail).
- Admins: section "Profiles, results and listings" on `/admin/moderation` (`GetContentReports`, pending / all tabs as
  the chat reports): the copy, links to the profile / result / seller's list, "Moderation history & actions" (warn,
  mute, marketplace ban - the existing tools), "Remove listing" for a listing (the existing `admin_remove_listing`,
  without `report_id` - that one is a chat report id), then Resolved / Dismiss with a note
  (`ResolveContentReport`, CSRF `resolve_content_report`).
- Account deletion (`DeletePlayerHandler::anonymizeReportsAndModeration()`): reports **about** the player are **kept**
  (Jan 2026-12-02: safety and repeat offenders - a reported player must not wipe the record by leaving; legitimate
  interest, stated in the privacy policy draft section 18) with their reason, details and content snapshot - only
  `reported_player_id` becomes null. On every other report the deleted player's reporter / resolver link becomes null.

## Chat reports

"Report conversation" (`ReportConversationController` → `ReportConversation` → `ReportConversationHandler`) keeps its
own table and admin pages from the marketplace work (`conversation_report`, `docs/features/marketplace/07-admin-moderation.md`):
the free-text reason, listed in the first section of `/admin/moderation` (`GetReports`, pending / all) with a detail
page `admin_report_detail` that links to the conversation log (`admin_conversation_log`) and the warn / mute /
marketplace ban tools. Since 2026-12-07 every chat report **also e-mails `SupportContact::EMAIL`** from the handler,
with the same template as the other reports (`emails/content_report.html.twig`, Reported: chat, subject
`MySpeedPuzzling report: chat`): the reporter's words under "What they wrote" (autoescaped + `nl2br`; never in the
subject - it is free text), who reported, the other participant (name, #code, id; a deleted account's stored name),
the conversation id, when it started, the puzzle and listing id of a marketplace chat, and a link to the report's
admin page. **No message text** - the chat is private between two people; a moderator reads it on the admin
conversation log behind admin access. `ReportConversationHandlerTest` pins the e-mail, the escaping and that the
messages stay out.

## Open

- No admin tool removes a profile's avatar/bio or a result's comment - today an admin warns/mutes or edits by SQL.
  Apple expects offending content gone within about a day: worth a "Clear avatar / bio / comment" admin action.
- `FeatureRequestCommentReport` rows are written but no page lists them - fold them into this queue
  (`subjectType` `feature_request_comment`) or give them a section.
- No key-menu badge for pending reports (`GetAdminQueueCounts`) - the e-mail is the signal for now.
- Chat reports have no pending-dedupe or daily cap (unlike `ReportContentHandler`): every "Report conversation" POST
  stores a row and sends an e-mail. Add the same rules (one pending per reporter + conversation, ≤ 20 a day) if the
  inbox ever gets flooded.
- `GetReports` inner-joins both chat participants, so a chat report whose other side deleted the account is neither on
  `/admin/moderation` nor at `admin_report_detail` (the e-mail's link 404s for it) - the e-mail is the only trace;
  LEFT JOIN with the conversation's stored names would fix it.
- Other surfaces with one player's text that have no Report yet: ratings, partner-finder listings, pair/team names,
  organisation page sections.
- (Decided 2026-12-02) Reports about a deleted account are kept without the link; no retention limit is set yet - a
  prune after N years would be the next step if Jan wants one.
