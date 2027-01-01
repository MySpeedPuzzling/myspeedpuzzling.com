# Puzzle approvals

Newly added puzzles (`puzzle.approved = false`, set by `AddPuzzleHandler`) are public at once - search and lists
filter only on `hide_until` - and the puzzle page shows the "waiting for review" banner (`puzzle_waiting_for_approval`,
`puzzle_detail.html.twig`) until someone approves them (corrected 2026-12-07; this line used to say "visible only to
the player who added them"). The message after saving says the same since 2026-12-29 (`flashes.new_puzzle_public`; with a
result that waits to be shown `flashes.new_puzzle_secret`, hidden-results.md §18). Until 2026-09-25 there was no UI for that - approval was SQL on
production, and backlogs went unnoticed for months. The approval queue is the UI, for admins and community
moderators.

## Where

| Route | What |
|-------|------|
| `GET /admin/puzzle-approvals` (`admin_puzzle_approvals`) | Queue of pending puzzles (all unapproved, newest first), filtered by brand (`?brand=`), 50 per page (`?page=`; a page past the end shows the last). No "approved" tab by design - who approved what lives in `puzzle_moderation_decision` |
| `GET/POST /admin/puzzle-approvals/{puzzleId}` (`admin_puzzle_approval_detail`) | One puzzle: its data, similar puzzles in the catalogue, the approve form (posts back here - a refused form comes back with what was typed and the dropped photo, 422) |
| `POST …/{puzzleId}/merge` (`admin_merge_unapproved_puzzle`) | Files a merge request and opens the merge review (CSRF `merge-puzzle-{id}`) |
| `GET/POST /admin/puzzles/add` (`admin_add_puzzle`) | "Add puzzle": a puzzle for the catalogue and nothing else (below) |
| `GET/POST /admin/puzzles/{puzzleId}/edit` (`admin_edit_puzzle`) | A moderator's direct edit of any puzzle (below) |
| `GET /admin/puzzles/{puzzleId}/history` (`admin_puzzle_history`) | The puzzle's history: every decision about it, read only (below) |
| `GET /admin/puzzle-change-requests?tab=&brand=&source=&tag=&page=` (`admin_puzzle_change_requests`) | The change request queue, filtered by brand, who filed it and tag (below), 50 per page of each tab; the merge request list `admin_puzzle_merge_requests?tab=&brand=&page=` likewise. Every moderation list pages with the shared `admin/_pagination.html.twig` (Previous / type a page + Go / Next) |
| `GET /admin/puzzle-change-requests/pictures` (`admin_puzzle_change_request_pictures`) | The picture review: proposed pictures side by side, one decision per card (below) |
| `POST /admin/puzzle-change-requests/{id}/picture-decision` (`admin_puzzle_change_request_picture_decision`) | Approve / reject one card of the picture review (CSRF `picture_proposal_decision`) |
| `POST /admin/puzzles/{puzzleId}/history/{decisionId}/restore-image` (`admin_restore_puzzle_image`) | "Restore this picture" on the history (CSRF `restore_puzzle_image`, below) |
| `GET /admin/box-text-mismatches?field=&sort=&page=` (`admin_box_text_mismatches`) | What the box says and the catalogue does not (below) |
| `POST /admin/box-text-mismatches/{puzzleId}/dismiss` (`admin_box_text_mismatch_dismiss`) | "Dismiss" one mismatch (CSRF `box-text-mismatch-dismiss`, below) |

Access: `PUZZLE_MODERATION_ACCESS` (admins + moderators), the same capability as change and merge requests -
approving new puzzles is the same job of looking after the catalogue. The `access_control` rule
`^/admin/puzzle(s/|-((change|merge)-requests|approvals))` must stay above `^/admin`. Key menu → "Puzzle Approvals".
The puzzle page's "waiting for review" banner also has a "Review" button straight to the puzzle's review, for
them only - not while a competition keeps the puzzle secret, its review is a 404 then.

## A moderator has two choices - there is no reject

A newly added puzzle almost always carries somebody's solving time, so it can never simply be deleted.

1. **Approve**, correcting the record on the way - the moderators' record form (`ApprovePuzzleFormType`, sharing
   `PuzzleRecordFormType::addNamesEditor()` / `addRecordFields()` and the names card / field / image / note partials):
   every name in the names editor (main title, its language, other names with theirs - docs/features/puzzle-names/),
   pieces, EAN, brand code, **a new photo of the box** (drop area + crop, `FormPhotoStash`) and a note for the history;
   every changed field is marked *Your edit*, the summary lists the corrections. Saved by `PuzzleRecordUpdater` inside
   `ApprovePuzzleHandler` (the file gets the SEO name of the *final* brand). EAN and brand code may hold several
   comma-separated codes - never reduce such a list.
2. **Merge** into the puzzle it duplicates. "Is it already in the catalogue?" shows what a search found - **similar
   puzzles, not duplicates**: any shared EAN (the `e:` lines of the search keys, leading zeros aside -
   `custom_puzzle_search_codes_trgm`), or the same piece count and a similar name - every name of the new puzzle
   against every name of the other, main titles and other names alike (trigram; the main titles through
   `custom_puzzle_name_trgm`), ~20 ms on production data. One title is printed by many brands (prod 2026-10-04:
   Pintoo's "Tropical Paradise" 500 matched five other brands' "Tropical Paradise" 500), so each candidate says how
   likely it is (`PuzzleDuplicateCandidate::likelihood()`): shared EAN = very likely, same brand (or a brand the new
   brand probably duplicates, `brandSuggestions()`) = compare the box, another brand = usually a different puzzle -
   those are folded away in a `<details>`. Each has "It's the same puzzle - merge", plus a field to paste any
   puzzle's address or id. Merging files a
   `SubmitPuzzleMergeRequest` with the moderator as reporter and redirects to the **existing merge review**
   (`?return=` back to the queue), where survivor, name, codes and image are settled and every solving time,
   collection item, listing, etc. moves over (`ApprovePuzzleMergeRequestHandler`, audited in `puzzle_merge_audit`).
   - The survivor **inherits approval**: if any merged puzzle was approved, the merged result is approved too -
     an unapproved duplicate with more times can survive without pulling the approved puzzle out of the catalogue.
   - A moderator is not notified about their own merge request.

## Brands

`AddPuzzleHandler` creates a new, unapproved `Manufacturer` whenever the brand field is not an existing id, and
other players' unapproved brands are hidden in the picker - so players create the same brand again and again
("Lluneta Puzzles" ×7 in September 2026). For a puzzle whose brand is new, the approve form asks what it is
(`PuzzleApprovalBrandChoice`):

| Choice | Effect |
|--------|--------|
| `merge_into` | The new brand duplicates an approved one: **all** its puzzles and the change requests proposing it move to the picked brand, what only the duplicate had (logo, EAN prefix) is kept, the duplicate is deleted |
| `use_existing` | Only this puzzle moves to the picked brand; the new brand stays (unapproved) |
| `approve` | It is a genuine new brand - approve it |

For an already approved brand, changing the brand select moves the puzzle (`use_existing`), otherwise `keep`.
Suggestions (`GetPuzzleApprovals::brandSuggestions`) = approved brands with a similar name or an EAN company
prefix (`manufacturer.ean_prefix`) matching the puzzle's EAN - the stronger signal. Only an **unapproved** brand
can be merged away here, and only into an **approved** one. The merge itself is `ManufacturerMerger`, shared with the
internal API's brand merge (any brand into any brand) - it also keeps the merged slug as a 301 redirect. A puzzle and a
change-request proposal are the only references to a brand; a new foreign key to `manufacturer` must be moved in
`ManufacturerMerger` too. Why brands get duplicated and how they are cleaned up: [`brand-duplicates.md`](brand-duplicates.md).

## Change requests - the review form

A player's "Suggest a change" (`PuzzleChangeRequest`) is reviewed at `/admin/puzzle-change-requests/{id}`
(`PuzzleChangeRequestDetailController`, GET + POST - a refused form comes back with what the reviewer typed, 422).
A pending request is approved through a form holding **the whole puzzle**: name, alternative name, brand, pieces,
EAN, brand code and image - every field editable, whether the player proposed it or not. The form is the puzzle's
record form (`PuzzleRecordFormType` + `PuzzleRecordFormData`; partials `admin/_puzzle_record_fields` / `_image` (carries
`image-editor` itself) / `_note`),
shared with the direct edit below.

**Turning the picture** (a player's ask, 2026-12-22): a sideways picture needs no new photo. "Suggest a change" shows
the current picture with ⟲ ⟳ (`picture_turn_controller.js`, hidden field `pictureTurn` = 90 / 180 / 270, `PictureTurn`);
the handler turns the stored picture itself (`ImageOptimizer::turned()`, same format and quality) and files it as the
proposed image like an uploaded one - locked, reviewed and approved the same way. A new photo goes before a turn; the
record version refuses a turn of a picture replaced meanwhile. Every photo drop area (this form, the add form, the
admin's) also has a Rotate button on a newly chosen photo (`file_drop_area_controller.js`, `assets/photo_turn.js` - no
modal, so it works inside one), and so has the box photo in multiscan.

- **Prefilled**: the proposed value where the player proposed a change, the puzzle as it is now everywhere else
  (`PuzzleRecordFormData::fromChangeRequest()`). "Current" is the live puzzle; when it changed since the proposal,
  the value at the time is shown too.
- **The proposal never mixes with the reviewer's edits**: a proposed field shows *Current* and *Proposed by the player*
  next to the input, and `puzzle_record_controller.js` marks every field live - *Proposed* (orange, the
  proposal goes in), *Your edit* (indigo `accent` - the theme's primary is too close to orange), *Keeping current*
  (the proposal is struck through) - with "Use proposed" / "Keep current" / "Undo my edit" links. Above the approve
  button a summary lists what approving saves and which proposals are not applied.
- **Image**: the picture now and the proposed one (thumbnails open in the lightbox), the four answers of
  [puzzle-pictures.md](puzzle-pictures.md) as radios (only when an image was proposed), and a drop area (`file-drop-area`, cropping via `image-editor` like the add form). A dropped photo is used
  automatically (`PuzzleImageChoice::Upload`, `PuzzleRecordFormData::toValues()`) - picking an answer
  again drops it. The field is `puzzlePhoto` so `FormPhotoStash` keeps it on a refused submit. The file gets the SEO name
  built from the *final* brand, name and pieces.
- The EAN goes through `EanList` like the add form (codes the puzzle already carries pass).
- An optional **note for the history** goes into the decision log.

`ApprovePuzzleChangeRequest` carries the reviewer's values as `PuzzleRecordValues`; the internal API still sends
`selectedFields` (those fields as proposed where the request changes them, the rest unchanged), which the handler turns into the same values. Both
are saved by `PuzzleRecordUpdater` - **the one place that writes a puzzle's record** for an approval and a direct edit:
first the record version the form was loaded with is compared with the puzzle (`PuzzleRecordVersion` - a hidden field
on the edit and approval forms; a save over a record somebody changed meanwhile is refused with
`PuzzleChangedMeanwhile`, 422, and the form comes back with what was typed), then everything is validated
(`InvalidPuzzleValues`, 422), then applied, and it returns the `before` / `after` snapshots the decision log keeps (+ the
image choice, + `selectedFields` from the internal API). Every message changing a puzzle's record is
`SerializedByLock` on `puzzle-<id>` (`PuzzleRecordVersion::lockKey()`), so two saves never check at the same moment.

### Several proposals at once

Any number of change requests of one puzzle may wait at once, **also several for one field** (since 2026-12: a player who
knew better was shown "Waiting for review" and could not say so; 2026-11-23 to then one per field, before that one per
puzzle). The moderator sees them beside each other and decides. The fields are listed in one place, `Value\PuzzleProposalField` (the internal API's `selectedFields` names; a new
proposable field is a new case there + a line in `PuzzleProposalChanges`).

- **What a request changes** (`Value\PuzzleProposalChanges`, from `PuzzleChangeRequest::proposedChanges()` /
  `PuzzleChangeRequestOverview::proposedChanges()`): a field whose proposed value differs from the request's own
  original - the codes compared as lists (`EanList` / `BrandCodeList`), the image whenever one is proposed, the names
  by their diff. A request stores a whole snapshot (name, brand, pieces always; older ones the codes too), so a stored
  value alone never means "proposed".
- **Every field of "Suggest a change" stays open.** Under it stands what waits (`GetPendingPuzzleProposals::locks()` →
  `PendingProposalLocks::$waiting` → `WaitingSuggestionWords`, `puzzle-report/_waiting_values.html.twig`): "Waiting for
  review: 1500", never who; of codes and names only what comes and what goes, in words, never a minus: "19432-A instead of
  19432" when one code goes and one comes, else what comes and then "remove 19432" for each that goes; a photo only as
  "a new photo" or "a picture of the box" - nobody approved it yet. Two lines at most until "Show more".
- **The same value is not filed twice** (`PuzzleProposalChanges::alreadyWaiting()`, in the handler under the puzzle's
  lock): codes and names count as the same when each of them comes or goes in some waiting request, a photo never is.
  Nothing else suggested: `SuggestionWaitsAlready`, the form comes back (422) with what was typed and a thank-you. Partly:
  the rest is filed and the thank-you names what was not sent again. The names belong together: one of them new, all go.
- **What is said about the box picture is a request of its own** (`boxImage` = a new one, `boxImageWrong` = the one of today
  is wrong), also when sent with other changes: two requests, two waiting places ([puzzle-pictures.md](puzzle-pictures.md) "What players do").
- **At most five waiting per player and puzzle** (`TooManyWaitingSuggestions`), so nobody fills the queue; admins and
  moderators, the internal API and the image pipeline have no limit. The scanner's quiet proposal (`proposeOnly`) stops
  there without a word - nobody asked for it.
- **"Take it back"** under the player's own waiting suggestion (`WithdrawPuzzleChangeRequest`, a POST with a question; a
  request goes as a whole, so with several things in it the question names them). The tapped line itself
  answers, at its place (`_taken_back_stream.html.twig`). It closes as `outdated` with the reason `withdrawn`, its picture
  and a brand it created and nobody uses are deleted; the review and the history say "Taken back". Also when it is with the
  team. Never one the internal API filed in the player's name.
- **The review** shows what other waiting requests propose for the same field beside this one's proposal, below it on a
  phone (`OtherProposal::besides()`, `admin/_other_proposal.html.twig`; "The same player also suggests" when it is one
  person): codes as "+ code" / "- code" in both, so they compare; pictures small beside each other, a tap opens them big.
  A card of the picture queue says when another picture waits for the puzzle. When one went in, the next one's rejection
  has "Thank you - another suggestion for this went in." ready (`RejectPuzzleChangeRequest::ANOTHER_WENT_IN`). With exactly that
  reason the bell and the push say "Another suggestion was used this time. Thank you!", grey, not "rejected"
  (`PlayerNotification::lostToAnotherSuggestion()`); a reason the moderator changed stays a rejection with that reason.
- **The internal API keeps one at a time per field** (`PendingProposalLocks::heldForAutomationAmong()`): `409
  pending_proposal` with the refused `fields`, never for the names - an automated caller comes again.
- **A duplicate report and a suggestion never wait for each other** (since 2026-12; a player could not add a name because
  somebody had reported a duplicate, and most reports wait for weeks). A merge takes the waiting suggestions along
  (`PuzzleChangeRequest::puzzleMergedInto()`), so nothing is lost by taking both:
  - The form says on top "We are checking whether this is the same puzzle as X" (`PendingProposalLocks::$reportedSameAs`,
    `puzzle-report/_reported_same.html.twig`; never a secret puzzle, and not on a form that came back with a reason - One
    Notice Rule) and every field stays open.
  - A report is taken while suggestions wait. Exactly the same puzzles reported again are not filed twice
    (`SubmitPuzzleMergeRequestHandler` throws `PuzzlesReportedAsTheSameAlready` with the waiting request): a player is
    thanked, a moderator is led to the waiting review. One puzzle more or less is another question and is filed.
  - The merge review lists what waits for its puzzles (`GetPuzzleChangeRequests::pendingOfPuzzles()`).
  - **The internal API keeps waiting for both** (`PendingProposalLocks::heldForAutomationAmong()`: `409` for every field
    but the names while a merge request is pending; it also files a report that waits already) - its contract did not
    change, an automated caller simply comes again.
- **Who suggested it** follows their profile's setting on the waiting list a player sees
  (`GetPendingPuzzleProposals::forPuzzle()`: the page and its window; the form never says who): a player
  private to the viewer is a "Hidden Puzzler" without a code (`PrivateProfileAccess`), one the viewer blocked is not
  mentioned while the suggestion stays listed (`HiddenPlayers`), the viewer's own names them. Moderators read
  `forModerators()`: everybody by name. Pinned by `PrivateProfileCanaryTest` and `BlocklistCanaryTest`.
- **Approval applies only this request's changes.** The internal API path (`selectedFields`): a selected field the
  request does not change keeps the puzzle's value now (`ApprovePuzzleChangeRequestHandler::proposedValues()`), so
  "approve every field" never writes a snapshot back. The admin review: the form starts from the puzzle as it is now
  with only this request's changes on it (`PuzzleRecordFormData::fromChangeRequest()`), so untouched fields carry the
  current values, and the record version refuses a save over a puzzle changed after the page was rendered - a
  moderator's own edit of any field still wins. The review lists the other waiting proposals of the puzzle.
- **Codes add up like the names** (`EanList::withChangeOf()` / `BrandCodeList::withChangeOf()`, in both approval paths): an
  approval adds the codes the proposal adds and removes the ones it removes - a code the puzzle got while it waited stays.
  Until 2026-12 the proposed list replaced the puzzle's, so an older suggestion silently removed a newer code. While the
  puzzle still has the list the player saw, the result is exactly the proposed one, its order too. The review card's "Use
  proposed" gives the same list. Two lists that no longer fit the column together are refused (`InvalidPuzzleValues`).
- **Changed since proposed:** a field this request changes that the puzzle has another value of now than when it was
  filed (another proposal, an edit or a merge got there first; codes only when the proposal takes one away, added ones are in
  nobody's way) is named above the review form
  (`PuzzleChangeRequestOverview::changedSinceProposed()`) next to the per-field "When proposed" line, never overwritten
  silently by a default.
- **Already done** (`PuzzleChangeRequest::nothingLeftToApply()`) looks at the changed fields only - another request's
  approval no longer keeps a request open through its stale snapshot.

### No barcode on the box

Some boxes carry no barcode at all (World Series competition puzzles, Alejandro's puzzles, Elena Essex, older Sunshine
Puzzles 99 pcs - newer prints of some do have one); they used to sit in "EAN missing" forever. Since 2026-11-23 it is a
proposable field like any other (`PuzzleProposalField::EanAbsent`, `selectedFields` name `eanAbsent`):

- **Stored on the puzzle** as `puzzle.ean_absent_confirmed_at` (nullable timestamp - when a moderator confirmed it; who
  did is in the decision log). Set and cleared only by `Puzzle::confirmEanAbsent()` (refused while the puzzle has an
  EAN); **any EAN stored clears it** - in `Puzzle::updateProductIdentifiers()`, the one way codes change, so every path
  (an approved EAN proposal, a moderator's edit or approval, the scanner's `LinkEanToPuzzle`, a merge, the internal API)
  does it without knowing.
- **Proposed** in "Suggest a change" by the checkbox "The box has no barcode (EAN)" under the EAN inputs - offered only
  while the puzzle has no EAN and is not confirmed yet; ticked, the EAN inputs are hidden and disabled
  (`ean_absent_controller.js`), and the form refuses an EAN with it (422, `puzzle_report.form.ean_absent_with_ean`). A
  confirmed puzzle shows "Confirmed: this box has no barcode" and keeps the EAN inputs for a newer print. Internal API:
  `"eanAbsent": true`. Stored as `puzzle_change_request.proposed_ean_absent` (true / null) + `original_ean_absent`.
- **Locked together with the EAN** (`PuzzleProposalField::lockedTogether()`): they say the opposite of each other, so a
  pending proposal of either keeps both from being proposed; the locked EAN shows "Waiting for review: no barcode on the
  box".
- **Approved** by an admin or a community moderator: the review has a "No barcode on the box" card next to the EAN
  (prefilled per "current state + this proposal's changes"), the internal API applies it when `eanAbsent` is selected.
  Approving it on a puzzle that got an EAN meanwhile is refused (`InvalidPuzzleValues`, named in "Changed since
  proposed"). Moderators set or clear it directly in the edit and the approval queue too (`PuzzleRecordValues::$eanAbsent`,
  null = keep). The record snapshot of the decision log holds `eanAbsent`, the history shows "No barcode on the box".
  `PuzzleRecordVersion` includes it only while set, so no version of an unflagged puzzle changed.
- **Shown** on the puzzle page's details as "No barcode on the box" where the EAN would be; "Puzzles needing improvement"
  never lists such a puzzle as "EAN missing" (docs/features/puzzles-needing-improvement.md). Not in API v1.

### Artists

Since 2026-12 the puzzle's artists are a proposable field (`PuzzleProposalField::Artists`, `selectedFields` name
`artists`; design of record docs/features/artists/README.md "Suggest a change"): the whole ordered list, optional - an
empty picker on a puzzle without artists proposes nothing. Stored as `puzzle_change_request.proposed_artists` (jsonb
`[{id, name}]`, null = not proposed, `[]` = remove every artist) + `original_artists` (the puzzle's when filed); a new
name stays a name until approved, so a rejected or outdated proposal creates nothing. Locks while pending ("Waiting for
review: <names>"), its own card in the review, applied by the internal API when selected; outdated once the puzzle has
the proposed artists in that order. Artist merges repoint the stored ids (`ArtistMerger`).

### Filters - brand, who filed it, and tags

The queue filters by `?source=player|internal_api|image_pipeline` (`puzzle_change_request.source`, a row from before the
column counts as a player's) and by `?tag=` (one of `puzzle_change_request.tags`, e.g. `artwork_crop` - the select offers
every tag stored), server-side in `GetPuzzleChangeRequests` (`PuzzleChangeRequestFilter`); the status tabs and their
counts keep the filter, an unknown value switches it off. Rows filed by the image pipeline or the internal API carry a
badge, the pipeline's confidence and its tags (`admin/_change_request_source_badge.html.twig`, the model version on hover).

**Brand** (`?brand=<manufacturer id>`, `ModerationBrandFilter`, field `admin/_brand_filter.html.twig`) is on all four
lists: change requests, the picture review, merge requests and new puzzles - moderators work one brand at a time, with
the brand's website open. The choices are the brands of the open tab with their counts, most first, under the same rules
as the list (no brand only a secret competition puzzle has); the selected one stays with 0 left. A change request
counts for the brand its puzzle has now, a merge request for the brand of **any** of its puzzles, new puzzles include
brands not approved yet.

**A decision comes back to the list as it was filtered**: a row links its review with `?return=` (the list's address with
filters, tab and page), and approve, reject, "Not sure", a refused decision and the merge started from a new puzzle keep it
(`ModerationReturn`, checked by `ReturnUrl`; without it the bare list).

### Picture proposals - the picture review

`/admin/puzzle-change-requests/pictures` (`PuzzleChangeRequestPicturesController`, linked from the queue as "Review
pictures side by side" while there is any): every pending request proposing a picture, by default the image pipeline's
artwork crops (`?tag=artwork_crop`; `?tag=all` = every proposed picture, `?source=` as the queue), **highest confidence
first** (no confidence last, then by filing), 24 a page. Admins and moderators (`PUZZLE_MODERATION_ACCESS`, under the
`^/admin/puzzle-…change-requests` rule); not behind the Insights flag. English like the other review pages.

- **One card per request** (`admin/_picture_proposal_card.html.twig`): the puzzle's picture now and the proposed one side by side, `puzzle_medium` thumbnails, lazy-loaded, the lightbox for full size; which box picture it has now; the badge
  with the confidence and the model version; the four answers ([puzzle-pictures.md](puzzle-pictures.md)), one tap decides; a box picture called wrong has two, keep (4) and take away (5);
  "Keep as it is, with a reason of your own" folded underneath; links to the request and the puzzle's history.
- **Decisions go through the existing messages and are recorded as today** (decision log, karma, notification):
  the first three = `ApprovePuzzleChangeRequest` with `selectedFields: ['image']` and the `PictureAnswer` (the proposed picture only, everything else as
  the puzzle has it now; the card's `PuzzleRecordVersion` - a puzzle saved since the grid loaded refuses it; the image
  pipeline's picture is archived first, a crop of a picture the puzzle no longer has is refused - the card says so and
  only "Keep as it is" works); "Keep as it is" = `RejectPuzzleChangeRequest` with the moderator's reason, or the default
  "Thank you - the current picture stays." (`DecidePictureProposalController::DEFAULT_REJECTION_REASON`).
- **A picture only.** A request that proposes more than a picture (a player's photo together with a name, pieces, EAN,
  brand or brand code) shows "Also proposes: … - open the request" and no active buttons, and the decision endpoint
  refuses it (`PuzzleChangeRequestOverview::proposesOnlyAPicture()`): approving here would apply only the picture and
  rejecting would refuse the valid fixes with it.
- **No page reload:** Turbo submits the card's form and the answer is a Turbo Stream replacing only that card (decided,
  or still pending with what stopped it - 422). Without JavaScript it redirects back to the same grid page with a flash
  (303). A decided card stays until the page is loaded again.
- **Keys** (`picture_review_controller.js`, hints above the grid from 768 px): <kbd>J</kbd>/<kbd>→</kbd> next card,
  <kbd>K</kbd>/<kbd>←</kbd> previous, <kbd>1</kbd> to <kbd>4</kbd> the answers (<kbd>A</kbd> = 1, <kbd>R</kbd> = 4,
  as before the four), <kbd>O</kbd> open the request. An answer acts on the focused card and moves the focus to the next pending one at once; a held key does
  not repeat, a card whose decision is on its way is not decided again, nothing reacts while typing in a field or with a
  modifier key, and up/down keep scrolling.

## Editing a puzzle directly

Admins and moderators change any puzzle without the change request round: "Edit puzzle" on the puzzle page (a button
row under the actions + the ⋯ menu, `is_granted('PUZZLE_MODERATION_ACCESS')`; labels in all 6 locales) opens
`/admin/puzzles/{id}/edit` (`EditPuzzleController`). The same record form as the review, without a proposal, with every
name in the names editor (`PuzzleRecordFormType::addNamesEditor()`, `templates/puzzle/_names_editor.html.twig`) - every
changed field is marked *Your edit*,
the summary lists what saving changes, an optional note explains why. Pending
proposals for the puzzle are listed above the form (a fix someone proposed is better approved - it tells them).
`EditPuzzle` → `EditPuzzleHandler` → `PuzzleRecordUpdater`, logged as `puzzle_edited` with before/after; an edit that
changes nothing records nothing. Success redirects to `?return=` (the puzzle page). Works for unapproved and hidden
puzzles too (`GetPuzzleRecord` hides nothing).

## Adding a puzzle directly

Every other form adds a puzzle together with something of the player's (a time, a collection, a round). Admins and
moderators add just the puzzle at `/admin/puzzles/add` (`AddCataloguePuzzleController`; key menu → "Add puzzle", the
button on the approval queue, "Add puzzle" of an unknown barcode with `?ean=`). A page of its own, not a mode of the add
form: that one must never break, and nearly all of it is about the result.

- **Fields**: every name with its language, brand (any, or a typed new one), pieces, EANs with the barcode scanner, "no
  barcode on the box", brand codes, artists, the photo of the box, "Hidden until", a note for the history. Only name,
  brand, pieces and the photo are required (no new puzzle without a photo of its box; the handler refuses it too). Every field always shows; nothing depends on another one.
- **Approved at once** (`AddApprovedPuzzle` with `source = admin_ui`, shared with the internal API), logged as
  `puzzle_approved` with `details.addedApproved`. An unapproved brand is approved with it (`brand_approved`): the queue
  shows brands by their unapproved puzzles, so nothing else would ever bring it up. Karma counts the puzzle once.
- **"Is it already in the catalogue?"** is asked by the form, since no queue will: `possibleDuplicatesOfNew()` (the
  queue's own comparison) on the values typed. A likely one (same EAN, or a similar name of the same brand and pieces)
  is shown and the puzzle saved only with "No, it is a different puzzle" ticked - the tick carries the ids shown, so a
  corrected form that meets another puzzle asks again. The EAN of a competition's secret puzzle is refused without
  naming the puzzle.
- **Hidden until** (a day and time in a zone, stored in UTC): the whole puzzle (`hide_until` + `hide_image_until`) or only
  its picture and codes (`hide_image_until`). It is hidden **by hand** like a Ravensburger placeholder
  (docs/ravensburger-puzzle-month.md), not kept secret by a competition (`PuzzleSecrecy`): in no list, search, scan or
  Home feed - and a brand with nothing but hidden puzzles in no brand picker but the moderator's own - but its page opens to whoever has the link, and it cannot join a round before its moment
  (`PuzzleHiddenByHand`) - a round's secret puzzle is added in the round. Its photo gets a file name that says nothing
  (`PuzzleImageStorage`). There is no page to change the date later.
- **Sent twice** (Back, a second tap): the form carries the new puzzle's id, the second one changes nothing and says so.
- "Then add another one" opens the form again with the same brand and pieces.

Tests: `tests/Controller/Admin/AddCataloguePuzzleControllerTest.php`, `AddApprovedPuzzleHandlerTest`.

## Merge requests - the review

`/admin/puzzle-merge-requests/{id}` shows the reported puzzles side by side (lightbox images, what differs between
them highlighted, solving times, a History link each) and lets the moderator pick **which one keeps its address**
("Keep this one", default = most solving times). The names are the names editor (docs/features/puzzle-names/),
started from every name of all the puzzles (`PuzzleMergeNames`: the survivor's main title, each other main title in
the language the reporter gave it); brand / pieces come with one-click choices from the reported puzzles where they
differ (`merge_review_controller.js`); EAN and brand code are the union (never reduce the list). The summary above the
button says what approving keeps, deletes and moves. Brand picker = every brand (`allIncludingUnapproved()`,
autocomplete). Image: one of the reported puzzles' images (a choice when more of them have one), or a **new photo**
dropped in the same card - used instead of all of them (`ApprovePuzzleMergeRequest::$uploadedImage`, stored by
`PuzzleImageStorage` like the record form's upload, named after the merged brand/name/pieces; cropped with
image-editor). "Keep the other one as the box picture" in the same card: [puzzle-pictures.md](puzzle-pictures.md) "Merges".
Optional note → `ApprovePuzzleMergeRequest::$decisionNote`. The form (`PuzzleMergeReviewFormType`)
posts back to the page (422 keeps what was typed, the dropped photo too - `FormPhotoStash`) and carries every puzzle's
record version - a puzzle saved in between refuses the merge. The approval queue's "merge" can say which language the new puzzle's name is in.

A request names its puzzles as a list of ids, as reported. Another merge may have merged one of them since: the
review, the approval and the internal API queue read the reported puzzles **as they are now** (`MergeRequestPuzzles`
over `GetCurrentPuzzleIds`: a merged puzzle leads to its survivor through `puzzle_redirect`, one deleted without a merge
is gone) - "B was merged into C since it was reported" and C is reviewed in B's place. The approval refuses a request
that is not pending or has fewer than two puzzles left. A pending request with fewer than two puzzles shows "Nothing
left to merge" and the Reject button - normally it is closed as already done first (next section).

### Verify before you merge

Jan (2026-12-04): the pending merge review (two or more puzzles) and the pending change-request review open with a red
box (`admin/_moderation_traps.html.twig`) whose key takeaway is **"Always verify. Never assume the proposal is right."**
- a proposal is a player's guess, and a merge deletes a puzzle. Below it the common traps; one that applies gets an
"Applies here" badge (and the summary line "A trap applies"): **Wasgij** (box picture ≠ puzzle picture, look-alike
titles, the series reuse numbers - marked when a name or brand says Wasgij), **the same image in different piece
counts** (marked when the merged puzzles' piece counts differ / a change request changes the piece count) and **the same
EAN** does not prove the same puzzle (some brands reuse EANs - marked when a change request changes the EAN).

Collapsible (Jan, same day: "way too big"): a `<details>` with the collapsible-hint pattern
(docs/features/hint-dismissing.md) - open until the reviewer clicks "Got it", stored per player as
`HintType::ModerationVerifyTraps`; from then on only the red summary line shows, a click opens it again.

**"This may be one bag of a bigger puzzle"** (2027-01-01) stands under the traps of a change request that more than doubles the
pieces of a puzzle people have results on (`PuzzleChangeRequestOverview::mayBeOneBagOfABiggerPuzzle()`). Big puzzles come in bags,
and a bag is a puzzle of its own: turned into the whole one, it would count every solved bag as the whole. Always open, never
folded with the traps. The moderator looks at the picture; when it is a bag, the whole puzzle is added as a new one.

### Who has results on more than one

Asked by Simona (2026-12): "what if the same person has a time on both puzzles?" The review answers it before anybody
approves, under the reported puzzles: **People with results on more than one of these puzzles** (`PuzzleMergeOverlap`,
partial `admin/_puzzle_merge_overlap.html.twig`) - every person (a solo result's player or a registered member of a
pair/team result; guests and tracker-less imports are nobody) with results on two or more of the puzzles, their results
per puzzle, and what the merge does with them. Read-only, there is nothing to choose: the merge moves every result and
**never merges or deletes one** - players own their results (docs/features/duplicate-results.md), so the existing
machinery takes over once the results sit on one puzzle:

- **The same time twice** → a duplicate case, predicted with the detection's own code: `GetDuplicateCandidates::acrossPuzzles()`
  (the puzzles count as one, only pairs whose copies sit on two different puzzles now - twins on one puzzle are cases
  already) + `DuplicateClassifier`. Certain = one copy removed by the next daily `detect-duplicate-results` (the save-time
  detection right after the merge only records cases; the player is told and can undo it), strong = banner + e-mail with
  the older copy preselected, possible = "Review your results" only.
- **First tries on two of the puzzles** → a first-try conflict the player resolves on "Review your results".
- **Different times** → separate solves.
- Nobody on more than one puzzle → one line saying so.

It does not depend on which puzzle keeps its address, so it is computed once; shown only while the request is pending
with two or more puzzles (the moderator's read-only "With the team" view too). Moderation tooling: the blocklist does
not apply (`BlocklistQueryCoverageTest`), a private player hidden from the reviewer is a row "A private player" with
only what will happen - no name, no times. `PuzzleMergeOverlapTest` pins that the prediction equals what the detection
finds once the results are moved.

### Reverting a merge (admins)

An approved merge can be undone from the request's page: **"Revert this merge"** (admins only - `ADMIN_ACCESS`, a
confirmation modal with an optional note; moderators do not see it). `RevertPuzzleMergeRequestHandler` works from the
merge's `puzzle_merge_audit` row (2026-11-15, Bibi's two Moominhouse boxes):

- the merged puzzle is created again **under its own id** from the snapshot before the merge (names, codes, brand,
  pieces, picture - a merge deletes no picture file, adder and added date, approval), and its `puzzle_redirect` goes,
  so its old address works again;
- every row the merge moved (the inventory's ids: results, collection/wishlist/sell-swap items, lendings and their
  transfers, sold items, round puzzles, conversations, stopwatches, change requests, borrow/listing asks, import
  pairings, tags it added) goes back when it is still on the survivor. Results move with `returnAfterMergeRevert()`
  (statistics of both puzzles recalculated, the prediction forgotten), XP and badges are rebuilt for every member;
- the survivor gets back each field the merge changed (names, pieces, EANs, brand codes, brand, picture, approval)
  **unless that field was changed after the merge** - then the newer value stays (`keptOnSurvivor` in the decision);
- rows the merge deleted as duplicates do not come back (the audit has their ids only), and what was logged on the
  survivor after the merge stays there - nothing tells it apart. Other requests the merge closed as outdated stay closed.

The request becomes `reverted` (`PuzzleReportStatus::Reverted`, listed under Approved with a "Reverted" badge,
`reverted_at` / `reverted_by_id`), a `merge_request_reverted` decision is recorded (history of both puzzles: "Merge
reverted"), the reporter's karma for it goes (only `approved` counts) and `KarmaDerivation` stops treating the
restored puzzle as a merged-away copy. **Refused:** merges approved before the audit existed (2026-09-16) and merges of
several puzzles at once (the inventory does not say which row came from which puzzle) - revert those by hand.

Offers and sales of a whole box have their own rules for the merge and the way back: `docs/features/multi-box/README.md`
"Offering a whole box" (`MergedPuzzlesInOffers`).

## Outdated requests - "Already done"

Requests the catalogue already took care of close by themselves, so the queues hold only work
(`OutdatedPuzzleRequests`, status `PuzzleReportStatus::Outdated` + `outdated_reason`, tab **Already done** on both
queues). Jan, 2026-10-07: a one-time cleanup is no solution - it happens again.

- **Merge request** with fewer than two of its puzzles left: `already_merged` (other merges joined them -
  `survivor_puzzle_id` = the puzzle they are now, `outdated_by_merge_request_id` = the merge that did it) or
  `puzzles_gone` (a puzzle deleted without a merge).
- **Change request** whose puzzle has every value it proposes already: `already_applied`
  (`PuzzleChangeRequest::nothingLeftToApply()` - errs on "something left": a proposed image, a created brand that is
  gone, other names whose diff still changes something stay for a moderator).
- **Who closes them:** whatever makes them outdated, in its own transaction - a merge
  (`ApprovePuzzleMergeRequestHandler` → `afterMerge()`: every other pending merge request naming a merged puzzle, and the
  survivor's pending change requests), a saved record (`afterRecordChange()` from `ApprovePuzzleChangeRequestHandler`,
  `EditPuzzleHandler`, `ApprovePuzzleHandler`). Safety net: `myspeedpuzzling:close-outdated-puzzle-requests`
  (daily on lily, `CloseOutdatedPuzzleRequests`) runs the same rules over every pending request and logs a **warning**
  when it closes anything - that means something went around the handlers (SQL, a writer not wired in).
- Nobody decided, so `reviewed_by` stays null and the log row has no decider (`source = automatic`,
  `merge_request_outdated` / `change_request_outdated`, a line in the puzzle's history). Not "rejected" (that tells the
  reporter they were wrong), not "approved" (that claims a review that never happened).
- **Who reported a duplicate is told nothing** - nobody judged the report, and what it asked for happened. **Who suggested
  a change finds one quiet line in the bell** (`NotificationType::PuzzleChangeRequestAlreadyApplied`, no push; since
  2026-12): with several suggestions for one field theirs may close because somebody else's went in, and one that is just
  gone would look lost. Only a player's own suggestion, never one of the internal API or the image pipeline.
- **Taken back by the player** is the same status with the reason `withdrawn` - no bell line, they did it themselves.
- Before this, a stuck merge request had no buttons at all ("All reported puzzles have been deleted"), and kept
  blocking new suggestions for its remaining puzzle (a merge request held every field for players too then).

**Change requests move with a merge.** A merge says the two records were the same puzzle, so every change request of a
merged puzzle - pending or decided - moves onto the survivor (`PuzzleChangeRequest::puzzleMergedInto()`, ids in the
merge audit's `migrated.changeRequests`) and remembers where it was filed (`merged_from_puzzle_id`, "Filed on X, which
was merged into this puzzle since" on its page). Its original values stay the merged puzzle's - the review shows where
they differ from the puzzle now. The foreign key no longer cascades: until 2026-10 a merge silently deleted the merged
puzzle's change requests, pending ones with no decision and no word to the reporter. Now any other deletion of a
puzzle with change requests fails instead. `PuzzleMergeForeignKeyCoverageTest` lists every foreign key to `puzzle`
with what a merge does with its rows - a new one fails until somebody decides.

## A puzzle's history

`/admin/puzzles/{id}/history` (`PuzzleHistoryController`, `GetPuzzleHistory`) - who changed, approved or merged what,
and when, newest first, **read only** (there is no write path to the log). Built from:

- every `puzzle_moderation_decision` row of the puzzle, plus the merge that folded it into another puzzle
  (`details.mergedPuzzleIds`) - so a merged-away puzzle keeps a history page, named as the log last saw it;
- before/after tables from `details.before/after` (edits, change requests approved since 2026-10-04, approvals),
  a merge's survivor before/after + what moved (`puzzle_merge_audit`), the proposal of older change requests
  (`appliedFields` when the internal API recorded them, else "not recorded back then");
- change requests decided without a log row - EANs written straight from a barcode scan (`LinkEanToPuzzleHandler`
  approves its own change request as the record);
- "Added by" from the puzzle row.

Linked from the puzzle page, the edit page, the change request page and every puzzle of a merge review.

### Restoring a picture

Every line of the history that replaced a picture (a direct edit, an approved change request, an approval with a new
photo, a merge that changed the survivor's picture, an earlier restore) offers **"Restore this picture"** under its
*Before* thumbnail - unless the puzzle has that picture now, or its picture is hidden (`hide_until` /
`hide_image_until` in the future: a secret competition puzzle never shows the history to moderators anyway, and a
placeholder's restored file would get a name made from its public record). The action opens an in-place confirmation
(`<details>`, works without JavaScript) and posts `RestorePuzzleImage` (CSRF, `SerializedByLock` on the puzzle like every
record writer); the history comes back with a flash.

`RestorePuzzleImageHandler` puts back exactly what the history line shows (`PuzzleHistoryEntry::$previousImage`, from
`GetPuzzleHistory` - one rule for the button and the write): copied from the **originals archive** when that approval
kept a copy (`originalArchivePath`, image pipeline approvals), else from the old object itself, to a **new file name**
(`PuzzleImageStorage::useCopyOf()` - never a name written before: the image caches key on it, and the new fingerprint
makes the image analyses run again). Nothing is deleted: the object it was copied from, the replaced picture and the
archive copy all stay. **So a clean-up of the storage never deletes a replaced puzzle picture:** the general one
(`DeleteUnreferencedStoredFiles`) also asks `GetStoredFileReferences::neededByHistoryAmong()` - the decision log, the
merge snapshots, the archive. The one exception is the guessable old name of a puzzle that became secret
(`DeleteObsoletePuzzleImage`): it goes although a log names it, and that line can then not be restored.

Saved through `PuzzleRecordUpdater` as a moderator's direct edit (`PuzzleImageChoice::Restored`,
every other field as the puzzle has it now; only an admin for a secret puzzle), logged as `puzzle_edited` with
`details.image = restored`, `restoredFromDecisionId` and `restoredFrom` (the stored object copied) - the history shows
it as **"Picture restored"** (`PuzzleHistoryEntryKind::ImageRestored`), itself restorable, and it counts as a direct
edit for karma. Refused with nothing changed (`PuzzleImageNotRestorable`, a flash) when neither the object nor an archive
copy exists any more, the line replaced no picture, or the puzzle's picture is hidden. Web only - the internal API has
no restore endpoint. A restored picture has a new file name and so a new fingerprint: the image pipeline's "never twice"
memory is per picture (fingerprint), so it may propose a crop of the restored picture again.

Beside it stands **"Use as the box picture"**: the earlier picture goes beside the main one instead of replacing it
([puzzle-pictures.md](puzzle-pictures.md)).

## Box-text mismatches

**Experimental - admins only since 2026-12-04** (Jan): hidden from moderators (no key-menu / app link, no section in the
moderator guide, the routes fall under the catch-all `^/admin` = `ADMIN_ACCESS`). The moderator behaviour below (no
hidden puzzles, 404 on their dismiss) stays in the code for when it opens to them again: re-add the `access_control`
rule, `PUZZLE_MODERATION_ACCESS` on both controllers, the links and the guide section (git history of this change).

`/admin/box-text-mismatches` lists what the box says - piece counts, EANs, brand codes, brand names, read from the box
picture by the image pipeline's `box_text` analysis (OCR + barcodes, [`insights/image-taxonomy.md`](./insights/image-taxonomy.md)
§11.2) - and the catalogue does not. Jan's decision (insights README §3): **never an automatic change proposal** (boxes
say 500 when the puzzle really has ~550, OCR misreads): moderators look, fix the record themselves through the direct
edit ("Edit puzzle", back to the list), or **Dismiss**.

- **Detection** (`myspeedpuzzling:detect-box-text-mismatches` → `DetectBoxTextMismatches`): every puzzle's `box_text`
  analysis of its **current** picture next to its record, compared by `BoxTextMismatchDetector`; the result replaces
  the derived table `box_text_mismatch` (one row per puzzle and field, set-based - `BoxTextMismatchWriter`). A field
  is a mismatch when the box names values and **none** of them is the catalogue's; nothing read is no mismatch, an
  empty catalogue field with a value on the box is one ("Nothing" in the list).
  - Pieces as numbers; a multi-pack "2×500" fits 500 and 1000.
  - EANs through `EanList` - the catalogue's own form (barcodes without leading zeros: a UPC-A read with its zero is
    the stored 11 digits), any of several stored EANs.
  - Brand codes through `BrandCodeList` and their search form (`SearchText::code()` - case, dashes and spaces do not
    matter), plus `BrandCodeCheckDigit::aliases()` (the EAN check digit some brands print after the code).
  - Brands: the catalogue brand names the analysis found on the box (it only looks for those) vs the puzzle's brand,
    after trim, collapsed whitespace and lower case.
- **Dismiss** = `DismissBoxTextMismatch` → `box_text_mismatch_decision` (puzzle, field, `value_key` = the box's values,
  canonical and sorted, joined; who, when). A dismissed mismatch never returns while the box reads the same; a value
  read later is a new mismatch. Dismissing twice changes nothing. Not a catalogue decision (no
  `puzzle_moderation_decision` row) and **no karma** - karma is for an accepted contribution that changes the puzzle
  database, a dismissal changes nothing.
- **The list**: undismissed rows, most solved first (or `?sort=newest` = latest analyses), filter `?field=pieces|ean|
  brand_code|brand`, 30 per page; each with the box picture, what the box says (with the printed text for piece
  counts), what the catalogue says now, links to the puzzle page, "Edit puzzle" and its history. Each row is
  re-checked against the record **as it is now** (`BoxTextMismatchDetector::stillMismatched()`), so a record fixed
  since the last run drops out at once (the count above the list catches up with the next run).
- **Secret puzzles**: the detection leaves out puzzles hidden now (`hide_until` / `hide_image_until` ahead);
  moderators never see a hidden puzzle on the list and their dismiss of one is a 404, admins see one (marked "Hidden
  now") - the picture review's convention.
- Access: `ADMIN_ACCESS` (experimental, see above). Key menu → "Box-text mismatches" (badge "experimental"), admins only.
  English only like the other review pages.
- **Cron (lily.srv)**, daily after the M3's nightly pass (01:30 Prague, derive at its end):
  `45 7 * * * docker compose exec web php bin/console myspeedpuzzling:detect-box-text-mismatches`.

## Who decided - `puzzle_moderation_decision`

Jan: "we must always know who approved/rejected merge request and change request and same for the approvals".
`reviewed_by_id` on the requests is not enough: it is `SET NULL` when the reviewer's player is deleted, and a
change request is deleted outright with its reporter (`ON DELETE CASCADE`).

`PuzzleModerationDecision` is an append-only log, one row per decision, written by
`PuzzleModerationDecisionRecorder` inside the deciding handler (commits or rolls back with it):

| Action (`PuzzleModerationAction`) | Written by |
|--------|-----------|
| `change_request_approved` / `change_request_rejected` | `ApprovePuzzleChangeRequestHandler` / `RejectPuzzleChangeRequestHandler` |
| `merge_request_approved` / `merge_request_rejected` | `ApprovePuzzleMergeRequestHandler` / `RejectPuzzleMergeRequestHandler` |
| `puzzle_approved`, `brand_approved`, `brand_merged` | `ApprovePuzzleHandler` |
| `puzzle_edited` | `EditPuzzleHandler` (a moderator's direct edit), `RestorePuzzleImageHandler` ("Restore this picture", `details.restoredFromDecisionId`) |
| `merge_request_outdated` / `change_request_outdated` | `OutdatedPuzzleRequests` - no decider, `source = automatic` |

- **No foreign keys**, on purpose: requests, puzzles and brands get deleted (merges, cascades) and so do players.
  The decider's id, name and code are copied in; the puzzle's name too.
- `source` = `admin_ui` / `internal_api` (`MergeDecisionSource`; the internal API sets it for merge approve + reject and
  change request approve + reject - a change request rejected through the API before 2026-10-18 reads `admin_ui`) /
  `automatic` (an outdated request closed by itself - `decided_by_id` null, the only rows without a decider) /
  `just_added` (a player joined a puzzle they had just added with the older one, `puzzles-needing-improvement.md` "Joined at
  once" - no moderator decided, and it counts nowhere as a decision).
- `note` = rejection reason / the optional note of the approve and edit forms (the internal API's `decisionNote` on an
  approval); `details` (JSON) = what changed (before/after, image choice, selected fields, merged ids, brand merge
  counts), a change request rejected through the internal API with a `decisionNote` keeps it as `details.decisionNote`
  (its `note` is the reason the player reads), and an approved image pipeline picture its archive copy as
  `details.originalArchivePath` (docs/features/internal-api.md "Puzzle change requests").
- Indexed by `decided_at`, `decided_by_id`, `puzzle_id` and `change_request_id` (a request's latest decision -
  `GetChangeRequestsForInternalApi`).
- Backfilled by migration `Version20260925165131` from every change / merge request decided before it existed
  (`details.backfilled = true`; a merge rejected via the internal API before the log existed shows `admin_ui`,
  since nothing recorded it).
- `puzzle.approved_at` / `puzzle.approved_by_id` also exist for convenience on the puzzle itself (`SET NULL` on
  player deletion) - the log is the durable record. Puzzles approved by SQL before the queue have both null.

## Tests

`tests/MessageHandler/ApprovePuzzleHandlerTest.php` (corrections, the three brand choices, refusals change nothing),
`tests/MessageHandler/PuzzleModerationDecisionLogTest.php`, the survivor-approval case in
`ApprovePuzzleMergeRequestHandlerTest`, `tests/Query/GetPuzzleApprovalsTest.php`, and the approve + merge flows as a
moderator in `tests/Controller/Admin/ModeratorAccessTest.php`. Direct edit + history: `EditPuzzleHandlerTest`,
`tests/Query/GetPuzzleHistoryTest.php`, `tests/Controller/Admin/EditPuzzleControllerTest.php`; filters + picture review:
`tests/Controller/Admin/PictureProposalReviewControllerTest.php`; brand filter: `ModerationBrandFilterTest`; restore: `RestorePuzzleImageHandlerTest`,
`tests/Controller/Admin/RestorePuzzleImageControllerTest.php`; merge review page:
`PuzzleMergeRequestControllerTest`, its people on more than one puzzle `tests/Services/PuzzleMergeOverlapTest.php`. Outdated requests: `tests/Services/OutdatedPuzzleRequestsTest.php`,
`tests/Entity/PuzzleChangeRequestTest.php`, `tests/Value/MergeRequestPuzzlesTest.php`,
`tests/PuzzleMergeForeignKeyCoverageTest.php`. Box-text mismatches:
`tests/Services/BoxText/BoxTextMismatchDetectorTest.php`, `tests/Controller/Admin/BoxTextMismatchesControllerTest.php`,
the secret-puzzle case in `tests/Controller/SecretPuzzleRoutesTest.php`.
