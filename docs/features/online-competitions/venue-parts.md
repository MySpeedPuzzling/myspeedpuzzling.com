# The online venue - design of the remaining parts

The plan, its decisions and the parts V, A, C and G are in [venue.md](venue.md). This file designs the rest: **B** player
cards and the result on the profile, **D** the round as the puzzler sees it, **E** stage, **F** lounge, **H** unofficial
results, **I** giveaways, **J** a solve recorded in advance, **K** the organisation's ranking, and **pairs and teams at
check-in**. Built so far: the first version of `people` (§1, branch `venue-names`).

Jan's answers of 2026-12-17 are worked in; §11 lists them and the proposals built until he says otherwise. Everything else
follows from venue.md or is a technical choice the branch may change with a reason.

**Nothing is dropped** (Jan, 2026-12-17: "don't drop, just build"). Where a part says **Built last**, that is the order
inside the part, not a list of things to leave out. What is not ready for the first event stays switched off there and is
finished right after it, by priority (§10).

## 0. What all parts share

**The participant has one page.** Everything a puzzler does from check-in to the lounge happens in the compete page
(`compete_page`), one document for the whole session: iOS mutes the camera when the address changes, so nothing there
navigates. New screens are panels inside it, each a module of its own. Hosts have pages of their own under
`/en/online-competitions/{competitionId}/…` and `/en/online-rounds/{roundId}/…`, with the permission
`ONLINE_ROUNDS_MANAGE` (= may edit the event). The addresses below are the English ones; every page has all six.

**The panel seam** - the first small pull request of `venue-round`, merged before any other client work starts:

- `assets/online/panels.js`: a registry. A panel says on which screens it may show, and gets `mount(element, context)`,
  `update(state)`, `unmount()`. The context holds the personal-link API, the live session, the server clock, the texts.
- `templates/compete/_panels.html.twig`: one empty element per panel (stage, board, result window, lounge, messages).
- `compete_controller.js` only mounts panels and passes the state on. After this, parts E, F, I and J never edit it.

**As built: the seam** (2026-12-18, branch `venue-round-seam`, the first pull request of `venue-round`):

- **A part adds a panel** with two things and no edit of the controller: a module `assets/online/<name>_panel.js`
  that calls `register({name, screens, mount, update, unmount})` from `panels.js` when it is imported, and its mount
  element in `_panels.html.twig` (`<div class="compete-panel" data-compete-panel="<name>" hidden></div>`). All seven
  came with the seam: `stage` (E), `board`, `result` and `messages` (D), `lounge` (F), `winner` - the winner's card (I,
  §6) - and `advance` - solving in advance (J, §7). The
  controller imports every `*_panel.js` of `assets/online/` with its own chunk (`require.context`, synchronous - no
  request of its own) and finds mount elements by `data-compete-panel`, never by a list of names.
- **The API**: `screens` = the page's screens (`panels.js` `SCREENS`: those of `compete_flow.js` `screenFor()` plus
  `practice`; the lobby is `waiting`); register() throws on an unknown screen, a missing function or a name taken twice.
  `mount(element, context)` when the shown screen allows the panel, then at once `update(state, {screen})`; `update`
  again on every new state or screen while mounted (allowed → allowed is no new mount, the same frame twice nothing);
  `unmount()` when the screen no longer allows it and when the page goes. Leaving panels unmount before coming ones
  mount, each in the order they registered. The host shows the element while mounted (`hidden` off) and hides it
  otherwise. Optional `received(data)`: every message of the page's live stream (the data-free `online.board`,
  `online.message`, `online.venue`…) while mounted - the panel reads again itself. Optional `resumed()`: the page is
  back - shown again after it was hidden, online again, or its stream open again after a drop (the controller's
  `backFrom()` calls the host's `resumed({sinceMs, atOnce})`: since when the page may have heard nothing) - while mounted: the signals sent meanwhile never come, a panel that reads reads again.
- **The context** (built per panel when it mounts): `api` (`compete_api.js`), `clock` (`clock_sync.js`), `video()` -
  the page's live video (`compete_video_page.js`, which holds the hall room joined through `live_session.js`) or null
  before its chunk is there; a panel never joins a room of its own (a second join would be a second participant in the
  room) -, `t` / `tc`, `notify`, `participantId`, `preview` (an organiser's preview records nothing).
- **`saved()`** (optional): the server took events of this page (a Done, its undo) - a panel whose answer depends on them
  reads again.
- **A panel's own texts**, never an edit of `_texts.html.twig`: a partial `templates/compete/panels/_<name>_texts.html.twig`
  (one JSON object like `_texts.html.twig`: `|trans`, plural texts by `browser_translation()`) put on its mount element
  by the same one line - `data-compete-panel-texts="{{ include('compete/panels/_<name>_texts.html.twig')|e('html_attr') }}"`.
  `t` / `tc` read the panel's texts first, then the page's (`panels.js` `panelTexts()`). `CompeteTextsTest` checks every
  `t('…')` / `tc('…')` (also `context.t(`, either quote) of every `assets/online/*_panel.js` against its partial and the
  page's texts - a key that is not a plain string literal fails, a panel without texts passes -, the partial on its
  mount line, and every message of the partial in all six locales; the test-only panel `tests/fixtures/compete-panels/`
  proves it (and runs in the harness).
- **Lazy parts**: a panel module is part of the compete page's chunk - every phone downloads it with the page, whether
  the panel ever shows or not. What is heavy (an SDK, a big list, a picture library) is not imported at the top of the
  module: it loads with `import()` inside `mount()` (a chunk of its own, as `compete_video_page.js` is for live video),
  and returns that promise: the host counts the panel as mounted - element shown, `update()`, stream messages - only
  once it resolved, and then gives it one `update()` with the newest state and screen. Never two `mount()` calls at
  once (a screen that lets it go and allows it again meanwhile keeps the one in flight); resolved after the screen let it
  go or the page went = `unmount()` at once, the element stays hidden; a failed load is a rejected `mount()`, reported,
  down until the screen changes, the page goes on.
- **A panel never breaks the page**: every call is caught - a returned promise's rejection too - and reported
  (`console.error`, like the page's other parts). The host runs after the frame (`panelsTick()`, beside the video and
  the detection), so the clock and Finished never wait for it. A panel whose `mount` threw stays down until the screen
  lets it go and allows it again - no retry and no report 20 times a second. A broken `update` keeps it mounted.
- Without a registered panel nothing happens: the seven elements stay empty and hidden, no request, the heartbeat as it
  was. Tests: `OnlinePanelsScriptTest` (`tests/online-panels-harness.mjs`), the mount elements in
  `CompetePageControllerTest`.

**New reads for the participant**, beside `state` (which stays small) and the heartbeat (which stays exactly as it is; a
characterisation test pins its keys). All are stateless, behind the personal link, with the limits of the existing API:

| Read | What | Shared or personal |
|---|---|---|
| `GET /api/compete/{token}/people` | who takes part: participant id → what the viewer may know (part B) - **built**, venue.md §2.7 | personal |
| `GET /api/compete/{token}/board` | the round's live results: ids, places, times (part D) | the same for everybody, cached 2 s in Redis |
| `GET /api/compete/{token}/venue` | stage, voices, raised hands, tables (parts E, F) | the same for everybody, cached 1 s |
| `GET /api/compete/{token}/messages?after=` | messages the viewer may read (parts D, F) | personal |

The shared answers hold **participant ids only, never a name**. Names come from `people`. So one cached answer serves
150 pages and no name of a private or blocked player can slip into it. A row whose id is missing in `people` is not
drawn, and the places around it keep their numbers - the same rule as `OfficialEntrantsView`.

**Live updates** are data-free signals; the page then reads again. `online.people` (built: a name, a block, a private
profile changed), `online.board`, `online.message` and `online.venue` go out on the round's public stopwatch topic, which every phone follows already (like `online.puzzle`). A page waits a
random 0-2 s before it reads and reads each thing at most once per 3 s. Without a live stream it asks every 20 s (the venue, and `people`
while the strip shows somebody who may have to leave it, every 7-8 s: §4 "As built: F2"), only
for what is on the screen. **Nothing missed stays missed** (`paced_reader.js`, the board and the messages): a failed
read is tried again after 3 s, 6 s, 12 s, then every 20 s (+ the 0-2 s spread, so a hall whose Wi-Fi came back does not
ask at one moment) - with a live stream too; the page shown again or online again reads again (`resumed()`), and so does
the stream open again after a drop (its state refresh calls `resumed()` too); a read made without the stream reads once
more on the next 20 s tick once the stream is live. The hosts' pages get the same answers through
`online_live`, with the organiser's names.

**For every part, not repeated below:** texts in 6 locales; no second Back in the apps (`web-back`); branches by
`is_native_app()` / `is_ios()` / `is_android()`; white cards with the soft shadow; plural texts in
`OnlinePluralMessagesTest`; `hidden` never together with a display utility; the personal link and every new token in
`OnlineTokenRedactor`; migrations generated and only additive; every write of participants, entries or official results
under `CompetitionParticipantsLock` (`SerializedByLockMessagesTest`); typed text set as `textContent`, in Twig escaped
(`HtmlEscapingCanaryTest`). A new table with somebody's data gets its line in the account deletion and in the prune.

**Microphone and camera in the apps.** Both shells grant them to our own site after the system's question, with the
permission texts in place. Nobody has tried the microphone on a real phone yet; that is the first thing to try (§11). The apps
are portrait only, so a phone on a stand, sideways, films a sideways picture in the app; the browser turns. No part needs
a new app version. If the phone test finds that one does, its line goes into the mobile apps' changelog and the store
review time (days) counts against the dates.

## 1. Part B - player cards, the result on the profile

### Who sees what

- **A name anywhere** (camera, chat, live results, table) shows avatar, name, flag. A guest has initials instead of the
  avatar. People the viewer follows get a small heart and stand first in lists without an order of their own.
- **A tap opens a small card**: name, flag, rating with its place, level, up to 5 badges, "Open the profile" (a new tab on
  the web; in the apps the profile opens over the page only after the round, before that the link is not shown). From a
  camera or chat also Report and "Hide this person" (part F). A guest's card has the name and the flag only.
- **The get-ready page** has the switch "Add my result to my profile", on, with the sentence that the photo goes along
  (`result_to_profile` of the privacy branch). A guest sees nothing of it there (since 2026-12-21: the sentence on five
  screens repeated what the welcome screen's "Sign in to keep this result on your profile" already says).
- **The window after Done** says what happened: "On your profile" with a link, or "On your profile from 1 March, 18:00 - the
  puzzle is secret until then", or "Waits for the organiser". The same switch is there, so it can still be turned off.

### The card's data

`OnlinePeople` (service) is the one place that decides: one statement for the event's participants, then the viewer's
rules. Three cases:

| Person | In `people` |
|---|---|
| Shown | name, flag, avatar, `following`, `card: true` |
| Private, the viewer is not on the list | the masked name the official results show, nothing else, no card, **no player id, no code, no avatar address** |
| Blocked by the viewer | missing |

**Built by `venue-names`** (venue.md §2.7): the service, its three viewers (`forParticipant`, `forOrganiser`, `forPublic`), the
rows `{id, name, country, avatar, video}` plus `hosts`, the signal and `assets/online/people.js`. `venue-profile` adds
`following`, `card` and the card's own read to the same rows; `venue-round` takes the names of the board from
`PeopleDirectory.personById()`.

The viewer is the player linked to the personal link's participant, read from the link and never from the session. A
guest is nobody: sees what a signed-out visitor sees. Hosts get the organiser's view, as on the control room today.

`GET …/people/{participantId}/card` gives the rest when a card opens (rating from `GetPlayerRatingRanking`, level from
`GetXpProfile`, badges from `GetBadges`, all for that viewer). Hosts use `online_live_card`,
`/en/online-competitions/{competitionId}/people/{participantId}/card`. Both answer 404 for a person without a card.

### The result goes to the profile

**When: right after Done** (Jan, 2026-12-17) - as soon as the Done counts, without waiting for the round or the publishing:

| The result | On the profile |
|---|---|
| Confirmed by itself (undo passed, part of the automatic results: about 30 s after Done) | at once |
| Waits for a host (late Done, nobody filmed, review mode, a wrong clock) | when the host confirms it |
| Confirmed by a host in the review later | then |
| Typed or corrected at the results desk | with the publishing; once published, at once (venue.md §4) |
| Pieces at the end of the time | as an unfinished result, when they are confirmed |

**A secret puzzle keeps the result hidden.** The organiser already says per round puzzle how long it is secret
(`RoundPuzzleReveal`: when the stopwatch starts, a delay after the start of up to 4 hours, a date and time of their own,
or until they click "Reveal now"). The result follows that setting and has none of its own:

- The puzzle is out (the usual case: secret until the stopwatch starts) → an ordinary result, visible at once.
- Still secret → the result is saved as a **hidden result** (`SaveHiddenResult`, the feature "Don't show this result yet")
  with the reveal as its moment. The player finds it in "Hidden for now" on their own profile; nobody else sees the time, the
  photo or the puzzle. It comes out by itself at the reveal, also when the organiser moves it or reveals earlier.
- The Online timing settings show the sentence that follows from the choice: "Results appear on profiles right after Done" or
  "... from 1 March, 18:00", beside the link to the puzzle's setting. An organiser who wants nothing on profiles while people are
  still solving chooses a delay as long as the round, or a date.

How:

1. `OnlineResultConfirmation` - the one write path of a confirmed online result - queues `AddOnlineResultToProfile
   {roundId, participantId or teamId}` after the commit, for a person who left the switch on.
2. The handler asks `OfficialEntryTimePrefill` - the service behind "Add to my profile" - what this entry gives this player:
   public event, linked, one puzzle, no time in the round yet, the team's people. Two of its conditions change **for this
   caller only**: the round need not be published, and a puzzle that is still secret is an answer ("hidden until") instead of
   a refusal. The round page's own button stays exactly as it is.
3. It dispatches the unchanged `AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime` with the round, a fixed `timeId`
   made from entry + player + the confirmed moment (a repeated message changes nothing) and `createdVia = online_round` (new case of
   `SolvingTimeSource`; `HiddenResultPayload` carries it too) - or `SaveHiddenResult` with the same message inside. For
   everybody else it is a normal add by the form: feed, followers' bell, XP and achievements as always. The new case only tells the
   sources apart in the numbers. Pattern to copy: `ReleaseHiddenResultHandler`, including its list of refusals that are final.
   `SaveHiddenResultHandler` lets only a secret puzzle's organisers use it (`assertPuzzleUsableBy()`); a confirmed online
   finish in a round with that puzzle is the second proof, checked on the server, never a claim of the message.
4. Publishing catches up what is missing: `OfficialRoundResultsPublished` queues the same message for every entry without a
   result on the profile. `OfficialResultPublished` then says "Your result is on your profile" instead of "Add it". When the
   add was refused (a first try taken, too fast…) the old text with the prefilled form stays. Nothing is lost silently.

The message is `HandledOutsideTransaction`: it reads the photo from the store first.

- **"Not complete? Keep puzzling"** after the result is already there: the result goes from the profile again (only while
  the player has not changed it), and the next Done adds it anew - with a new `timeId`, because a deleted result's id never
  comes back.
- **Correction by the host after that:** while the player has not touched the result (same time, same people), the profile
  follows through the unchanged edit message. Touched: it stays, and the player is told that the official time is another
  one. The link between the two is `online_profile_result` (entry, player, time id, seconds written).
- **The official result taken away:** the result goes from the profile, also before the publishing, unless the player changed
  it - then it stays theirs. While the own time is about to be recorded again it waits for that (venue.md §4).
- **First try:** the window after Done asks "Was it your first time with this puzzle?" with Yes and No, **nothing
  preselected, ever** (Jan, 2026-12-17). Until it is answered the result is saved without the mark; the answer is added
  later, also from the result's own page. `FirstTryAssessor` has the last word; a conflict leaves the mark out and says why.
- **What is changed in the window later** (photo, Remove, Show to others, first try, the switch turned off) goes to the
  result through the same messages its own edit page uses, as long as the player has not edited it there. Turning the switch
  off takes the result away again, after a question.
- **Pairs and teams:** one result for the whole team, added by the captain when linked and switched on, else by the first
  linked member who switched it on. The others are filled in exactly as the form does it today (a private or blocked
  member comes as a guest). A member who has the switch and turned it off comes as a guest too.
- **A guest who signs in or claims later** (`compete_connect`, the claim link) goes through the same message right after
  the link is made. The connect page shows the switch first.

### The photo

- The camera device takes the sharpest still 1-4 s after the tap (venue.md). It is a normal evidence medium of a new kind
  `finish_still`. The window after Done shows it with **Remove** and **Choose another**: the other stills of this finish,
  or a picture from the phone through the existing photo upload (signed in only; a guest chooses among the stills).
- "Show to others" sits beside it, set from the player's own default. The choice is stored on the online entry
  (`result_photo_media_id`, `result_photo_choice` = auto / none / chosen, `result_photo_public`) and may change until
  the result is added. Then the result's own page is the place.
- Adding copies the file into the result's own storage through `ImageOptimizer` like any photo, then
  `SetResultPhotosPublic`. So the 7 days of the evidence do not matter. **The result never waits for its photo:** a still that has
  not arrived yet (a slow connection) is added to the result when it comes, for a day, unless the player removed or chose
  another one meanwhile.
- No camera, simple timer, or photos declined: no photo, no empty place in the window.

### Offline, video down

Nothing here needs video. The switches are kept on the device and sent when it is back; the last one sent wins. Without
`people` the page shows places and times with "…" for the names, and asks again.

### Data, messages, files

- `competition_participant.online_result_to_profile` (null = never answered = **on**: Jan, 2026-12-18, "initially on →
  automatically goes to my profile" - a proven player who never opened the page gets the result too, a desk-entered one
  as well). Nothing is written until the person taps the switch; only `false` stops it. (Superseded: "null adds nothing,
  'I am ready' writes the value shown".)
- `online_profile_result`, the three columns on `online_entry`.
- `ChangeOnlineResultToProfile`, `ChooseOnlineResultPhoto`, `AddOnlineResultToProfile`, `FollowCorrectedOnlineResult`.
- Branch `venue-profile` owns `src/Services/OnlineRounds/OnlinePeople.php`, the profile handlers,
  `assets/online/player_card.js`, `templates/compete/_player_card.html.twig`. It does not touch the add form or its
  handlers. `participant-linking.md` §10.1 ("the result is never added automatically") and `official-results.md` change
  with it.

### As built: B (2026-12-18, branch `venue-profile`)

**The result to the profile** (server: `AddOnlineResultToProfileHandler`, the one place that decides):
- `OnlineResultConfirmation::record()` / `withdraw()` queue `AddOnlineResultToProfile {roundId, participantId}` after the
  commit (`async`, `HandledOutsideTransaction`); `QueueOnlineResultsToProfileWhenPublished` queues one per going entry on
  `OfficialRoundResultsPublished` (online rounds only) - the catch-up. `NotifyWhenOfficialRoundResultsPublished` is untouched.
- The handler **reconciles** the entry with what is on the profile (`online_profile_result`, unique per round + entry; status
  `added` / `hidden` / `refused` + reason / `removed`): nothing there and a result + an adder → add; there and untouched →
  follow. Idempotent: the result's id is a uuid5 of entry + player + time (or pieces) + the id it replaces, so a repeated
  message changes nothing and a deleted id never comes back.
- **Who adds:** the going members of the entry, captain first; the first whose switch is **not off** (null = never
  answered = on) and whose link is proven (`isProvenToBeThePlayers()`) adds it. A guest adds nothing. The other members are
  filled in by `#CODE` only when proven, their own switch is not off, **no block stands either way** and the adder may see
  their profile (`GetOnlineProfileFacts::codesShownTo()`: public or the adder on the allow list) - else by the organiser's
  name (a guest of the result; when in doubt, the name). Team name = `CompetitionTeam::cleanName`.
- **What is added:** the unchanged `AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime` with the round, the event, the
  round's local day and `createdVia = online_round` (new `SolvingTimeSource`). Refused (`refused`): a draft or non-public
  event waits (nothing recorded - publishing the results catches up), a round with ≠ 1 puzzle or a pick round (`puzzles`),
  a time of the player in the round already (`already_there`: their own add wins), the final refusals of the add (too fast,
  …). A first try taken → added without it (`first_try_taken`). **Our own id there already** (the add went through, its
  record was lost - a crash): adopted as `added` / `hidden`, followed only while it looks exactly as the add leaves it;
  `SolvingTimeAlreadySaved` / `HiddenResultAlreadySaved` with another id (a twin saved by hand) = `already_there`, theirs.
- **Secret puzzle:** `SecretPuzzleAccess::pendingReveal()` → `SaveHiddenResult` with `HiddenUntil` at the reveal (clamped
  into its 60 s … 90 days window; the release waits for the reveal anyway) and `onlineRoundId`: `SaveHiddenResultHandler`
  skips `assertPuzzleUsableBy()` only when `GetOnlineProfileFacts::hasConfirmedOnlineResult()` finds the player's confirmed
  online result with that puzzle in that round (the row going and proven to be the player's) - checked on the server, the
  field is no proof itself. The hidden save's refusals for now - a first try of the puzzle waiting (`hidden_waiting`),
  twenty waiting (`hidden_too_many`) - are not final: the add form refuses the same and adds nothing, so the entry is
  recorded `refused` with that reason and one `AddOnlineResultToProfile` is queued for the reveal (`DelayStamp`, only
  for a reveal still ahead), when the plain add takes it; any change before tries again too. The window says "on its
  way" for them (`status: waiting`).
- **First try:** only `online_entry.result_first_try === true` (the window's Yes) sets it; nothing preselected. A Yes after
  the add goes through `EditPuzzleSolvingTime` (finished results only).
- **Follow:** "untouched" = exactly as our last write left it: `online_profile_result.fingerprint`
  (`OnlineProfileFingerprint`, read from the stored row after every write of ours - tracker, seconds, pieces, comment,
  day, unboxed, team, event link, cover + photos 2-5, anybody's own fields; a waiting one: its payload). Not part of it:
  first try (the window's), "Show to others", what the site sets by itself (round link, predictions, the verification
  mark); a collection holds puzzles, nothing of one is on a result. A hidden one shown by its release is a row new to us:
  ours while it looks as the add leaves it, then its own fingerprint counts. A correction or "Keep puzzling" of an
  untouched result = `DeletePuzzleSolvingTime(via: online_round)` (new `SolvingTimeDeletedVia`) + a new add (replace, not
  edit); the switch turned off = the untouched result goes (`removed`). Touched by anybody = left alone, never deleted or
  overwritten; Yes to first try edits first try only, the row's own team kept.
- **The photo:** `OnlineResultPhotoPick` chooses from the evidence there is (no `finish_still` kind yet): a burst frame
  1-4 s after the finish (inside the verified bytes; the largest JPEG = sharpest), else the Done photo (0-5 s), else the last
  end photo. `OnlineResultPhotos` (ResetInterface) copies the frame's bytes into the add's `finishedPuzzlePhoto` - the
  result's own storage, so the 7 days of the evidence do not matter; "Show to others" = `online_entry.result_photo_public`
  ?? the player's `showNewResultPhotos`. The add writes no switch (no row = private, `ResultPhotosVisibility`), so the photo
  is private until `SetResultPhotosPublic` right after it - a private one never shows for a moment. Later the switch is set
  only when the window's answer changed since it was applied (`online_profile_result.photos_public`): a choice on the
  result page stays - also through a correction (the replacement takes the replaced result's switch). Withdrawn media
  consent or Remove (`result_photo_choice = none`) = no photo; Remove after the add =
  `ArrangeResultPhotos([])` when the cover is still ours.
- **On a teammate's profile** (2026-12-20): what became of a pair's or team's result is that player's own matter. The others get
  `status: teammates` alone, the same for added, hidden, waiting and refused (no url, moment, reason, first try or photo), read
  "went to a teammate's profile" and have nothing to answer, nor a switch: it decides nothing about this result and is there
  again on Get ready of their next round; a late answer of theirs changes nothing
  (`OnlineProfileResult::isTeammatesOf()`, also solving in advance). Until it is there the first try is the pair's, anybody's to
  answer; the photo and "Show to others" are asked only of the one whose profile it goes to (`OnlineProfileMembers::goesTo()`).
  **Who decided** about the photo is kept beside the choice (`online_entry.result_photo_decided_by_id`) and it counts for that
  one's profile alone (`OnlineEntry::photoAnswersOf()`, the only way to read it: the window and the add): if the result goes to a
  teammate after all (the switch off, an account unlinked), the photo is unchosen again and that player's own default for new
  photos holds. Nobody known (answers from before): a solo entry's own person, for a pair or team not chosen. An answer and the
  record of what went to a profile take turns (both under the event's lock), so a teammate's answer never lands half way.
- Data: `competition_participant.online_result_to_profile`, `online_entry.result_photo_media_id` / `result_photo_choice` /
  `result_photo_public` / `result_photo_decided_by_id` / `result_first_try`, table `online_profile_result`. Messages `ChangeOnlineResultToProfile`,
  `AnswerOnlineResultWindow` (first try, keep photo, show to others - instead of `ChooseOnlineResultPhoto`),
  `AddOnlineResultToProfile`, `RecordOnlineProfileResult` (no `FollowCorrectedOnlineResult`: the reconcile follows).

**The page:** `GET/POST /api/compete/{token}/profile` (`ApiProfileController` + `OnlineProfileWindow`: `{offered, on,
result: {status, url, showsAtMs, reason}, firstTry, photo: {url (15 min), offset, length, kept, public}}`; POST
`{on?, firstTry?, keepPhoto?, photoPublic?}`, 403 `not_offered` for a guest, 422 for anything not a boolean). Panel
`profile_panel.js` on Get ready (checklist, waiting: the switch - the server answers a never answered one as on; nothing
is stored until a tap) and lent into the window after Done first (`result_panel.js` `LENT`):
status + link, the switch, "Was this your first try?" Yes / No with neither pressed, the photo (a burst frame sliced from
its object in the browser) with Remove and Show to others. Texts `online_profile.*`, 6 locales.

**Player cards:** `OnlinePeople` rows carry `following` (the viewer's `favorite_players`) and `card` (an account whose
profile this viewer may see - never on a masked row, never with the player id in `people`). `GET /api/compete/{token}/people/
{participantId}/card` (`OnlinePeople::cardFor()`) and the hosts' `online_live_card`
(`/en/online-rounds/{roundId}/people/{participantId}/card.json` - under the round like `online_live_people`, not the
event: one access rule) answer `{id, name, country, avatar, profileUrl, level, rating: {pieces, rating, rank, total}}`, 404 for
anybody without a card. `player_card.js` (panel `player_card_panel.js`): a tap on a name with `data-person-card` opens a
`<dialog>`; "Open the profile" in a new tab on the web, in the apps only after the round. The board's solo names carry it,
and a heart for whom the viewer follows. Badges on the card: later.

**Not built yet** (docs/TODO.md): the notification's "Your result is on your profile", the sentence in Online timing
settings, the switch on the connect/claim pages and the add after a later sign-in, a photo that arrives after the add,
"Choose another", the switch in the outbox's ready event (today a POST, repeated by the window), badges on the card,
`templates/compete/_player_card.html.twig` (the card is drawn by the script, its texts are the panel's).

### Tests

`BlocklistCanaryTest`, `PrivateProfileCanaryTest` (grep the player id in `people`, `board` and the card),
`DraftCanaryTest`, `ParticipantNamesCanaryTest`; `NotifyWhenOfficialRoundResultsPublished` tests; the coverage tests that
list the sources of results (duplicates, suspicious times, tracker-less rows). Cases: published twice; own time exists;
secret puzzle not out at Done (no time, photo, name or feed row of it anywhere - `HiddenResultCanaryTest`), its reveal moved,
revealed early; pair with a private partner; guest claims after a week; host corrects before and after an edit; "Keep
puzzling" after the add, then Done again; photo after the result.

**Built last:** following a correction, "Choose another", badges on the card. **Never:** the masking.

## 2. Part D - the round as the puzzler sees it

### Steps

Check-in → **get ready** → (practice) → **lobby** → countdown → **running** → **window after Done** → lounge or results.
These are today's screens `checklist`, `practice`, `waiting`, `countdown`, `running`, `finished`, `after`, extended - not
new ones.

### Get ready

Left the camera with the existing checks, right "While I puzzle - you can change this any time":

| Switch | Default | Kept |
|---|---|---|
| Live results | on | on the device |
| Beeps before the start | on | on the device |
| Add my result to my profile | on | server (part B) |
| Make my time-lapse | by part G | server |

- "Test my microphone" opens it, shows a level bar for 10 s and closes it. Nothing is sent. Its tap also asks the system
  for the permission now, so the question does not come in the lounge.
- A device that only holds the Done button sees the switches without the camera; a camera-only device sees the camera
  without the switches. The simple timer sees the switches, no camera.
- "I am ready, go to the lobby" is today's "I'm ready". The lobby is today's waiting screen plus "96 of 150 people are
  ready" (from `board`), the hosts' last message, the stage (part E) and "Change my settings".

#### As built: four short things, one open at a time (2026-12-29)

Get ready of a camera round is a list of short things (`assets/online/ready_todos.js`, rows `_todo_row.html.twig`). A line
with an answer folds and the next one opens; a tapped line opens itself. **None of them holds "I'm ready" back.**

| Line | Answers | Kept |
|---|---|---|
| Camera | works by itself (frame, switch camera) | - |
| "May other puzzlers see your camera while you puzzle?", only in a round with `settings.callsWhilePuzzling` | "Yes, show it" / "Only the hosts" (a pair or team: "Only the hosts and my team") | server (`calls_consent.js`, call-while-puzzling.md "The question on the page") |
| "Can you hear us?" | a test sound, then "I hear it" / "I hear nothing" (what to try on this device, "Try again") | `progress.heard` on the device: true, false, null = not asked |
| Photo of the empty mat, optional | "Take the photo" | as before |
| "A time-lapse of your puzzle?" | "Yes, make one" / "No thanks", nothing chosen in advance | yes: server; no: on the device, by participant (`timelapse_consent.js`) |

- Which lines a screen has: `todoPlan()`. A round that notices raised hands has its hands test as the fourth thing and asks
  for the time-lapse in the lobby. Without the "I'm ready" step all of them stand in the lobby. A simple timer asks only for
  the sound, in the lobby. No live video, no question about the sound. The lobby asks for the sound again whoever did not say
  "I hear it".
- **The test sound takes the way of the hosts' voices** (`sound_check.js`, the page's voice context). The beeps play through an
  iPhone's silent mode, the voices do not: a beep as the test would say "I hear it" to somebody who will hear no host. No
  website can read silent mode or the volume, the person's answer is the only proof.
- **"Can't hear?"** (`hear_help.js`) is in the hosts' row ("As built: hearing the hosts" below; "?" while puzzling) and on the
  second screen beside "… is speaking". It opens the same help with the same test and the same two answers. A sheet from the
  bottom; **while puzzling it stands at the top and ends above the clock** (beside it on a phone held sideways), in short
  words; only its tips scroll, so the question and both buttons are always in view, and the page under it stays alive.
  After "I hear nothing" nobody is told, so nothing is promised: the same tips and "Try again".
- **Who can watch the camera** stands above the list and says only what is true for the round shown (`compete_flow.js`
  `cameraWatchers()`, texts `compete.checklist.watched_*`): the hosts; with "Participants see each other" also the others,
  before the start (the strip) and once they have finished (the wall). A round with `settings.callsWhilePuzzling` says
  "also while you puzzle" and asks everybody, also whoever agreed before it was on: before the start, never in the middle of a
  run (the photos are the evidence).
- The tip names the charger and Do Not Disturb.
- The hosts' pages (control room, Stage) keep their screen on (`hosts_awake.js`).
- Tests: `OnlineReadyTodosScriptTest` + `online-ready-todos-harness.mjs`.

### As built: hearing the hosts

Decided 2026-12-29 (`onhear` / `onlive`). Before, whoever puzzled heard the hosts only with the switch "Hear the stage", off by
default - most people never heard them and nobody knew why.

- **A round with the camera: everybody hears the hosts and whoever stands on the Stage by themselves**, from the lobby to
  after Done, also while puzzling. No switch before. Never the Lounge while solving, never a picture.
- **One row says it** (`_hosts_row.html.twig`, `hosts_voice.js`, painted by `compete_video_page.js paintHosts()`): "Ida is
  talking" / "Nobody is talking", "?" (= "Can't hear?"; in the lobby the words, under the row) and "Sound off". One state at a
  time, one height: 48 px between the puzzle's row and the clock, kept free also while it is empty. It appears once a host
  was live in this round and then stays. Who talks is the voice's level, not the open microphone; "Nobody is talking" comes
  after 10 s without a word (`QUIET_AFTER_MS`), so the words do not blink with every breath - and it is a live host who is
  silent: once nobody is live the row says **"No host is live right now"** at once (after "Ida lost the connection", when that is
  how they went; without "?" - there is nobody to hear), and a host who left the Stage is never "talking" for ten more seconds.
- **A host whose page dies** goes off the Stage 30 s after its last sign (`StagePresence::GONE_AFTER_MS`; 25 s after a reload), only
  that one of several. Nobody is left to signal it, so the answer names the moment (`changesAtMs`) and the pages read again
  then. Somebody solving and a draft's link outside its team get the last host's end alone (`OnlineStageView::hostsGoneAtMs()`),
  never another moment of the stage they do not have (`DraftCanaryTest`, `ApiStageControllerTest`).
- **Whether a page hears the hosts** goes with its heartbeat (`hosts`: `on`, `silenced`, `waiting` for a tap; `HostsVoice.sound()`)
  - telemetry in the presence, never stored. A silenced page reads nothing of the Stage, so the heartbeat is the one thing that
  can say it.
- **"Sound off"** is one tap, for this round, on this device, also after a reload (`msp:compete:hosts-silenced` = the round's
  id); the next round begins with the sound. It silences the hosts, their guests and calls from the control room. The beeps,
  GO, the time's-up alarm and messages stay, and the row says so. **Whether a voice is received and how loud it plays are two
  decisions** (`compete_video_runtime.js receivesHosts()` / `syncVolume()`): beside the Stage's picture a silenced voice is still
  received at volume 0 (the tile's ring lives from it), without a picture it is not received at all, and nothing is read.
- **The simple timer**: its page is in no video hall (every connection is billed), so while the hosts are live the row offers
  "Hear the hosts"; the tap counts for the round (`msp:compete:hosts-heard`). Until then the page only reads whether they
  are live, without `?hear=1` - it is not counted as watching.
- **One request to tap at a time**: "Tap here to hear the hosts" stands in the row only when nothing else asks for a tap. After a
  reload in the middle of a run that is the page's own banner, and its one tap brings the beeps, the host's voice and the
  screen lock. The row asks only after 600 ms (`TAP_AFTER_MS`): right after a tap the sound is still on its way. It asks also
  before the first host of the round, so nobody misses the first word. Silenced, or a simple timer that never asked for the
  hosts: after Done a banner asks, for a voice of the Lounge only.
- **Something is wrong**: "Ida lost the connection. Keep puzzling, your time goes on." only while no other host of the Stage is
  there (6 s, `HOST_LOST_MS`; kept 2 minutes at most); "No connection. Keep puzzling. Finished works too." instead of the page's
  banner while solving.
- **The countdown** plays the lobby's voices on until the first answer (`voicesJustNow()`): a host counting down is not cut off.
  A phone that is in the video by a tap only stays there too: the page plans the video before its panels change, and left it
  for that one frame until 2027-01 (a new key, "Video: connecting" and seconds without the host).
  The page's own read comes within 2 s, not at once from every page (`lounge_talk_panel.js`, `spread`).
- **A draft event**: its Stage's picture stays its team's, the voices are for every personal link - an organiser who tests
  with a friend is heard by them. Where a page is in the video by a tap only (the simple timer, a round whose camera is for
  the photos, a pair's phone that only follows) that tap is "Watch the stage here" on the Stage's card - which a draft never
  shows to them. So there the row offers **"Hear the hosts"** in the lobby too, and after Done where the card would have
  asked (2027-01; `unseen` from `stage_panel.js`, `hearOffered()`: the same pages, never by itself, no connection before it).
  Not while the answer says `still_solving`: that one comes from a published event as well, for a moment after Done.
- **Finished is whole on the first screen and never moves** - at 320x460, 360x560 and 667x331 too, in every state of the row, with
  every puzzle, after a reload, before and after the first hour. The camera's picture gives way, never the button; on a phone
  held sideways the time left stands beside the clock, the extra time's longer line in two short ones. From the countdown on the
  page's head keeps the height of its fullest form (photos to send - on a phone "↑ 12" -, "Video on"), and banners hang over it, one
  at a time, taking no height. The clock's form follows the round's limit, never the time (12:34 up to an hour, 00:12:34 in a longer round), so it
  does not change size at the first hour. Measured by a real browser: `tests/compete-layout.mjs` on the pages of
  `CompetePageLayoutTest` (6 languages, 10 sizes). Run both before changing anything on the running screen.
- **In the countdown the row stands above the number, where it will stand while puzzling** (under the puzzle's row, a secret one as
  "Secret puzzle"), and does not move at GO: under the number it stood where Finished appears, so a late tap on "Sound off" would
  have been a finish. The number takes what is left of the first screen, so "Use a second device" begins under it (a host's message lies over the top of the page, above Finished). The puzzle's row is as high with a picture as without one, so its name at GO moves nothing. The same check compares
  every button's place in the countdown with Finished's. After the round the row is there only once
  a host was live; with the round still to solve offline only while a voice is heard, or silenced while a host is live (its "Sound on").
- Tests: `online-host-voices-harness.mjs` (who hears whom), `online-lounge-panel-harness.mjs` (the reads),
  `online-compete-video-harness.mjs` ("the row …"), `online-compete-page-harness.mjs` (the one tap on the real controller),
  `ApiStageControllerTest`, `BlocklistCanaryTest`, `DraftCanaryTest`.

### Practice

Today's practice screen, made into four steps with dots. A yellow bar stays on top: "Nothing is saved. Round 1 starts in
12 minutes" + "End the practice".

1. 3-2-1, the clock runs. 2. Two robots finish and appear in the live results. 3. Done, then "I tapped by mistake".
4. The lounge: raise a hand, turn the microphone on (local level bar only). Then "You are ready".

It runs in the browser only: no event, no medium, no read. It must not touch the outboxes, the presence or the state -
`compete_flow.js` already guards the old one, its test grows. When the real countdown starts, the practice closes by
itself. Robots never appear outside this screen.

### Running

- Big camera, "My time", the huge Done button. Under the camera the **live results** with their switch.
- **Done with undo** is built (part C): 10 s, any device of the entry.
- **Live results**: the last finishers with place and time, "12 finished, 138 still puzzling". Own row marked. Off = the
  page does not even read them.
- **The hosts' voices** play by themselves, "Sound off" is one tap ("As built: hearing the hosts" above). No pictures while
  solving, only sound. On two devices it plays on the one with the sound.
- **Message the hosts**: a quiet link under the results. A sheet with "I'm done - my time is 1:02:14", "I have a problem"
  and a text field (300 characters). The moment is the tap on the link's button, by the synchronised clock, and the
  server keeps the arrival beside it. This is the backup for a time: it works without video, from any device that opened
  the personal link, also when the Done button is taken over or the phone was replaced. It never creates a result. The
  hosts see it in the control room and in Moderation with "Use this time", which opens the review (or the results desk,
  when there is no recorded finish) with the time filled in and the host saves.
- **A host's message** ("Restart in 2 minutes") covers the top of every screen with a sound until "OK", on the stage
  screens too. The last three can be read again. A camera-only device shows it and stays quiet when another device has the
  sound.

### Window after Done

Full screen on a phone, a wide panel on a computer, as soon as Done was tapped. In this order:

1. The time, "3rd place so far", the undo with its seconds. Then "Final" or "Waiting for the organiser" (`waitsForHost`).
2. The photo with its controls and the profile switch (part B).
3. The time-lapse: "Being made, about 4 minutes" → Watch, Download, "Let others watch" (part G).
4. Live results, the full list - a long name wraps here; in the running screen's box of fixed height it keeps one line, so
   the own row is never pushed out of it.
5. "Join the talk": opens the lounge and asks for the microphone there. "Go to the lounge" without it. Built 2026-12-23
   (§2 "As built: screens", "Window after Done").

It can be closed and opened again ("My result") from the lounge and from the screen after the round. "Keep puzzling" and
the pieces question at time-up stay as they are.

### Live results: what counts

`OnlineBoard` (service, cached per round) joins official results with the finishes not official yet:

| State | Shown |
|---|---|
| Official result | place, time |
| Done tapped, undo running or not confirmed yet | place and time, marked "just now" |
| `waitsForHost` (late, no pictures, finished again after a removal), or the round is in review mode | time, "waiting for the host", no place |
| Not finished at the end | pieces, after everybody with a time |
| Undone or taken out | the row goes |
| A host removed the result (venue.md §4) | the row goes; neither finished nor still puzzling in the counts |

The last one stays in the service's answer as `no_result` (ids only): they are not solving - the lounge and the stage stay
open to them -, and it does not hold the publishing. `OnlineBoard::forPages()` takes it out of what the pages get.

Places follow `OfficialResultsRanking`, so nothing jumps when a time becomes official. One finish per entry by
`OnlineFinishRule`. Before the start the same answer holds `{ready, total}`. A new "just now" finish sends the signal
at once. Rounds with several puzzles show what their official results show; no puzzle names are in the answer.

Only people of the event with a personal link, and its hosts, see this before publishing.

**Open question for the board panel** (2026-12-18, from the panel seam): a Finished tap made offline lives in the
page's own progress on the device (`compete_flow.js` `saveProgress()`, the event outbox) until it is sent - it is not
in `state`, which is all a panel gets in `update()`. So the board and the result window cannot show "my time, just now"
while offline from what the seam passes. To decide before D builds them: pass the page's own finish (`shownFinish()`,
`pageFinish()`) beside the state in `update(state, {screen, …})`, or let the board read the outbox itself. **Decided
for the window** (PR 3, "As built: screens"): the page passes its own finish beside the state as the context getter
`result()` (what `paintFinish()` shows, an offline Done too). The board still shows the server's rows only.

### Publishing

The public results page shows a round only after `PublishRoundResults`, today a host's click. For the venue (Jan, 2026-12-17): a round with automatic results **publishes itself** once its clock has ended, the time-up questions had their
5 minutes and nothing in it is waiting for a host - at the latest 30 minutes after the end. A result still waiting then shows
"Waiting for the organiser" without a time and appears when confirmed.

- `online_round.publishes_itself` (column default false; on for rounds set up while the organisation has a venue; a
  switch in the Online timing settings). Never for rounds in review mode.
- `PublishOnlineRoundWhenDone`, delayed from the round's end, asked again every 2 minutes until 30; it dispatches
  `PublishRoundResults`. A round the host unpublished is never published by itself again.

### Offline, video down

The clock, Done, undo and the time of the window work without any network (built). Live results then say "No connection -
your time is saved". Messages to the hosts wait on the device with their moment and are sent later. Video down: "Hear the
talk" says that the sound is not available; everything else is untouched.

### Guests, privacy, secrets

Guests have all of it but the profile switch and their own upload. Names by `people`. The board never tells the puzzle.
The time-lapse of somebody else is not offered while the round runs.

### Platforms

Web: two columns from 992 px. Phone browser and apps: one column, live results fold under the camera, the window after
Done is a sheet; on Android the system Back closes the sheet first (the `overlay` bridge component), on iOS a swipe down.
iPhone: sound starts only after a tap - "I am ready" is that tap. Switches in each platform's look, as in result photos.

### Data, messages, files

- `online_message` (id, competition, round, channel `to_all` / `to_hosts` / `lounge` / `table`, participant or host,
  text, `client_ms`, `received_at`, deleted by, deleted at) - one table for parts D and F, pruned after 30 days.
- `SendOnlineMessage` (id from the page, a repeat changes nothing), `PublishOnlineRoundWhenDone`.
- Branch `venue-round` owns `compete_controller.js`, `compete_flow.js`, `panels.js`, `templates/compete/`, `OnlineBoard`,
  the four reads' controllers (`people` with a first simple version, B completes it), the message form in the control
  room. §8 of venue.md (automatic confirmation also with the camera) stays in it.

### Tests

Characterisation tests stay untouched. New: board = official ranking for the same times (parity), one shared answer for
two viewers, a budget of 2 statements on a cold cache and 0 on a warm one, practice sends nothing, message kept offline
with its moment, publishing (waits, gives up after 30 minutes, never after an unpublish). `SecretPuzzleRoutesTest`,
`DraftCanaryTest` and the two privacy canaries get the new reads.

**Built last:** practice steps 2 and 4, the microphone test, message history. **Never:** live results, the window, the
message to the hosts.

### As built: live results and publishing (2026-12-18, branch `venue-round-board`)

- **The answer**: `GET /api/compete/{token}/board` (`ApiBoardController`, the compete API's limits, `private, no-store`) →
  `OnlineBoard::of()` over `GetOnlineBoardRows` (2 statements cold, 0 warm; Redis 2 s, `SharedAnswers`: no answer from
  before a write's commit after it). `{roundId, asOfMs,
  status, review, counts: {total, ready, finished, unfinished, puzzling}, rows: [{ids, state, place, seconds, pieces}], didNotStart: [ids]}`
  - participant ids only, no name, no puzzle; the same for everybody in the round. States `official`, `just_now`,
  `waiting` (review mode, or `OnlineWaitsForHost`: late, no pictures around the finish, or a tap ahead of its own
  arrival - `OnlineReviewAssessment::isClockAhead()`, the `clock_ahead` flag the automatic confirmation stops at; the
  puzzler's state says `waitsForHost` for the first two only, its page has no words for a wrong clock yet), `unfinished` (pieces at time-up, only once the round ended). A did-not-start entry has no row,
  is not counted as puzzling and is only named by its ids in `didNotStart` (no page draws it). A pair/team is one row (its going members' ids). Places = `OfficialResultsRanking`
  over the rows with a place, across the whole round - **divisions are not ranked apart yet**.
- **Names**: `OnlinePeople::forParticipant()` adds everybody entered in the link's round with `video: null,
  boardOnly: true` (blocked missing, private masked as everywhere); whom a page may *meet* is unchanged. The page always
  has the `people` and `board` addresses; one `PeopleDirectory` per page (the controller's), shared with live video. A
  board row with an id the names do not know asks for them by id (`people.js` `missedId()`: one read within 10-15 s, at
  most 3 tries per id - a newcomer appears, a blocked person stops asking).
- **The signal** `online.board` (`OnlineBoardSignal`: forget, then a data-free public update on the stopwatch topic):
  `ApiEventsController` after a tap, undo, "Keep puzzling" or time-up pieces (`RecordedOnlineEntryEvents::$boardRounds`);
  `OfficialResultsLiveUpdates` (`entriesChanged`, `refresh`, `roundChanged` - desk, review, automatic confirmations and
  withdrawals, publish/unpublish) for a round with online timing; every change of the event's people or their rounds
  (the participants sheet and what goes through it, the import, a join by the link or at the venue door, a host's yes, a
  team invite, a spot from the waitlist, leaving and going again) through `SignalOnlineEventPeopleChanged(boardToo:
  true)` - once after the commit, in this order: `online.board`, `online.people`, `online.venue` (who comes into a round
  that runs is out of the lounge: `OnlineRoundEntrantsSignalTest`). Without `boardToo`, so `online.people` and
  `online.venue`: the results tools (a new entry, advancing, taking out), which tell the board of their round
  themselves, a take-back that unlinks an account, and the round's "who meets whom" settings. `round_state.js` `pushAction()` ignores it.
- **The panel** `assets/online/board_panel.js` (screens `running`, `finished`, `after`): reads at once, on the signal
  after a random 0-2 s, never closer than 3 s, every 20 s only without a live stream (`context.streamLive()`), nothing
  once it left the screen. Running: the last 5 finishers + the own row in a box of fixed height; after Done: everybody.
  A row whose ids are not all in `people` is not drawn, the places stay. A failed read keeps the rows and says "No
  connection - your time is saved". The panel context gained `people()` and `streamLive()`. While the host's stage
  shows its Results or Live scene (both draw the same results) the board folds to its title and line ("Live results ·
  2 finished") by CSS alone (`compete.scss`, `:has(.compete-live-stage[data-scene="results"])` / `[data-scene="live"]`,
  2026-12-21): rows and the Hide button go, the switch and the reads stay, the window after Done keeps its list. The
  speaking pill over the person's own camera gives way to the stage's caption in every scene.
- **The "Live results" switch**: "Get ready" is not built, so it sits on the board itself (Hide / Show live results),
  kept in `localStorage` `msp:compete:live-results`, default on; off = only the switch, no reads, no names.
- **Publishing by itself**: `online_round.publishes_itself` (default false; `EnableOnlineRound` turns it on when the
  event's organisation - or its series' - has a venue; a switch "Publishing the results" in the Online timing settings,
  `UpdateOnlineRoundSettings::$publishesItself`, null keeps). It counts only with automatic results
  (`publishesItselfNow()`). `OnlineRoundEndSafetyNet::planPublishing()` queues `PublishOnlineRoundWhenDone(endsAtMs)`
  5 minutes after the end (also when the switch is turned on later). Under the participants lock the handler stops for
  a switch off / review mode / results ever published (an unpublish is final) / an end that moved; from 5 minutes after
  the end it publishes through `PublishRoundResults` when no row of the fresh board is anything but `official` (an
  entry with no Done and no pieces does not hold it) - else it asks again every 2 minutes (and at 30 minutes); at 30
  minutes it publishes whatever waits. `OnlineRoundPublishedLiveUpdates` tells the pages after the worker's commit. A
  changed time limit of a started round (`EditCompetitionRound`, every path that edits a round) plans the safety net
  and the first ask again for the new end - the old chain stops at its next ask.
- **Still open**: the offline Finished on the board (the open question above - the board shows the server's rows only);
  ranking per division; the RealtimeKit tile before names (docs/TODO.md).

### As built: messages (2026-12-18, branch `venue-round-messages`)

- **Table** `online_message` (id from the page or the host's form, competition, round, `channel` `to_hosts` / `to_all`,
  `kind` done / problem / text, participant + entry for a puzzler's, `author_id` for a host's (SET NULL), `text` ≤ 300
  characters, `claimed_ms` = the tap on the synced clock, `received_at` = the server's arrival, `read_at`, `handled_at`
  + by whom, `seq` = the round's `to_all` messages numbered in commit order). Parts F's `lounge` / `table` channels and
  "deleted by" come with F. A repeat of an id changes nothing - also the same id from two devices at once: a puzzler's
  message is serialized by the event's participants lock, a host's by the round's message lock
  (`OnlineMessage::lockKeyOfRound()`), each held until the commit.
- **Puzzler → hosts**: `POST /api/compete/{token}/messages` (`ApiSendMessageController`) → `SendOnlineMessageToHosts`
  (under the participants lock): a round of the link's online rounds, ≤ 5 a minute and ≤ 30 a round per participant,
  text trimmed, Done carries no text; a moment ahead of the arrival or older than 12 h is kept as no moment (null).
  A refusal answers **200** `{sent: false, refused}` (the page keeps no connection trouble); never a result, never an
  entry event. A new message signals the hosts' list (`OnlineMessageSignal::toHosts()`, data-free, its own topic
  `/online-round/messages/{roundId}`).
- **The panel** `assets/online/messages_panel.js` (every screen but a dead link; the link only on `running`,
  `finished`, `timeup`, `after`, `taken_over`, `second_screen`, never in a preview): the sheet keeps the moment of the tap on the link and shows the
  round's time then ("I'm done - my time is 0:12:34"). The sheet is a non-modal `<dialog>`: Android's system Back closes
  it first (`native_overlay_controller.js` closes `dialog[open]`) and the typed text waits for the next opening (Cancel
  and Send forget it); it is never drawn anew while open. Opening it brings it into view (`scrollIntoView`, centred -
  the notice may cover the top; `scrollBehavior()`) with its first choice focused - never the text field (the keyboard). A message waits in an outbox on the device (`msp:compete:messages-outbox:`)
  and is sent again every 15 s until answered, and at once when the page is back (`resumed()`) - a refusal drops it,
  `too_many_now` keeps it. The status line reads
  the newest own message (sent / seen / dealt with).
- **Host → everybody**: the control room's box (`templates/online_rounds/_messages.html.twig`, a partial Moderation can
  include) - presets + 300 characters → `SendOnlineHostMessage` → `online.message` on the stopwatch topic (data-free)
  + the hosts' list. Phones read `GET /api/compete/{token}/messages?after=<id>` (between two rounds also the next one's, `&nextAfter=`: README §5.4 "After a round") (`GetOnlineMessages::forParticipant()`:
  the round's `to_all` messages after the id **in `seq` order** - the next number is taken under the round's lock, so a
  later number is never committed before an earlier one; never the arrival (to the second, taken before the commit) or
  the id - never a name - and the link's own `to_hosts` ones, nobody else's) with the
  board's pacing (`assets/online/paced_reader.js`, shared now: 0-2 s spread, ≥ 3 s apart, every 20 s only without a
  live stream; a failed read again after 3, 6, 12… ≤ 20 s; again when the page is back). A message not answered covers
  the top (`role="alertdialog"`, no dialog: Back leaves it) until OK: the newest in full, the earlier ones behind "+N
  more" (`compete.messages.more`; opened: newest first), the texts scrolling inside a box of two lines, so the notice
  stays about 8.5rem high and Finished below (~10rem down at the least) stays free at 390 px; drawn anew only when what
  it shows changes; every text in the page's surface colour on the info blue (6.5:1 light, 8.8:1 dark; OK the other way
  round), a shade at the bottom of the texts while more is below (CSS only, `background-attachment: local`). It covers
  the clock while shown, folded or not (left so: the opened box is no taller than the folded one, and OK closes it); OK answers every message up to the newest one shown (five waiting, three on
  top: all five) and is kept per device and
  participant (`msp:compete:messages-ok:`), so a reload shows only the unanswered ones (at most the last 3). **Only news
  alerts**: the device keeps when it first read the link's messages (`msp:compete:messages-since:`, the server's
  clock of that answer); a message that arrived more than 2 minutes before that (`FRESH_MS`) - a device opened
  mid-round gets the round's last three - is only in "read again", as seen. The page keeps the server's order. The sound
  (`Beeps.notice()`) only on the device that has it (`devicePlan().sound` - a camera-only device stays quiet).
- **Hosts see them**: `online_round_messages` (the list part, no-store) in the control room, newest first, name =
  the entered name only (never a profile's), kind, the round time claimed, tap + arrival in the event's zone, "late"
  past `OnlineLateReport::MAX_LATE_MS`. Live by the data-free topic + a 20 s poll (`online_messages_host_controller.js`,
  the venue's `HeldList` / `FreshControls`). **Use this time** (Done with a time; a new tab, nothing saved): marks it read,
  then the review with `?participant=&moment=` when the entry has a Finished tap (`online_review_controller.js` puts the
  moment in once), else the results desk with `?entry=&time=H:MM:SS` (the editor opens with the time typed in). **Handled**
  marks it for every host. ONLINE_ROUNDS_MANAGE on every route.
- **Keeping**: account deletion deletes a player's messages to the hosts and nulls their authorship;
  `myspeedpuzzling:prune-online-messages` (30 days, daily on production and the sandbox).
- **The connection line**: a failed messages read or send does not move the compete page's connection line, like the
  board's and the names' (`compete_api.js` `countsForConnection()` - a dead link still does); the panel says it in its
  own line. Reply to one person and the Moderation page come with part F.

### As built: screens (2026-12-18, branch `venue-round-screens`)

Get ready, the lobby, the practice and the window after Done - panels on the seam, plus a minimal change to the
controller, listed below.

- **Switches** (`assets/online/round_settings.js`, the one reader): Live results (on), Beeps before
  the start (on), each `on`/`off` in `localStorage` under `msp:compete:<name>`. Panels get the storage from
  `deviceStorage()`, which never throws (a browser may throw on merely reading `localStorage`). Live results is the board's switch (same
  key as before, `board_panel.js` reads it through here). The panel `settings_panel.js` shows them on `checklist`
  and `waiting`; since 2026-12-21 it has no fold of its own - it stands in the "More options" / "Change my settings"
  sheet (`options_panel.js`, "As built: Get ready and the lobby, calm" below; the device stays ready, so it never drops
  out of the ready count). "Make my time-lapse" stays part G's own panel, right under it. **"Add my result to my profile" is left out**
  (part B; no fake switch).
- **Device rules**: only `deviceLook()` decides, passed to panels as the context getter `device()` (`{look, sound}`). A
  camera-only device (`look: camera`) gets no switches; the Done device and the simple timer (always `both`) get them.
  The camera part is today's checklist, unchanged.
- **Test my microphone** (`mic_level.js`): the audio context made and resumed in the tap itself (iOS starts a later one
  suspended), `getUserMedia({audio})`, an AnalyserNode level bar for 10 s, then the tracks
  stop and the audio context closes - every way out (stop, time, refusal, leaving the screen, the page hidden or left -
  `visibilitychange` / `pagehide`, the lounge preview's microphone too; a tap opens it again). Without an AudioContext
  there is no bar and an opened microphone says "works", never "we heard nothing". Nothing is sent. The tap
  asks the system permission. The apps need no native change: the iOS shell grants media capture for our host
  (`requestMediaCapturePermissionFor`), Android has `RECORD_AUDIO` + `MODIFY_AUDIO_SETTINGS` and Hotwire's permission
  delegate. Only the iOS `NSMicrophoneUsageDescription` text does not mention this yet (docs/TODO.md).
- **Hear the talk** is no switch here any more: the hosts are heard by themselves (§2 "As built: hearing the hosts"), and
  `hearTalk` is the Lounge's own speaker toggle, on unless it said off on this device.
- **Beeps before the start**: the controller's countdown beeps (real and practice) play only when `startBeepsHere()`
  (the switch on and `soundsHere()`).
- **Lobby** (`lobby_panel.js`, `waiting`): "96 of 150 people are ready" (`compete.lobby.ready`, plural) from the board
  answer's `counts`; a pairs / teams round counts its pairs / teams and says so - the answer's `unit` (`people` /
  `pairs` / `teams` from the round's category) picks `compete.lobby.ready_pairs` / `ready_teams` ("Ready: 1 of 6
  pairs" - a label, so no verb has to agree with a count the plural does not choose by; demo rehearsal 2026-12-21;
  never "people" for pairs) - `paced_reader.js` at once, then every 20 s (a device getting ready signals nothing), at once on
  `online.board`. Right after "I'm ready" on this page (`readyTappedAt()` in the panel context, set by the tap only)
  the own phone counts at once (+1, never over the total, `shownCount()`) until a read started `SELF_SETTLE_MS` (4 s)
  after the tap - asked for then, so the count is right within seconds, not 20 s. A reload, or the lobby again later,
  shows the server's count as it is: the server already holds this phone (the walk saw "3 of 3" for 6 s, then "2 of 3"). The hosts' last message is the messages panel's own (`compete-messages__last`, on `waiting` only,
  stays after OK). "Change my settings" is the settings panel. The stage keeps its mount element (part E).
- **Practice**: the yellow bar on the practice screen ("Practice · nothing is sent or saved" + "Round 1 starts in 12
  minutes" - `compete.practice.starts_in`, painted by the controller from the real round's view - + "End the
  practice"). The panel `practice_panel.js` draws the four dots and steps by `practiceStep()`, the robots' list from
  `practiceBoard()` with the board's own row drawing (`drawBoardRow()`), "I tapped by mistake" (context
  `undoPractice()` → `practiceUndone()`, the real undo's guard and 10 s), and in step 4 a local hand and the microphone
  with its level (only this device hears it) + "You are ready" (context `endPractice()`). Nothing reads, sends, stores or
  refreshes; the robots exist in this panel only. `practiceEndsNow()` closes it when the real countdown starts or the
  round runs.
- **Window after Done** (`result_panel.js`, mount `result`, screens `finished` + `after`): a non-modal `<dialog>` that
  opens by itself on `finished`. It is full screen on a phone and a wide panel over a dimmed page from 62rem; it stays
  below the hosts' notice. Its order: the time, "Place 3 so far" / "Place 3" (`ownPlace()` of the board's last answer,
  `boardShare` - no reader of its own, nothing while Live results is off), the undo (context `undo()` =
  `undoFinish()`), then "Final" (`decided`/`recorded`) or "Waiting for the organiser" with the finished screen's own
  caption (late, pictures, verifying). The status comes only from context `result()`, which `paintFinish()` fills
  (`finishCaption()`, `waitsForHost`, `personDecision()`); the window has no rule of its own. Then the time-lapse and
  the live results: the `timelapse_video` and `board` mount elements are **lent** into the window while it is open and
  go back to their place on close (a comment marker keeps it). One video and one board, never copies. One guard, `UNDO_GUARD_MS` (1.5 s, compete_flow.js): a control of the window that
  opened by itself takes no tap for it, and the undo (window, finished screen, practice) is **disabled with its
  seconds** until `undoGuardLeftMs()` is 0 - never a tap that silently does nothing. Close,
  Escape (on the document while it is the topmost open dialog; a late `close` of an earlier window is ignored), the
  backdrop and Android's Back (`native_overlay_controller.js` closes `dialog[open]`) close it. In the iOS app
  (`leave-guard` advertised) a `native-leave-guard` element is held while it is open, so the back swipe closes the
  window instead of leaving the round. A result that comes a frame after the screen still opens it (it keeps wanting to
  open while on `finished`). "My result" under the screen opens it again (finished and after). "Keep puzzling"
  and the pieces question at time-up are untouched: the window is not on `timeup`, and "Keep puzzling" is under it.
  Close is a ✕ in the corner (`aria-label` "Close", 2026-12-21); the way on is a full-width **"Go to the lounge"** at the
  bottom, shown only while the lounge card is on the page and the person may be in it now - never while the lounge is
  closed, never for somebody taken out or banned (or still solving): the lounge card's `data-lounge-out` (the venue
  read's refusal, '' when none) is the one signal. It closes the window and, once the window has closed (the lent parts
  back), brings the lounge into view (same tap guard).
  **"Join the talk"** (part F, 2026-12-23, an online club's wish of 17 Dec): above "Go to the lounge", solid with a
  microphone icon ("Go to the lounge" turns outlined under it), only while the lounge card says one tap may open the
  microphone - `data-lounge-talk="1"`, written by `lounge_panel.js` `talkReady()`, the Microphone button's own rule:
  inside an open lounge with video of theirs today, not Hands only, not in line, not at a table, the video reachable,
  the microphone off (or held). A request on its way (`busy`) does not count. Never while a tap could still be the Finished one: hidden while
  the page's `undoGuardLeftMs()` runs and in the window's first `OPEN_GUARD_MS` after it opened by itself, and the tap
  checks the guard once more. It takes the place "Go to the lounge" had, so for `OPEN_GUARD_MS` after it appears it is
  shown disabled (a finger on its way to "Go to the lounge" never opens a microphone). It shows while the 10 s undo still runs: an undo afterwards takes the voice away on the
  server (`LoungeSolvingAgain` → `StopSpeaking`, and `countingAmong()` never lists who solves) and on the page (the
  lounge panel is not on `running`: unmounted, the microphone closes) - it never comes back without a new tap. The tap
  calls context `unlockSound()` (`voiceUnlock()`: iOS plays nothing a tap did not start), sends `compete-lounge:talk`
  on the lounge card - the lounge asks again by `talkReady()` and opens the microphone as its button does
  (`loungeVoice open`, then the venue read, then the browser's microphone; never a `stop`; a tap while a request is on
  its way is kept and asked right after) - and then goes to the lounge like "Go to the lounge". A browser that refuses
  the microphone lands in the lounge's usual "microphone refused" line with Try again. Otherwise the foot is exactly
  what it was. The apps grant the microphone already (iOS `UIController`, Android `RECORD_AUDIO`).
- **A host's message while the window is open** moves to the bottom of the screen (`compete.scss`,
  `:has(.compete-window[open])`) and the window keeps room under its content - Close and the time at the window's top
  stay free, the notice stays above the window.
- **Dark mode**: the theme's headings and the site's white outline buttons are overridden inside `.compete`: every
  heading (`.compete :where(h1…h6, .h1….h6)`, one class, so a heading's own colour - time's up - wins) and each of our
  heading classes (`.compete-title`, the panels' titles) take `--compete-text` (#373f50 was 1.7:1); outline buttons are
  transparent (7:1); `.form-label` (the pieces question) takes `--compete-text`, `.form-text` `--compete-muted`,
  `.text-danger` `--compete-bad` - every site class on the page was looked up in the compiled site CSS for a fixed colour. The harness checks the
  compiled CSS and sweeps every heading class of `templates/compete/` and the panels for a colour of its own.
- **Layout**: the screens and the panels now stand in one column `.compete-main` (page.html.twig), so on a wide screen
  the panels sit under the screen beside the camera instead of becoming extra columns.
- **Controller changes** (beyond the seam, minimal): panel context getters `result()`, `undo()`, `device()`,
  `practice()`, `undoPractice()`, `endPractice()`; `paintFinish()` stores `resultFacts`; `undoPractice()`; the beeps
  gate; `practiceEndsNow()` in place of the inline condition; the bar's `practiceStartsIn` field.
- **Tests**: `tests/online-round-screens-harness.mjs` (`OnlineRoundScreensScriptTest`, with the texts Twig renders in all
  six locales - no `%` left anywhere), new scenarios in `online-compete-harness.mjs` (practice functions) and
  `online-messages-panel-harness.mjs` (the lobby's last message).

### As built: Get ready and the lobby, calm (2026-12-21, branch `online-get-ready-lobby-calm`)

The February proposal's screens 3 and 4 (A2 + A3): one big button, at most one quiet link, nothing said twice. Measured
in the walk (camera round, step on, phone): Get ready 143 → 53 words, 7 → 4 controls; the lobby 69 → 60 words, 4 → 1
control. A first-timer meets 215 words before "I'm ready" (welcome 162 + Get ready), 305 before.

- **Get ready** (`_screen_checklist.html.twig`): title "Set up your camera" (camera rounds; "Get ready" in a
  simple-timer round). A camera round has two numbered to-dos (`_todo_row.html.twig`): "1. Whole puzzle area in the
  frame" = the `camera` check (ticked while the camera is live; Switch camera beside it) and "2. Photo of your empty mat"
  = the `emptyMat` check ("Take the photo"). A simple-timer round has no to-dos. Under them **one summary line**
  (`_ready_sum.html.twig`): "✓ Camera, clock and connection work" / "✓ Clock and connection work", "Checking…" while a
  check is still `warn`, and when a check is `bad` (or the camera needs Try again) the line gives way to **that one row**
  with its own detail and fix (the controller paints every copy of `[data-compete-check]`; CSS shows the first failing
  row only - `$compete-fails`). No milliseconds, no "uploads", no "synced" on the line; the photos row is labelled
  "Photos". The wake and charger rows went: "Tip: plug in your charger." is one line, the wake tap stays the banner.
  "Try it first (1 minute)" and **"More options"** are two quiet links on one row under "I'm ready". The ready hint
  keeps only the reasons the summary does not show (detection, partner). The step off = no Get ready at all (#1125).
- **The sheet** (`options_panel.js`, mount `options`, first in `_panels.html.twig`, screens `checklist` + `waiting`):
  "More options" on Get ready, "Change my settings" in the lobby - the link and the sheet's title. It **lends**
  (comment marker, given back on a screen change and on unmount, a steady screen moves nothing - like the result
  window): the `settings` panel (beeps, live results, microphone test), `profile`, `timelapse`, the
  second device (`.compete-devices`), on Get ready also "How to set up" and the camera-seen note
  (`[data-compete-options-item]`), in the lobby its "Try it first". Get ready's "Try it first" is lent beside the link.
  A `<dialog>` shown non-modal + backdrop: a bottom sheet with a grab bar on phones (swipe down ≥ 96 px or a flick
  closes it; not from 62rem, where it is a centred panel), ✕ (`aria-label` "Close"), backdrop, Escape while topmost,
  a `toggle` event for Android's Back (`native_overlay_controller.js`), and in the iOS app (`leave-guard` advertised)
  a held `native-leave-guard` so the back swipe closes the sheet. A new screen closes it. `settings_panel.js` lost
  its own fold.
- **Switch changes are heard** (`round_settings.js` `watchSettings()`): `saveSetting()` tells the watchers (each call
  caught), so the lobby's beeps sentence follows the switch at once.
- **Lobby** (`_screens_round.html.twig` waiting + `lobby_panel.js`): the big "4:19" stays the controller's; the panel
  **lends** its count line into the caption's slot ("until the start · 96 of 150 people are ready", the ` · ` by CSS;
  hidden while there is no count), its card into the slot under it ("Keep this page open." + "You'll hear 3 beeps, then
  GO." only while `saysBeeps()` = Beeps on and the device has the sound) and the `stage` panel's element into the top
  slot (`[data-compete-lobby-top-slot]`, page.html.twig), all given back on unmount in reverse order. The joined count of
  a round without the step stays. Gone from the lobby: the static keep-open line, the empty camera strip (CSS), the
  practice / second device / time-lapse / settings (in the sheet). Kept: the puzzle card, the time limit, "You are in
  …" with the planned start (the viewer's zone), the organiser's Start timer, detection.
- **The top** (`.compete-lobby-top`, waiting only, never on a filming-only device): the stage card when on air (the
  speaker is a pill with a microphone on the host's tile - `_compete-stage.scss`), else a calm card with the event's
  logo (`EventLogo::ofCompetition()`, render var `event_logo`) and name - never a black box. The own camera becomes a
  thumbnail in the top's corner (top right: the stage's pill is top left) while no to-do is open; a round without the
  step with a to-do still open keeps the big picture with its frame and the to-dos right under the card ("Worth a look
  before the start"), and no calm card. From 62rem two columns: the top left (56 %), the screen right. On a page with
  live video the calm card takes exactly the stage card's room (padding + a 16:9 box, `--stage-room`), so a host going
  on air mid-countdown moves nothing - it only fades in (walked: 230 px both, phone; a results or shared-screen scene,
  or "Video can't be reached" under the picture, still differs); without live video it stays a short card.
  **A device that only films gets no stage** (`lobby_panel.js` lends it only when `deviceLook()` is not `camera`, also
  later in `update()` once it stops only filming; the stage panel never showed there): it is propped over the mat and
  nobody watches it - no sound, no video data, the battery kept for the camera. The speaker is named once: their camera
  tile goes first under the pill and loses its corner label (`stage_panel.js` `markNamedAbove()`, the tile whose
  `data-tile` is exactly `{speaker's video reference}:stage-camera` - never by name; again whenever the page's video adds
  tiles), every other tile keeps its name - a screen the speaker shares too keeps its label and its place before every
  camera. The reference equals the hall identity of the tile (`h:{random}`, `OnlineStageView::ref()` = the session's
  moderator identity) - walked with one host (name once) and two hosts (the pill's tile first).
- **Finish detection on Get ready** (`_detection_check.html.twig`): the third to-do of a camera round, in the same calm
  pattern - "3. Raise both hands once to test it" with its one button (Test / Try again / Skip). Its line shows only
  while it matters (`data-code`): loading, the test running, the trouble with its fix; never the to-do's words again
  ("untested") and nothing once it passed. The old 30-word hint went (the running screen says "Done? Raise both hands -
  or tap Finished.").
- **The puzzle card's painter** (`round_puzzle.js` `paintPuzzleCard()`): the placeholder lies under the picture in one
  box; a picture that does not load leaves the placeholder - never an empty box. The sheet makes the page behind it
  `inert` while open (and lets go of exactly what it made inert) - but never what stands above it: a host's message
  (its OK works, also one that comes while the sheet is open - the messages panel and `.compete-banners` are only
  quietened child by child); unmounted mid-drag, it takes its pointer listeners off the window.
- **Tests**: `online-round-screens-harness.mjs` - the settings panel without a fold, `watchSettings` + `saysBeeps`, the
  sheet (lending per screen and back, labels, ✕ / backdrop / Escape, `toggle`, swipe and flick, the iOS guard), the
  lobby's slots and beeps; every locale renders the sheet's texts. `CompetePageControllerTest` pins the mount order.

## 3. Part E - stage and studio

### The idea

The **stage** is what hosts show to everybody in the hall: before the start, in the lounge, and to whoever hears the
talk. It is not a video we mix. It is a small state on our server ("scene: presentation, slide 4, on air: Eva"), and
every page lays the scene out itself from the pictures and cameras it already can load. So a scene changes in a second,
costs nothing on a server, fits a phone and a computer, and slides work while the video is down.

The **public watch page** (`online_watch`, the `studio` meeting per round) stays what it is, for events with spectators.
One device is in one meeting, so a host on the stage is not in the studio at the same time. With a venue the host's
Studio page opens on "Stage" and has "Public broadcast" as a second tab = today's page, unchanged.

### Who sees what

- **Hosts**: `online_stage`, `/en/online-competitions/{competitionId}/stage`. Scenes with a preview ("Next") beside what
  is on air, "Go live" / "Off air" (since #1138 "Put hosts on air" / "Take hosts off air"), microphone and camera, Share my screen, the slides, the people asked to the stage,
  the hosts' message form, counts (ready, solving, finished). Tabs Lounge - Stage - Moderation like the mockups.
- **Puzzlers before the start**: the stage above the clock in the lobby; the round's clock and the countdown are always
  in front of it. At "10" it goes away by itself.
- **During the round**: no picture, the voices only (§2 "As built: hearing the hosts").
- **After Done**: the stage is the big tile of the lounge (view "Speaker").
- A camera-only device never shows the stage; the Done device does, or the computer of the same person.

### Scenes

| Scene | What | When |
|---|---|---|
| Host | the host's camera, with people on the stage beside it | first |
| Presentation | the slide or the shared screen big, the host small | first |
| Results | the live results, drawn by the page itself from `board` | first |
| Live | the hosts' cameras, the puzzle cameras of people still solving (the lounge's Puzzle wall, 4 on a phone / 9 on a computer) and the live results - "As built: Live" | built 2026-12-21 |
| Puzzle wall | up to 16 puzzle cameras the host picks, or "closest to the end" by hand | second |
| Side by side, Winner | two cameras with their times; the winner's card and photo | last |

Showing a wall to people **still solving** is impossible by design: they get no pictures during the round.

### Showing something to everybody

Three ways, in this order on the page:

1. **Slides - work on every device, phones included, and without video.** The host uploads pictures (JPEG, PNG, WebP,
   up to 60, 10 MB each) on the stage page at any time before the event and sorts them. A PDF is turned into pictures in
   the host's browser (pdf.js - a new dependency, in a chunk of its own that only this page loads) and uploaded the same way; the page says how to save a PowerPoint or
   Keynote file as PDF. No office files on our server, no converter. During the event: Next / Back, big enough for a
   thumb. A slide deck belongs to the event and is copied by "Duplicate".
2. **Share my screen** - the browser's own sharing (`getDisplayMedia`), video only.
3. **The camera** - a phone's rear camera on a box or a paper.

What can share a screen (browser-compat-data of MDN, December 2026):

| Device | Share a screen | What else |
|---|---|---|
| Computer: Chrome, Edge, Firefox, Safari | yes | |
| iPhone, iPad: Safari 27 or newer | **listed as supported since October 2026, not tried by us** | slides, rear camera |
| iPhone, iPad: older | no | slides, rear camera |
| Android phone or tablet: every browser | no | slides, rear camera |
| Our iOS and Android apps | treat as no until tried; Android has none | slides, rear camera |

The button appears only where the browser has the function, as in today's studio. Where it has not, the page does not
stay silent: "Sharing a screen needs a computer. Use slides, or ask another host to share." **Any host can share while
another one speaks**, so a host on a phone lets a colleague at a computer do it, and can still press Next for slides.
One screen at a time: a second host sharing is asked to replace the first. The shared screen goes out in full size,
5 pictures a second (the role of `LiveVideoRoles`); enough for slides and a website, not for a film. No computer sound.

**Secrets.** A slide may hold the puzzle. So the hosts' page has all slides, but a puzzler's page is given **only the one
on air**, by a signed address that lives for minutes, and nothing in advance. A slide can be marked "not before the
start"; it then refuses to go on air earlier, with the reason. A shared screen cannot be checked: the first share says
"Everybody sees this, also what is secret."

### People on the stage

The host taps "Ask to the stage" at a person who is done (in the lounge, the people list, raised hands). This reuses
`StudioInvite` with its rules (one open invitation, 2 minutes, join / decline / thank you) plus `place = stage`: the
guest stays in the hall, the page asks for camera and microphone, and on "Join" their voice is let in
(`LiveVideoVoice`) and they stand in the scene. "Thank you" or "Leave the stage" takes both back. At most 4 people beside
the hosts. Somebody still solving cannot be asked; the server refuses.

### Rules and edge cases

- Several hosts may steer. The state has a number; a click made on an old one is refused and the page shows the new state
  - no two scenes fighting.
- The host on air closes the page: after 30 s without them the scene falls to the next host with a camera, else to
  "We'll be right back" with the event's logo. Slides stay. (Since 2026-12-22: a page that goes without the host's own
  Leave is `away` for 25 s with their initials, an asked Leave goes at once, a hidden phone falls back at once - "As
  built: the host stays on air".)
- Between two rounds of a day the stage stays on; it belongs to the event day, like the hall.
- "Off air" mutes the hosts for everybody at once (pages mute the element).
- Guests without an account: nothing is different.
- Blocked host: voice stays, no name and no picture (the rule of venue.md §2).

**Video down:** slides, results and messages go on. The stage page says "Video can't be reached. Slides and messages
still work."
A page that has no part in the video says nothing of the kind (2026-12-23): a pair's or team's phone that only follows the
one that competes (replaced by it, or never ready) and a page without an entry never join the hall, so nothing is down
there - the stage shows the logo (slides and results as usual) without the line. The stage panel passes
`noPart` = `loungeStatus().videoRole === false` to `stageLayout()`; a camera device still joining keeps the line. Before,
the partner's phone of a pair said "Video can't be reached" from the Done to the end (sandbox walk 2026-12-23).
Whether such a phone should watch the hosts by itself (join as a screen) is open; today "Use as a second screen" does it.

### Data, messages, files

- `online_stage` (one per event day: scene, slide, screen host, spotlight ids, number, changed at/by), `online_slide`
  (event, position, file, size, `not_before_start`), files in the venue's store, deleted 30 days after the event.
- `SetOnlineStage`, `AddOnlineSlides`, `ArrangeOnlineSlides`, `RemoveOnlineSlide`. The existing `InviteToStudio`,
  `AnswerStudioInvite`, `EndStudioGuest` get the place.
- Branch `venue-studio` owns `online_stage*` (PHP, templates), `assets/controllers/online_stage_controller.js`,
  `assets/online/stage_panel.js`. Today's `online_studio_controller.js` is not rewritten: the publishing of camera and
  screen is moved out of it into `assets/online/host_publisher.js`, used by both.

### Keep the door open: venue cameras and a broadcast (Jan, 2026-12-19)

Jan's research into streaming competitions (mostly in-person: cameras at the venue streaming into a studio that
produces the broadcast) is **not built now**. Part E must not close that door. Five rules for `venue-studio`, near zero cost:

1. **Sources, not people.** Every on-air or spotlight entry of `online_stage` (and the screen host) is a typed reference
   `{"kind": "participant" | "host" | "camera", "id": "…"}` in jsonb, never a bare participant id. Only `participant`
   and `host` are written today; `camera` is reserved for a venue camera with no person behind it.
2. **The stage belongs to the event day, not to an online round.** Key it on (competition, day). A nullable `label` is
   allowed, so an event can later have several stages (two halls). Nothing in `online_stage` refers to an online round.
3. **Layout is a pure function.** `stage_panel.js` turns the stage state into a layout in one module with no page or
   session code, so a later **program page** (token-protected, 1920×1080, the same idea as the toolkit's `/display/{token}`
   and `?obs=1`) can draw the same stage for OBS or a broadcast without a second scene engine.
4. **Broadcast is a separate seam.** Sending out (RTMP/HLS) and taking in (WHIP/RTMP ingest) never become another
   case of `LiveVideoProvider`; they are their own adapter later. The provider field and the adapter loading stay.
5. **The "not recorded" promise is scoped.** The privacy texts (`venue-privacy`, #1006) say the *puzzle camera of an
   online round* is not recorded, not "nothing is ever recorded", so a recorded broadcast can come later with its own
   consent key instead of breaking a promise.

Reserved for later, in the doc only: the identity prefix `c:` and a `camera` role in `LiveVideoIdentity` /
`LiveVideoRole` (venue.md §2.7), and `people` rows that may carry `sources: [{video, label}]` like `hosts`. Venue
phones on a stand film landscape, and the apps are portrait only, so venue cameras use the browser first.

### Tests

State: order of clicks, fall-back, refusal before the start. `SecretPuzzleRoutesTest`: the `venue` read never holds the
next slide or a held-back one. Draft events: hosts only. Browser walk with two hosts (computer + phone) and one puzzler.

**Built last:** side by side, winner, "Next" preview, the puzzle wall, the PDF conversion (pictures only, the page tells
how to export). **Never:** slides, screen sharing from a computer, the host's camera and voice before the start.

### As built: E (2026-12-19, branch `venue-studio`, RealtimeKit only)

Live video is RealtimeKit only (Jan, 2026-12-19): without `REALTIMEKIT_*` the answer carries no
host video (`OnlineStageView::hostVideo()`) and pages show the slide or the logo with the video-down line.

- **Data.** `online_stage` (`src/Entity/OnlineStage.php`): one per event + day (`day` date, nullable `label`, no round
  column), `scene` (host / presentation / results / break), `live`, `slide_id`, `on_air` + `spotlight` jsonb lists and
  `screen` jsonb of typed references (`StageSource`: `{kind: participant|host|camera, id}`; an unknown kind is skipped,
  never an error), `version`, `changed_at/by`. `online_slide`: event, position, `not_before_start`, file, bytes, size.
  Both cascade with the event (`ConvertCompetitionForeignKeyCoverageTest`). Get-or-create under the stage's lock.
- **Writes** (each under `StageLock` = `online-stage:{competitionId}`, `SerializedByLockMessagesTest`):
  `SetOnlineStage` (`StageAct`: scene, go_live, off_air, join, leave, slide, next, back, share, stop_share; a click on
  another `version` = `outdated`; a held-back slide before **the day's first online round started** (`StageDays::dayStarted()`; see "Jan's decisions") = `not_before_start`, for
  Next/Back too; one screen, `screen_taken` unless `replace`), `ArrangeOnlineSlides` (the order **only**),
  `HoldOnlineSlide` (one slide + the wanted `held` - never a list: an order sent from a view seconds old cannot un-hold
  a slide another host just held), `RemoveOnlineSlide` (off the stage at once, the file left for the prune),
  `RecordOnlineSlides` (≤ 60; an id the event has or twice in a message is skipped, **an id of another event's slide =
  `slide_not_added`**, never a key clash; answers the files of the rows it added). `AddOnlineSlides` is
  `HandledOutsideTransaction`: checks (`OnlineSlideFiles::refusalOf()`: site types, 10 MB, ≤ 60 Mpx by header) and
  stores (≤ 1920 px, private, `private/online-slides/{event}/…`) outside any lock - a resend stores nothing, a foreign
  id is refused first -, then dispatches the record; a refused record deletes what it stored, a file whose id another
  request recorded meanwhile is deleted right after the commit. `PruneOnlineSlides` (`myspeedpuzzling:prune-online-slides`): 30 days after the
  event's last round (`GetExpiredOnlineSlides`) slides, files and stages go; files no row holds after 24 h too
  (`GetStoredFileReferences` knows `online_slide`). An event without a round and without a date ends when its stage was
  last touched - the newest slide added, a stage last changed (2026-12-21; before, such a deck was kept for ever). So a
  deck uploaded to a not-yet-dated event goes 30 days after its last upload; sorting or holding slides is no touch. A
  stage is made only on a day of an online round, so its half of the anchor counts only for rounds deleted since.
  **"Duplicate" copies the deck** (`DuplicateCompetitionHandler::copySlides()`, 2026-12-21): every slide in its order with
  its `not_before_start`, the picture copied to the copy's own folder (never the same file, so either event's retention
  deletes its own); a slide whose picture is gone stays behind (a warning); nothing of `online_stage`. The duplicate page
  says it in one line, only where there are slides (one COUNT). Tests: `DuplicatedOnlineRoundTest::
  testTheSlideDeckComesAlongWithItsOwnFiles`, `OnlineStageHandlersTest::
  testSlidesOfAnEventWithoutRoundsAndDatesGoThirtyDaysAfterTheStageWasLastTouched`.
- **Presence** = telemetry in redis-state, never Postgres (`StagePresence` over `OnlinePresence`: one hash per event
  day, one field per host, written and its expiry renewed by one atomic call per beat - two hosts beating at once never
  overwrite each other, a long day never expires under the hosts): the stage page beats every 10 s with
  camera/screen, gone after 30 s or at once on `left`. `StageOnAir` (pure) decides the scene shown: Off air = no host's camera, screen or voice (Host
  scene = empty); the fall-back = the first host on air whose page is there with a camera, else any host's page with a
  camera, else "We'll be right back" with the logo; slides stay.
- **The shared answer** `OnlineStageView::of()` (1 s, `SharedAnswers`, `forget()` after every write): ids only - a
  host is their random hall id `h:{publicId}` (`LiveVideoHost`), never a player id; only the slide on air, by a
  5-minute presigned link, re-checked for "not before start" at every read; `live` = on air. (`quiet` = the on-air hosts'
  hall ids while off air, for pages of the release before - to be removed.) `forViewer()`: `null` for a draft (hosts only); a host the link's player blocked = `{kind: host, video:
  null, hidden: true}`. Signals: `online.stage` on the stopwatch topic after the commit (`StageSignal::changed()`), a
  beat signals only when what is shown changed (fingerprint); hosts get `stage.signal` on `/online-stage/{competitionId}`.
- **Participant read** `GET /api/compete/{token}/stage` (`ApiStageController`, its own read beside `venue`, so the
  lounge's answer stays as it is). **Decided on every read** (`StageAccess`): banned for the event = `taken_out`, the
  day is over (`LoungeDay::closesAt()`) = `closed`, entered in the running round without a standing finish =
  `still_solving` ("During the round: no picture") - each `{stage: null, refused}`, `still_solving` with `live` (the only
  thing somebody solving learns of the stage, to hear its voices). Unlike the lounge, the stage is
  there before the first start (the lobby). A ban - the moderation page's Ban and the control room's live-video ban -
  sends `online.stage` after the commit (the shared stopwatch topic: every page reads again, the banned one gets its
  refusal); "Take out" for now only leaves the lounge. The day's end has no hook of its own: pages learn it at their
  next read (≤ 30 s). Panel `assets/online/stage_panel.js` on `waiting`, `finished`, `timeup`, `after`,
  `not_entered` (never `countdown` / `running`, never on a filming-only device), paced reads + 30 s poll, names only
  from `people`, results from `board` (≤ 10 rows, nobody it may not name). It draws `stageLayout()`
  (`assets/online/stage_layout.js`: **pure** - state in, layout out; a `camera` source is placed like a host) and hands
  the page's video `stage({cameras, screen, live, container})` (`compete_video_runtime.js`): stage tiles in the panel's
  own box, off air the hosts unsubscribed at once. Video down: slides, results and messages go on, with the line.
- **Whose microphone is heard** - one rule, `assets/online/host_voices.js`, the table in
  `tests/online-host-voices-harness.mjs`. A host's microphone is a **call** (push-to-talk, the control room: always heard
  by everybody) or the **stage's** (heard only while the server's last answer says `live`; while solving the page asks for
  that answer itself, `lounge_talk_panel.js` - also while the lounge is closed). No answer = not heard,
  not even subscribed. Which one it is says the id our server gives with the key: `h:{id}call` only to the control room
  (`online_video_token` `"call": true`, `LiveVideoIdentity::call()`), so no page can claim it. A host's page that says
  nothing (a control room opened before the deploy) is the stage's: a call nobody hears is repeated, a stranger's talk in
  the ears of 150 people who solve cannot be taken back - it must be loaded again. A host in both rooms at once is heard
  once: while the call is open, their stage microphone plays at volume 0. A host not on the stage is muted on its page.
- **Hosts' page** `online_stage` (`/en/online-competitions/{id}/stage`, `?day=` / `?round=`; `ONLINE_ROUNDS_MANAGE` +
  `COMPETITION_EDIT`, no-store): tabs **Stage** (first) and **Public broadcast** (= `online_studio` of the day's first
  round, with the same tabs). The control room's "Stage" links (its ways row, and ⋯ with video - "Studio" until 2026-12-21) and the moderation page lead here.
  **One name each** (B4, 2026-12-22): the broadcast page's title, crumb and h1 say "Public broadcast" like its tab (they said
  "Studio"), the tabs' label is "Stage and public broadcast"; "studio" stays the guest's word only ("Invite to the studio",
  "In the studio") - `OnlineTimingMenusTest::testTheStageAndThePublicBroadcastHaveOneNameEach`. JSON
  `…/stage/state`, `…/stage/act` (field `act`; 409 = refusal + the state as it is now), `…/stage/slides` (one file per
  POST, header CSRF, 422 refusals). Lazy `online_stage_controller.js`: preview through the same `stageLayout()`, scenes,
  Go live / Off air, Join / Leave the stage, microphone (muted whenever off air), camera, Share my screen (only where
  `getDisplayMedia` exists; else the "needs a computer" line - the picker first, as it needs the click, then the
  stage's `share`; refused = the screen stopped at once), slides (upload, order, hold back, remove, show, Next / Back).
  The strip and the preview are keyed by slide id (`assets/online/stage_host_draw.js`): a picture keeps its first
  `src` while its slide stays - every answer's fresh presigned URL never re-downloads or flashes it; the newest link is
  kept aside and taken only when the picture's own fails (expired before a lazy one loaded; ≤ 3 in a row). Share:
  picker, beat (presence says "screen" first, so the act's one signal shows it), then `share`. Publishing camera, microphone and screen = `assets/online/host_publisher.js`, also used by the studio.
- **Door open** (rules above): 1 typed references in jsonb, only `participant` / `host` written; 2 keyed on event + day
  with `label`, no round; 3 `stage_layout.js` pure and tested directly, no program page; 4 nothing new in
  `LiveVideoProvider`; 5 no new "nothing is recorded" text (the slides' help says they are deleted 30 days after the
  event).
- **Tests**: `StageOnAirTest`, `OnlineStageHandlersTest` (also a stale order leaves a held slide held, repeated and
  foreign ids), `StagePresenceTest` (two hours of beats, two hosts, the Redis expiry renewed), `ApiStageControllerTest`
  (also every refusal, a closed lounge keeps the stage, a ban's signal), `OnlineModerationControllerTest` (a ban's
  signal), `OnlineStageEndpointsTest` (also the pixel cap, the `hold` act),
  `SecretPuzzleRoutesTest::testTheStageNeverCarriesAHeldBackOrTheNextSlide`, the Blocklist / PrivateProfile / Draft
  canaries (`tests/OnlineStage/OnlineStageScene.php`), `tests/online-stage-harness.mjs` (layout, panel, keyed strip and
  preview, share order, look: AA light + dark) and a stage scenario in `tests/online-compete-video-harness.mjs`.
- **After the walk of `4aaae1bd0` (2026-12-19)** - measured on the real RealtimeKit service:
  - **Reading at the right moment.** The finished screen mounts the stage before the Done is posted, so its first read
    says `still_solving`. The panel seam got an optional `saved()` (§0): the server took events of this page (a Done, its
    undo) - the stage reads at once, also right after a read under way. A result that arrives with the state
    (`accessKey()`) reads at once too, a board signal while refused reads like any signal. `changesAtMs` in the answer =
    when the last host present counts as gone (on air only; never part of the fingerprint, so a beat signals nothing):
    the page reads 1.2 s after it, as no host is left to signal the break.
  - **A host back after a lost connection joins anew** (`REJOIN_NEEDED`, `realtimekit_session.js` -> `console_room.js`).
    When the SDK comes back under another peer id after it had published, nobody in the room sees that page again
    although its own state says everything is on (50 s, never); with the rejoin they are seen after 8-10 s. The page then
    publishes camera and microphone again, the muted state kept, and beats at once. "Had published" never goes back to
    false: an unpublish only pauses the producer, and such a page publishing again under the new id is never seen
    (measured twice; one publishing for the first time is, after 2 s). The SDK has its id before `join()`. A muted
    studio guest's own track is silenced (`syncStudio()`, `toggleMicrophone()`), so a rejoin publishes it muted; the
    lounge's microphone is stopped with the lost session and the hosts' push-to-talk starts silent and turned off.
  - **Leaving a room really leaves it** (`sayGoodbye()`): the SDK's `leave()` turns the sources off itself and is refused
    (`ERR1100 … Unsupported concurrent calls`) while we still do - nothing was sent, the old connection stayed counted.
    Now: our changes first (≤ 1.5 s), then the goodbye, refused = once more after 2 s, refused again = `console.info`. A
    page that goes stops our clones first, so the goodbye goes out within `pagehide`. Cloudflare's live count, measured:
    a Leave or a closed tab ≤ 2 s, a drop with its rejoin 7-11 s, a killed browser (nothing can be sent) ~15 s (three runs).
  - **`online` = the waiting try at once** (`networkIsBack()` of both `RoomLink`s, the watch page): never a refused
    link, nor the watch page's waits the server asked for (studio full, video off, Retry-After).
  - **A result entered at the desk reaches somebody still solving**: the board shows their own row on the running screen
    -> their page alone reads the state at once, once more 1.5 s later if it still solves (`tellOwnResult()`).
  - **...and so does every other change of it** (corrected, pieces, did not start, taken back; every member's page of a
    pair or team): `boardDiffers()` compares the board's word on the own entry (`ownResult()`, `didNotStart`) with the
    decision the page shows (`entry.decidedByPerson`), on `finished` and `after` too - and over the player's own Done (the
    board's official time is not the one on the page, or "did not start"; the own time recorded by itself is no news). Taken back = solving again with the
    right clock, or what the server says once the round ended. Nobody's Done is touched: it stays in the page's progress
    and outbox and stands again, by its own moment, when the decision goes. Under the board a slow check of the state
    (`deskPollMs()`): while a decision stands in a running round every 60 s; with "Live results" off every 20 s, over the
    own Done too.
  - **A desk result taken back lets the own Done be recorded again** (`OnlineHostResultTakenBack`, from
    `RecordRoundResultsHandler`): `AutoConfirmOnlineFinish` is queued once more, as after a Done (30 s, every rule read again;
    venue.md §4) - also when the own time had been recorded before the host typed another.
  - **Nobody goes on air without a tap.** "Leave the studio" is stored (`LeaveStudio`, told again until the server has it),
    so the hosts see the guest among the earlier ones ("Was on air" - with RealtimeKit told by `onAirTo`, as there is no
    webhook for `onAirFrom`) and may invite again. A page opened again while on air (a reload, the
    link taken over by another device) shows "Go back to the studio" (phase `away`; not while solving): nothing of the studio
    is sent before it, the microphone then starts as it was (`msp-compete-studio-muted`, per invitation). A dropped
    connection without a reload still comes back by itself. The result window closes when the studio comes and "My result"
    is not offered on air (`context.studio()`).
    **A Leave the server did not get** is kept on the device per link (`studio_left.js`, only invitation ids) and told when a
    page opens again, also one without live video (`LeftStudios`, made by the controller; the address is in the page's own
    `urls`); that invitation is not offered as "Go back" any more, a newer one is untouched. Leaving works without
    a media server and with the round's video turned off.
  - **"On air", Mute and Leave are a bar of their own** (`_video_studio_bar.html.twig`): above the camera, the studio and the
    panels on every size, sticky while the page scrolls. It is there only while the studio has taken the place of the
    round's screens, so it never covers a solver's clock or Finished. Under 576 px always one row
    (a title longer than its room breaks in two lines beside the buttons, which keep their 44 px; under 384 px it is a little
    smaller, for "Auf Sendung"): Mute is its icon (a microphone while on, a crossed one while off), Leave one word - the
    full names stay for a screen reader. The microphone's trouble is said in the studio under
    it, so the bar stays one row on a phone held sideways. The panels stand after the studio.
  - **A mute is told to the room before our clone of the track stops** (`letGo()`): the SDK's `audioEnabled` /
    `videoEnabled` are "the given track is live and enabled", so its disable does nothing once the clone is dead - the
    others kept "Talking to the participants" for a muted host. A microphone started silent is published muted and the
    SDK is not asked: it refused a silent first track, which was the failed first press of "Turn on the microphone".
  - **Never style `.compete-stage`**: it is the compete page's own layout (camera beside the screens). The stage's card
    used that name and narrowed every compete page; its classes are `compete-live-stage…`.
  - **Look**: names are pills as wide as the name, a shared screen has the whole width with the hosts' cameras in a row
    under it, in the lobby the stage stands above the clock. Slide errors stand in the Slides section;
    `slide_too_many_pixels` names the limit.
- **The scene Results** (2026-12-20, `stage_results.js`, one drawing for the phones and the host's preview): place, name and
  time of the first 10. The times were in the board's answer already; its rules are untouched - only official and just
  recorded rows, nothing that still waits for a host. The host's own preview reads the board with the state
  (`StageHostView` `results`, only in this scene): the round that runs, else the last one started (`LoungeDay::roundNow()`),
  named when the day has several, and then a line under the preview says that a phone shows the round of its own link. The preview has the organiser's
  names; a phone shows a name only once it knows it (private players and blocks as everywhere on the page).
- **"Stage" stands in the event's More** beside "Lounge moderation", under the same condition.
- **On purpose**: "Only take out" leaves the stage to the person taken out - it ends their lounge only. Blocks work one
  way on the stage: a viewer who blocked a host does not see them, a host who blocked a participant stays visible to
  that participant, because a host on air speaks for the event.
- **Jan's decisions (2026-12-19)**: held slides wait for the day's start - **since 2026-12-21 (coordinator's decision) a
  held slide is free on a day once the first online round of that day has started** (`StageDays::dayStarted()`). For one
  day on 2026-12-20 it waited for every online round of the event, because the deck is the event's and "of the day" lets a
  slide held for day 2 show on day 1 - but waiting for the last day made a held slide useless on day 1. So the hosts
  upload the next day's puzzle slides on that day; the Slides section says so in one line, only when the event has
  online rounds on more than one day (`online_stage.slides.held_by_day`). On a day of several rounds the first start
  frees every held slide - a slide of a later round's puzzle stays the hosts' to keep off air until then (the line
  before 2026-12-20 read "every round of the day"); no stage in drafts (hosts
  only); slides stay in the site's bucket for now and move to R2 later (docs/TODO.md); Off air mutes the stage;
  push-to-talk stays audible, also of a host who is on the stage. **Closing
  the lounge ends its chat, voices and cameras only** - the stage runs on until a host takes it off air or the day
  ends (winners, the goodbye). A ban tells the stage at once (`online.stage`), and the venue's door
  (`online_venue.is_open`) is about checking in - it never gates the stage (coordinator, 2026-12-19).
- **Not built (docs/TODO.md)**: side by side, winner, the "Next" preview, the puzzle wall the host picks by hand (the
  automatic one is the scene Live below), PDF conversion, counts on the hosts' page, "Duplicate" copying slides, the R2
  store for slides (today the site's bucket, private). "Ask to the stage": As built: E2.

### As built: E2 - people on the stage (2026-12-20, draft PR #1114, not released before 24 Dec)

- **One invitation, two places**: `studio_invite.place` (`StudioPlace`: `studio` default, `stage`). Every reader and
  writer of the studio filters `place = studio` (`latestOf`, `isJoinedNow`, `joinedOfForUpdate`, `getInStudioForUpdate`,
  `GetStudioInvites`, `GetOnlinePeople::guestsOfStudio()`), so a stage invitation never opens the studio or gives a
  studio key. The stage's own messages are `AskToStage`, `AnswerStageInvite` (`join` / `decline` / `leave`) and
  `EndStageGuest` (Thank you / withdraw). Each takes `StageLock` first, then `LoungeLock` (`SerializedByLocks`), so the
  nested voice messages run under the lounge lock already held.
- **Who may stand** (`StageGuestRules::assertMayStand()`, asked on Ask and again on Join): the lounge's own refusal
  (`closed`, `taken_out`, `still_solving` with the board read fresh), still solving another round of the day,
  solved in advance (`solved_ahead`), no video number in the hall (`not_in_room`), no device of theirs that can go on
  air here (`camera_not_ready`: the device holding an entry of theirs on the day - its "I'm ready",
  `OnlineEntry::$activeDeviceId` - must beat now, `OnlinePresence`; never ready, a pair's partner whose camera is the
  captain's phone, a lounge visitor in no round, the phone gone). At most `StageGuests::MAX` = 4
  people asked or standing beside the hosts (`stage_full`). One open invitation per person (`already_invited`). The
  invitation runs out after 2 minutes, as the studio's does.
- **Join** = the invitation `joined`, their voice let in as the asking host's Let speak (`AllowLiveVideoVoice`, logged),
  a participant ref in `online_stage.spotlight` (`StageSpotlight::add`). Their page turns on their own lounge camera
  (`stage_panel.js`). The invitation remembers whether that camera was on before (`lounge_camera_before`). **Leave /
  Thank you** (`StageGuestLeaves`) ends the invitation, takes the ref off the spotlight, takes the voice back
  (`StopLiveVideoVoice`, not logged as a mute) and hides the lounge camera only when the stage turned it on
  (`HideLoungeCamera`, kept as their own "off" so no page turns it on by itself). This happens on the server, so it works with their page closed too.
- **One read rule, nothing written when it changes**: `StageGuests::shownAmong()` shows a guest while **their joined
  invitation** holds, within the stage's window of the day - **never by a live voice** (2026-12-24: muting to cough
  threw a guest off). Hidden at once: starting to solve (`stillSolvingAmong`), a Join from before a round of theirs
  (`takenBeforeTheirRound`, since `answered_at`), a page gone for 62 s (`LiveVideoVoices::pagesAreGone`). Solving does
  not end the invitation; a guest no longer shown frees the place (`AskToStageHandler` ends such a joined invitation on
  the next Ask). **Their own microphone off** (Mute on the guest line - the one place: while they stand, the Lounge hides
  its own Microphone, camera and Raise hand and says "You're on the stage: use Mute above.", `lounge_panel.js` by
  `compete_video_page.js` `standsOnStage()` / `onStageStanding()`; `StopSpeaking`)
  keeps them standing, muted: `StageGuests::mutedAmong()` = standing without an open voice, shared per day as the stage
  is (`StageMutedGuests`); the answers leave them out of `voices` and list their hall ids in `muted` (the tile says
  "Muted", the host page's guest line "On the stage · Muted"), `me.muted` makes their page publish the camera alone
  (runtime `speaksNow()`), and Unmute = `AskToSpeak`, which opens the voice of a standing guest at once (a closed
  lounge, forced hands and the count of 12 do not hold them back). A guest's tap signals `online.stage`
  (`ApiLoungeVoiceController`). **A host's Mute, a take-out and a ban end the invitation** (after the commit,
  `RemovedGuestsLeave::leave(stageOnly: true)` from `OnlineModerationActController` and `OnlineLiveVideoVoiceController`;
  the control room's ban leaves every invitation as before). `OnlineStageView` adds `guests` (participant ids) and, on air, participant refs in `spotlight`
  with their hall video id. The player ids stay on the server (`_guestPlayers`, `_player`, stripped in
  `withoutPlayers()`).
- **Blocks**: a guest the viewer blocked, or who blocked the viewer, is not on that viewer's stage at all (no picture,
  no id) - as the lounge hides a camera from its blockers. The blockers are read only while somebody stands on the
  stage. Hosts keep the one-way rule above. A private guest is a participant id + a random video number; the name
  comes from `people`, masked as everywhere. Canaries: `BlocklistCanaryTest` (both ways), `PrivateProfileCanaryTest`
  (`OnlineStageScene::standGuest()`).
- **The invitation reaches the phone** through the stage's read: `me.invite` from Redis (`StageInviteSignal`, key
  `stage:{scope}`, the invitation's lifetime). No new poll; the page reads the stage at its signal (`online.stage`).
  `POST /api/compete/{token}/stage/answer` `{inviteId, answer}` (`compete_api_stage_answer`). Leave with an empty
  `inviteId` finds the open stage invitation itself (a reloaded page). Refusals answer 409 with the reason.
- **Phones** (`stage_panel.js`, `compete_video_runtime.js`, `stage_layout.js`): the prompt "A host asks you to the stage"
  with Join / Not now (Not now hides that invitation on this page only), then "You are on the stage" + Leave the stage.
  A guest's camera is received only while the stage lists it, at `SPOTLIGHT_LAYER`, in the stage's own box (≤ 4
  guest tiles after the hosts' tiles, `guest: true`). A page with no stage - solving - receives none of it. Their
  voice is heard with the stage on air when the lounge lists it (`voices`).
- **Hosts**: "Ask to the stage" in the moderation lists (raised hands, voices, people, only where `view.canListen`;
  own route `online_stage_guest_form`, so the moderation controller is untouched), the Stage tab's "People on the
  stage" (asked / on the stage, Withdraw / Thank you, `ask_guest` / `thank_guest` acts of `online_stage_act`). The
  preview draws the guest tiles like a host's (a guest's picture exists only where their lounge camera publishes - see
  the walk below).
- **Statements**: a phone's `/stage` read is 7 statements, 8 while somebody stands on the stage (the viewer's blockers).
  The shared answer it reads (TTL 1 s, one build for those who ask at once - `SharedAnswers`) costs 10 to build, 15
  with a guest; it is built at most about once a second per day while phones read. Pinned by
  `ApiStageControllerTest::testAStageReadCostsFewStatements`.
- **Review of the stage and studio (2026-12-20)**: a stale or second "Thank you" in the studio deletes the studio
  participant only when that end took them off air (`wasOnAir`), never the person back on air with a newer
  invitation. "Invite to the studio" refuses `still_solving` and `taken_out` (the ban for the rest of the event; "Only
  take out" lets them come back). Stage presence is one field per host **and page** (`{player}|{device}`, the page's
  id in `sessionStorage`), folded into one presence per host, so a host on two devices no longer flaps the speaker.
  Held slides waited for every online round of the event for a day - back to the day's first round since 2026-12-21 (above).
- **The second review (2026-12-21)**: a stage invitation is never read as the studio's - not by the people answer
  (`GetOnlinePeople::guestsOnAirOf()`: a stage guest, joined or long ended, was named to everybody of the round, also to
  those still solving it) nor by a solve in advance (`GetEventsOfAdvanceRun::studioInvitesOpen()`: it was ended as a
  studio guest, refused, and tried again for ever). Every end of a stage invitation goes through `StageGuestLeaves`: a
  host's Thank you, the guest's Leave, the next Ask for a guest gone from the stage, the guest taking their Done back
  (`LoungeSolvingAgain`, before the lounge forgets the camera, so the stage's camera stays their own "off" and the next
  Done puts nothing back by itself) and a solve in advance (`SignalAdvanceRunMovedHandler`, `EndStageGuest` without a
  host). Leaving keeps a microphone open before the Join (the voice's `allowed_at` older than the Join's moment; the Join's
  Let speak leaves such a voice as it is).
- **Known limits**: guests are hidden while the lounge is closed (the read rule is the lounge's). The guest's countdown
  of the invitation is not shown. The intro text names the 4. **Somebody of a simple-timer round is never asked**: that
  round has no live video (`OnlineRound::changeSettings()` forces it off without the camera, since the join link), so
  nobody of it has a number in the hall (`not_in_room`), the lounge offers no camera and the hosts' lists no "Ask to the
  stage". The first walk below ran such a round with video forced on by SQL - a state the site cannot reach - which is why
  its guest was heard and never seen (the page opens no camera in a round without one: `compete_controller.js`
  `cameraIsWanted()`). Not a bug of the lounge (re-checked 2026-12-21).
- **Walk on RealtimeKit (2026-12-20)**: two hosts (a computer 1280 px with camera on air, a phone 390 px), two puzzlers
  (phones), a simple-timer round **with live video forced on by SQL** (see above), load average 9-14. Ask while solving: refused (`still_solving`). Finished → the Ask
  went through 4.6 s later (inside the 10 s undo window - the lounge's rule counts a Done at once; an undo hides the
  guest again by the read rule). Ask → prompt on the guest's phone: 1.0 s and 2.0 s. A puzzler still solving: no stage,
  **no subscribe and 0 bytes** for the whole time the guest stood there (voice only); Finished → the stage 0.2 s, the host's
  picture + both voices (host, guest) 0.6 s - a finished puzzler hears the guest without touching the lounge. Thank you
  (guest's page closed) → gone: host's desktop 0.2 s, the other puzzler 0.2 s, the phone host 1.4 s; the lounge camera
  the stage had turned on went off on the server and the reopened page said "Show my camera" (since then it ends as
  their own "off", so "camera as it was" never turns it on by itself). Fixed after the walk:
  the Join's camera went off in the same second (a read from before the Join), Leave turned off a camera that was on
  before (`cameraWasOn` in the Join's answer), and the invitation came under the result's window after Done (now said
  over it: `stage_invited_notice`).
- **Counts and messages on the Stage tab (2026-12-21)**: one line under the on-air status, worded on the server
  (`StageHostView::countsOf()` over `OnlineBoard`, the shared 2 s answer - 0 statements while warm, 2 when the board is
  built): before the start "Ready: 96 of 150", while running "Solving: 40 · Finished: 110 of 150", after the end
  "Finished: 148 of 150" (finished = finished + unfinished); on a day of several rounds the round's name first. It rides
  the stage's own state answer (`counts`), so no new read; cleared when the state has none. Below the stage the control
  room's `_messages.html.twig` (the hosts' message box: what puzzlers sent + "Message to everybody in the round"), for
  the round of now - `?round=` picks another of the day ("Messages of" links). Test:
  `OnlineStageEndpointsTest::testTheStageTabHasTheCountsAndTheHostsMessageBox`.
- **The studio's own Remove from video and Let speak (2026-12-21)**: the studio page's rows - on air [Thank you, Remove
  from video], earlier ones (the first per person) [Let speak in the lounge, Remove from video] - post to the control
  room's JSON endpoints (`online_live_video_ban`, `online_live_video_voice`; refusals in place of the row's line for 8 s:
  `still_solving`, `taken_out`, `participant_not_in_room`…). **A removal ends every open invitation of the person**
  (`RemovedGuestsLeave`: the same person's rows of the event, stage ones through `StageGuestActs::thank()`, studio ones
  `EndStudioGuest` + `StudioLiveUpdates::ended()`), before `RemoveFromLiveVideo` - they were left `joined` before.
  The moderation page's Ban does not yet (docs/TODO.md). Test:
  `ApiStageControllerTest::testRemovedFromTheVideoEndsTheirInvitationsToTheStageAndTheStudio`.
- **Walk of a camera round (2026-12-21)**: RealtimeKit dev app, Camera on the puzzle + live video turned on through the
  settings page (no SQL for settings), four browsers - a host's computer (Stage tab on air with camera + moderation), two
  finished phones (one asked to the stage, one watching), one phone that joined by the join link and was solving. Video
  bytes per producer from `getStats()` (inbound track → the room's participant): the solving phone received **no video
  at all** - not the guest, not the host, not the other phones - before the Ask, with the guest on the stage, and after
  "Participants see each other" was turned on (the stage never reads that switch; it gates the strip, never shown while
  solving - `stripPlan()`); nobody received the solving phone's camera. The hosts' preview had the guest 1.5 s after her
  Join, the finished phone 2.9 s (≈ 110 KB/s, the stage's size); the solving phone tapped Finished → the stage with host
  and guest 0.6 s later (the positive control). The solving phone did subscribe to the guest's and the host's voice: the
  walk's set-up script had ticked every box of Get ready, "Hear the talk" included - sound only, as designed above.
  Thank you → the stage back to the host on every page, the invitation `ended`.
- **A guest left alone in the studio (2026-12-21)**: ended like a "Thank you" after 3 minutes without the host's studio
  page, by the guest's own stage read - venue.md §2.6 "A host who is gone" (`StudioGuestsLeftAlone`). The studio page
  keeps asking in a hidden tab (every 30 s while it is in the studio room or knows of somebody invited or on air, and at
  once when a guest comes or goes), so OBS in front never ends a guest. A studio page opened before the deploy of this
  (no `?page=studio`) is no sign: hosts reload the studio page after a deploy (organizer guide).
- **Another device takes the entry (2026-12-21)**: "Use only this device", "Use this device instead" and "Film with this
  device" - any `device.ready` that moves the entry (`activeDeviceChanged`) - delete a studio guest's participant in the
  studio after the commit (`StudioGuestTakenOver`, beside `LoungeCameraTakenOver` in the events controller; a statement
  only when the entry moved): the device before is off air at once and its key opens nothing. The invitation stays
  `joined`, so the device that holds the entry now goes back on air by its own tap ("Go back to the studio") - the
  participant is per person and room, so there is no taking one device's key alone. Test:
  `StudioGuestGoneTest::testAnotherDeviceTakingTheEntryEndsTheOldDevicesStudioKey`.
- **Not built** (docs/TODO.md): side by side, winner, the "Next" preview, the puzzle wall, PDF conversion, moving slides
  to R2.

### As built: Live (2026-12-21)

One screen like a video call while a round runs: the hosts' cameras, the puzzle cameras of people still solving and
the live results.

- **The scene** `StageScene::Live` (`live` in the varchar `online_stage.scene`, no migration). `StageOnAir`: always
  shown, like Results; the hosts' cameras only while on air and present.
- **Who sees it**: exactly who sees the stage today (`StageAccess`: never somebody still solving, taken out or after
  the day's end). Somebody solving gets the refusal and no `wall` key at all, so their page asks for no puzzle camera.
- **Whose cameras**: `GET /api/compete/{token}/stage` adds `wall` (participant ids only) **outside** the shared answer
  `OnlineStageView::of()` and its fingerprint - it is per viewer. It is `LoungeWall::forViewer()`, the lounge's Puzzle
  wall (F2) with its rules exactly: the round runs, live video, "Participants see each other", own team left out,
  blocked either way and private players hidden. Only for a link entered in the round or that solved it in advance and
  does not film a run in advance now (`mayWatchTheWall()`), and **only while the hosts are on air** (`stage.live`: a Live
  scene chosen Off air carries `wall: []` on the phones; the hosts' preview keeps it, so a host checks Live before going
  on air - the page says Off air, and these cameras are the control room's anyway); anybody else gets `wall: []`. In LoungeWall's order
  (the people directory's). There is no cheap "closest to the end" fact, so the order is not by progress.
- **Ids to pictures**: the page resolves each id through `people` (`personById(id)?.video`), which gives a video id only
  for somebody this viewer may watch - a missing one takes no place.
- **Layout**: `stage_layout.js` stays pure. Input `wall` (typed refs `{kind: 'participant', video}`) and `puzzleSlots`;
  output `puzzles: [{key, video}]` apart from `videos` (the hosts' cameras, unchanged). At most `LIVE_PUZZLES_PHONE` = 4
  below 768 px, `LIVE_PUZZLES_COMPUTER` = 9 from 768 px (chosen for the first build: 2×2 is what a phone shows legibly,
  3×3 beside the results on a computer). Only cameras the hall has; video down = the results alone with the line;
  every other scene ignores the wall.
- **Video**: the runtime's `stage({…, puzzles, puzzleContainer})` subscribes exactly the puzzles shown, on the small
  layer (`STRIP_LAYER`, 320×180), in the lounge's stagger (`LOUNGE_NEW_TILES_PER_STEP` per `LOUNGE_TILE_STEP_MS`, one
  window for both); one that leaves is let go at once. No stage box (no panel, a refusal, another scene, a device that
  only films - `filmingOnly()`) = none. The lounge and the stage never unsubscribe each other's tiles.
- **No new polling**: the stage panel reads the stage again on `online.board` (somebody finished = leaves the grid),
  when the round's clock changes, and once `END_READ_AFTER_MS` after `round.endsAtMs` (a time limit ends the round with
  no change in the state - `roundEndsAtMs()`; a state seen past that moment before the timer fired reads at once instead),
  through its paced reader; the board is read with it. Statements: a warm Live read
  costs what a Results read costs (7, measured in `ApiStageControllerTest`) - the board (Redis 2 s) and the people
  directory (3 s) are shared answers; the one request that rebuilds both costs 7 more, once per 2-3 s for the whole
  event. The hosts' state adds one row read (`online_round`) in Live only.
- **Results beside the grid** (computer) or under it (phone): `drawStageResults()` with `newest` - the row first seen on
  a later board is marked (`__result--newest`, `aria-current`), the Results scene draws exactly as before.
- **Hosts**: a "Live" scene button and one suggestion button ("Show live" while a round runs, "Show the results" after
  one ended, "Show the host" before the start - `StageHostView::suggested()`), only while it differs from the scene.
  The preview shows the hosts, up to 9 puzzle cameras (`LoungeWall::forHosts()`: everybody in the round without a
  standing finish, same gate, no viewer filters - but nobody whose camera `AdvanceCamera` keeps off: the hosts' `people`
  has every video id, and the stage shows to everybody) and the results. Beside the preview (atop the side column, with live video) the puzzle
  card of the day's round now, from the state's `puzzle` by the phones' rule (join-link.md "As built: the puzzle card on
  the hosts' pages", 2026-12-22) - the control room's console has it too.
- **Platforms**: the compete page in the apps is the web page - one layout by width, no native part.
- **Tests**: `online-stage-harness.mjs` (layout, panel, newest, look), `online-compete-video-harness.mjs` (the runtime:
  exactly the shown cameras, small layer, stagger, none without the stage box), `ApiStageControllerTest` (finisher /
  solver / not entered / waiting for a later round / switch off / Off air, the shared answer holds no wall,
  statements), `OnlineStageEndpointsTest` (suggestion + host wall, kept Off air), `LoungeVenueQueryCountTest` (who
  blocked the viewer: one statement per venue / people read - the cameras, the wall and the strip share it), Blocklist / PrivateProfile / Draft
  canaries (`OnlineStageScene::live()`; `testAPuzzleCameraNeverCrossesABlockEitherWay`: the stage's wall, the lounge's
  wall and the strip, both directions).

### As built: one live sign (2026-12-29)

Decided 2026-12-29 (`onlive` a). Before, a host had two microphones: "Hold to talk" with a call bar in the control room and the
Stage's own. Hosts believed they were live and were not, or were muted and did not know it.

- **One way to talk: the Stage.** The control room has no microphone, no "Hold to talk" and no call bar any more; its page still
  joins the hall for the cameras (`call: true` = an id of its own beside the Stage page's, nothing is published). A control
  room opened before the deploy keeps working for one release: the puzzlers' pages still play a call.
- **One sign in both places** (`live_sign.js`, `.live-sign`): "Not live" (a ring), "Live" (the red dot), "Live, but muted"
  (a crossed microphone), "No connection". Never "off air" - the studio and the Broadcast keep their words.
  - **The Stage says what this page sends** (`stageSign()`), never what the server's list says: after a reload the server keeps the
    host for its grace, and nobody hears them. The page then says "Not live" with "Go live again".
  - **The control room says the server's word** (`me.sign`: `off`, `live`, `muted`, `away`; `StageHostView`, from the beat's
    `muted`), empty until the first answer. The top bar's link says the same: "Stage · Live", or "Stage · Muted" (not red) while this host stands there muted; only
    another host live = "Live". A Stage page of the release before does not send `muted`: plain "Live". A host with two Stage
    windows: one open microphone is enough for "Live"; a window that was closed does not count while the other one is there.
- **Beside the sign the one coral button of the Stage**: "Go live", or "Unmute" while live and muted. "Join the stage", "Join as
  co-host" and "Join the hosts" are all "Go live"; with one other host there the line "Another host is on the stage - you join
  them there, side by side" stays under it. "Without camera" is small beside it and is remembered in this browser
  (`msp:stage:camera`) - then the coral button starts without the camera and "With camera" is the small one.
- **From the tap to "Live" the page says "Connecting to the video…"** (`goingLive`, `renderLink()`), and one tap is one start
  (`starting`): the button is off from the tap on, also before the page has its first answer - a second tap asked for the camera
  and joined twice. The microphone opens once the page has read that the stage is live, and the server says so only after the
  page's first report: that report is followed by a read at once, not by the next poll (up to 5 s for a page the push does not
  reach).
- **What the line beside it says** (`signLine()`): "Tap Allow if you are asked" while the browser still waits for the host's answer (1.5 s
  after "Go live"); "Say something" until the microphone brought a first sound, after 8 s of measured
  silence "We can't hear you yet. Is the right microphone chosen?" with "Choose a microphone" (the bar's own menu) - a quiet hint, no
  warning colour: a host may wait for their turn. It goes with the first sound and never comes again in this tab that day; muted "Nobody hears you"; else "6 may not hear you" = pages
  whose sound waits for a tap (the heartbeat's `hosts: waiting`, `StageHearing`). **On the Stage only the number**, because hosts
  share that page on a screen; the names stand in the control room, there also who turned the sound off themselves.
  The number stands beside "Live"; opened, it takes the lines under the button (in the control room under the button's help line).
- **Hold Space to talk** (`SpaceTalk`, computers): live and muted, the microphone is open while the key is down, also when the
  window loses the focus in between it closes. A repeat counts once, the page does not scroll. Typing, menus, dialogs and any
  control reached with the keyboard keep their Space. While it is held the hint beside the button says "Everybody hears you while you
  hold Space", the button keeps its place and loses its colour. A device without a keyboard (`(hover: none)`) and the apps never read of
  Space. Exception: "Unmute" focused by the control room's tap - a tap of Space
  (< 0.3 s) opens for good, a longer hold only while it lasts.
- **The tap on "Go live", "Mute" or "Unmute" also lets the browser play the other hosts** (`startAudio()` inside the tap): a host who is
  live hears their co-host without looking for "Tap to hear", which stays for a page that only watches.
- **A phone held sideways** (up to 420 px high): the Stage's sign with its button is a strip right above the call bar, else the page's
  head and the clock fill the screen before it. An error ("The browser did not allow …") stands right above it; the bubble "You're muted"
  is left out there.
- **"Still live?"** after a minute of an open microphone without a word, with nobody else of the Stage talking: "Mute" /
  "Stay live" (not asked again for 10 minutes). It never mutes by itself.
- **One Stage tab** (`stage_tab.js`): the control room's button opens the Stage in a tab with a name and from then on only
  brings that tab to the front - **never a new address in it**, a live Stage that loads again takes its host off. Found by the
  handle, else by its name with an empty address; a tab that answers on the browser's channel but cannot be reached is
  said in words ("The Stage is open in another tab"). Live on another device: "Open the Stage here", no "Unmute" that would unmute
  nothing. The apps have no tabs: the button opens the Stage in place.
- **The connection lost**: the host's own picture is dimmed with "Nobody sees you now". **An invitation** unanswered for 30 s of
  its two minutes says "Has not answered yet". **"Write to everybody"** says how many get it ("Goes to all 20, with a sound"). In
  the apps a refused microphone names the way in the device's settings.
- **Privacy**: who plays the hosts' voices is shown to the organisers while the event runs, lives only in the presence and is
  said in the privacy policy ("Data about the round").
- **Left out on purpose**: "I hear nothing" (the answer in "Get ready") could tell the hosts too. It needs new data and a sentence
  in the privacy policy, so it is a decision of its own.
- Tests: `OnlineLiveSignScriptTest` (the rendered Stage page with its real script: reload, mute, Space, the tab, the control room's
  sign), `OnlineStageEndpointsTest`, `StagePresenceTest`, `OnlineControlRoomVideoTest`.

### As built: the host stays on air (2026-12-22)

(The words and the control room's microphone changed on 2026-12-29: "one live sign" above. "Leave" is "Stop live", "Go back on
air" is "Go live again"; what is said here of the control room's call and its bar is gone.)

Jan: "once I approve the video as host, navigating between pages or clicking for the controls should never stop the
video" - Google Meet / Zoom reliability; and "a clear control to turn off camera and mute sound, go off air (the
competition still runs), and a clear 'Leave' like hanging up in Google Meet". On air = the host's camera or microphone
published on the stage, or the control room's call open. Device pickers, the mic meter and mirror came next ("choose
camera and microphone" below), the co-host layout after them ("two hosts" below).

- **The call bar** (`templates/online_stage/_call_bar.html.twig`, styles in `online_rounds.scss`): Meet's round buttons at
  the bottom, a word under each and in the tooltip what it does to the others ("Turn the camera off - everybody sees your
  camera off"); off = crossed icon, red-tinted (only "off" is red); Leave a red pill, last. Both icons stand in the
  markup, every button keeps its width: nothing moves when toggling. Web: Meet's dark bar; iOS app: a floating glass bar
  (FaceTime); Android app: a solid bar edge to edge; safe-area aware. **The page keeps room under it**: the bar's
  own box (`bar_room.js` → `--online-stage-bar-room`: its height with the padding over the home indicator + how far the
  iOS bar floats above the bottom - never the viewport, which a phone's collapsing address bar changes; again on every
  resize of the bar or the window) + a little air is the body's bottom padding, on the stage and in the control room -
  at 390 px the camera preview under "Everybody sees what you share…" scrolls above the bar. Walked at 390 px (stage:
  web, iOS and Android looks, the two-line weak hint; control room with the call open): the end of the page 12 px above
  the bar every time.
  - **"Hosts" or "me"** (review of #1138): the stage's own switch says whom it is about - pill "Hosts on air" / "Hosts
    off air" (a guest alone on the stage: "On air", `people_on_air_badge` - Track 1), button "Put hosts on air" / "Take hosts off air" (the hosts are heard or not, slides still show); the bar
    is only about you - "Hide me" / "Show me" (tooltip "Hide just you - …") and Leave. The guard's "You're on air." is
    about you too.
  - **Microphone** (Cmd/Ctrl+D) and **Camera** (Cmd/Ctrl+E; never while typing - `call_keys.js`): the publication muted /
    unmuted (`HostPublisher.camera()` / `setMuted()` = the SDK's disable…), never a leave and join; the track is kept, so
    "on" is instant and asks for nothing.
  - **Share** (computers only), **Hide me / Show me** (off the stage and back with the same devices - act leave + the
    camera held / act join; the competition runs on; before the first join it reads "Join the stage"), **Leave** (the
    video session ends at once: act leave + `left`, the hall left, the tracks stopped, the memory forgotten; asks
    "Leave? You'll go off air." only while the others see or hear the host; then "You left the stage · Rejoin").
  - Camera off = the phones draw the host's **initials** where the camera was (`StageOnAir` keeps a host with the
    microphone alone; `OnlineStageView` marks the reference `cameraOff`; `stage_layout.js` → main `{kind: person}`,
    no tile, nothing received; `stage_panel.js` / the hosts' preview) - never a frozen or black picture.
  - The control room, while its call is open (`isCallOpen()`: the microphone published), has the same bar: the
    microphone = "Keep talking" (the latch; Cmd/Ctrl+D), a red Leave that hangs up (asks only while the hall hears the host).
- **Never off air by a click** (`assets/online/on_air_guard.js`, harness `online-on-air-guard-harness.mjs`): while on air
  a link (`turbo:before-visit`), a form that would replace the page, the web's Back (`popstate`, `back_question.js`), the
  apps' own Back (bridge `leave-guard`, shell 1.2.1+) and in the apps a `_blank` link to our site ask "You're on air.
  Leaving this page takes you off air." - Stay (solid, focused) / Leave - in the page's own `<dialog>`
  (`leave_question.js`), never `confirm()`; a reload or a closed tab gets the browser's own question (`beforeunload`).
  Off air, or hidden ("Hide me"), nothing asks. The control room asks "Your call is open. Leaving this page closes your
  call." - Leave drops the call, never silently.
  **A Leave that does not take the page away** (a form sent offline: `turbo:submit-end` with an error; a visit Turbo
  cancelled: the page still here `LEAVE_WAIT_MS` = 15 s later) holds again and tells the page (`onStay`: the stage beats,
  back on the stage) - never a page left publishing without its guard; Rejoin and "Go back on air" re-arm it too. While
  the Leave's page is on its way the 10 s beat stays silent (it would put the host back on the stage after `left`). A failed
  visit is Turbo's full load of the address (the page goes), a refused form (422) is rendered (it goes). The web's Back
  steps forward to this page before asking; a step the browser never makes stops counting after `RETURN_WAIT_MS` (1 s),
  so it never swallows the next real Back.
- **Per link** (old links keep working; `target="_blank"` only while on air, given back after):

  | Page | Link | Web, on air | Apps, on air |
  |---|---|---|---|
  | Stage | breadcrumbs, the "Public broadcast" tab, other days (`data-on-air-new-tab`) | new tab | asks |
  | Stage | the "Stage" tab itself (`aria-current`) | stays (a second stage page would take the host's place) | asks |
  | Stage | site navigation, Back, anything else | asks | asks |
  | Control room | every tool (`data-online-tool`: Settings, Round Stopwatch, Displays, Accuracy, Giveaways, Review, Desk, Online timing, Message, Analytics studio, Stopwatch screen, Stage) | new tab | asks (`_blank` ones too) |
  | Control room | `#online-messages` | a jump within the page | a jump within the page |
  | both | tab bar, push taps, the shell's own menu | not on the web | **open**: the shell starts those visits, no page event comes - the grace + "Go back on air" are the net |
- **A page that goes without an asked Leave is `away`, not gone** (`StagePresence::AWAY_GRACE_MS` = 25 s): `pagehide` /
  the controller's end while on air send `act: away` (keepalive) with what was on. The host's reference stays (`away`:
  their initials, "Back in a moment") until the grace ends or the page beats again; an asked Leave (`left`) goes at
  once. A page back after a reload beats nothing before "Go back on air", so it never ends its own grace with a
  "nothing on" beat. Why 25 s: in the walk (below) a reloaded page offered "Go back on air" after 0.7 s and the camera
  was back on a puzzler's phone 5.6 s after the reload, the phone showing the initials and "Back in a moment" from 2.4 s,
  never "We'll be right back"; a phone on mobile data, a slower tap or an app's cold start need seconds more. Longer
  would keep a host who really went on everybody's screen as initials; it stays under `GONE_AFTER_MS` (30 s, a page
  that dies without a word).
  The two readers of `StagePresence` are `OnlineStageActController` and `OnlineStageView` - the lounge, `LostStudioGuests`
  and `OnlinePresence::GONE_AFTER_MS` (62 s, participants) never read it.
  **Two pages of one host** (a duplicated tab, the old tab of a reload): every act carries the page's random `tab` (a
  UUIDv7 per page load, nothing of ours); a beat stores it, and `away` / `left` count only from the page that beat last
  (or when either side says no tab - a page of the release before). So the old tab's keepalive `away` arriving after the
  reloaded page's first beat changes nothing (pinned in `StagePresenceTest`), and a duplicated tab closing never takes
  the live one off the stage. Two pages beating at once: the last write wins until the next beat (telemetry). A page
  brought back from the back-forward cache (`pageshow` persisted) or beating again tells its next going again.
- **"Go back on air"** (`stage_memory.js`, sessionStorage per tab, 12 h, this day only): camera on/off, microphone muted or
  not, hidden or not, written at every change of the host's own buttons, forgotten at Leave. After a reload the page shows
  one big "Go back on air" (a camera needs a tap) that brings back exactly that; without a memory but still listed on air
  (another tab, the app's page process gone) the same button with the microphone **muted** - never open by surprise.
- **A phone hiding the page** (`host_away.js`; the iOS background research of 2026-12-22): iOS mutes a hidden page's camera
  (black frames) but Safari keeps sending its microphone; Android releases the camera. Away when a **phone**
  (`mobile_device.js`: `userAgentData.mobile`, else an iPhone / Android phone user agent; never an iPad or a touch laptop)
  hides the page **and** the platform stopped the camera (track `muted` / `ended`), or the host has the camera off: the
  microphone is **stopped** (the orange dot goes, the phone may let the page sleep), the camera's publication held, and a
  keepalive beat says nothing is on - the stage falls back at once (another host, or "We'll be right back"). A computer
  behind another tab stays on air, as in Meet. Back within `AUTO_BACK_MS` (50 s, under the iPhone's one-minute re-prompt):
  by itself after 2 s (the camera taken again if still muted, a new microphone muted as it was); later, or refused: the
  "Go back on air" tap. `HostPublisher.published()` now means a live track (an ended camera no longer beats "camera on",
  and its tap takes a new camera instead of "turning it off"); `resume()` runs one at a time (the recheck and a tap
  together take one microphone), and what the devices give after the page went is stopped. The control room's call: a phone hiding the page turns
  "Keep talking" off (push-to-talk already lets go on hidden/blur); `beeps.js` / the lounge's analysers resume WebKit's
  `interrupted` like `suspended`.
- **A tablet hiding the page keeps its microphone** (2026-12-29): the host stands on the Stage and looks at the control room to
  press GO, and an iPad takes the camera of the hidden page. Only the camera counts as off (`letCameraGo()`, `cameraGone`), the
  same as for a host whose camera was off before; the beat says it at once. The Stage's sign stays "Live", the control
  room's too, with "Your camera is off - everybody sees your initials." beside it (`me.camera`; also for a host who went
  live without the camera). In front again the camera comes back after 2 s, taken anew if the platform still holds it. After
  50 s only what the platform gave back by itself: else the camera is off and the Camera button opens it, never "Go live again".
- **The connection, for real** (`connection_quality.js` in `realtimekit_session.js`, replacing the constant `good`):
  RealtimeKit's own `mediaScoreUpdate` (under 5 = poor), `poorConnection`, the socket and the sending transport (down =
  "Reconnecting…"); poor at once, good again only after 10 s without a poor score, asked again by a timer. A small line
  in the bar: "Good connection" / "Weak connection - you may freeze for others. Close other tabs or move closer to the
  Wi-Fi." / "Reconnecting…". The puzzler's video status reads the same value (`compete_video.js`: weak for poor / lost).
- **Open**: visits the shells start (tab bar, push taps) and the Android app's tab switch (no `visibilitychange` there)
  need a shell signal; a real iPhone / Android walk of hidden + return (the checklist of the research: re-prompt after a
  minute, Control Center, App Switcher, the silent switch); the control room's unlatched microphone still captures (muted,
  not stopped); `beeps.resume()` is not called on return yet (the compete page, next PR).
- **The walk** (2026-12-22, headless Chrome with a fake camera, RealtimeKit's dev app, a host at 1440 px and 390 px +
  a puzzler phone): breadcrumb → a new tab, the video on; the "Puzzle" link → the question, Stay keeps the video; a
  reload → the browser's own question, then as above; Cmd+D / Cmd+E and the buttons (the puzzler sees the initials);
  Hide me → the stage falls back, Show me → back; Leave → asks, "We'll be right back" on the phone 1 s later, "You
  left the stage · Rejoin", the next link asks nothing; states kept across a reload ("comes back muted"); the control
  room's bar, its question and the hang-up; the bar's iOS and Android looks at 390 px (app user agents). Hidden
  (emulated - headless Chrome cannot hide a tab: `visibilityState` + `visibilitychange`; iOS = the live camera
  reporting `muted` with a `mute` event, Android = the camera stopped with its `ended` event): a computer with a live
  camera stays on air; iOS and Android → the all-off beat at once, the microphone stopped, the phone at "We'll be
  right back"; iOS giving the camera back while hidden → only a new microphone on return, still muted after 2 s → a
  fresh camera; Android → a fresh camera; back after 5 s → on air again ~2 s after showing, by itself, several times
  in a row; back after 56 s → the "Go back on air" tap. Once, in the first long session, the camera taken again after
  that tap reached nobody (the phone's video element had a live track and no frames, also after the phone's reload);
  the same order (a short away, then 56 s and the tap) repeated three times with the sender's statistics watched: the
  host's frames always went out, the phone showed the host again within 8 s twice, once its stage read came later
  (still "We'll be right back" 8 s after the tap, right on the next read) - in `docs/TODO.md`.
- Tests: `StagePresenceTest` (the grace, only the page that beat last may go, the stale keepalive), `StageOnAirTest` (a
  reloading host holds the stage behind one who is there), `OnlineStageEndpointsTest` (`cameraOff`, `away` +
  `changesAtMs`, `left` = break, another tab's `left` ignored), `OnlineOnAirGuardScriptTest` (guard with the real Turbo,
  a failed or cancelled Leave, the Back that never returns, away + back, phone or not, room for the bar, memory,
  quality, keys, the question), `online-stage-harness.mjs` (publisher: mute instead of unpublish, ended / muted tracks,
  pause / resume, two resumes at once; the `person` layout and panel).

### As built: choose camera and microphone (2026-12-22)

Jan asked for Meet or Zoom quality: "mute, choose camera, choose microphone". The stage's bar and the control room's
call bar (`_call_bar.html.twig`, `control_video.html.twig`) have it, the same module on both (`call_devices_ui.js`):

- **A small ▾ on the Mic and Camera circles** (a badge, no width taken, its tap area 44 px) opens Meet's menu above
  the bar: the cameras; the microphones and, where the browser can send sound to another device, the speakers. A pick
  switches **without leaving the air**: the page opens the device itself and the new track takes the old one's place in
  the room (`HostPublisher.useDevice()` → the session's `replaceTrack()`: the same publication, watchers keep their
  subscription, a muted microphone stays unheard, a camera turned off or held stays dark); the old track is stopped
  after. A phone opens one camera at a time (`NotReadableError`): the old one stops first, a blink of black instead of
  a refusal (only on a phone - a computer's camera busy in another app is a refusal and the working one stays; the
  SDK's clone lets the lens go first, `releaseTrackCopies()`). A device that will not open: "That device could not
  start - you're still on the one before." - said only while the one before still works: a phone whose new and old
  camera both fail gets `camera_lost` ("No camera - tap the camera to try again"; out of the room, the beat says no
  camera, the Camera button opens one again), the text always chosen from what is on now (`failedText()`). A Leave,
  away or a new session while the room takes the new track (`replaceTrack()` moved the old one's entry to it): the new
  track is unpublished and stopped, `{ok: false, error: null}`, nothing said; away, the old camera goes out again on
  the way back. A pick while a switch is under way: "One moment…", then that pick (the last one wins). The control
  room has no camera and plays no voices: the microphones only (`console_video.js` `useMicrophone()`; the session
  refusing the swap = out, then published from nothing, silent; refused again = the call's microphone goes as when its
  device ends); Space on a menu item picks it there, never talks (`spaceTalks()`).
- **The menu** (a11y): `role="menu"` holding one `role="group"` per section named by its title (`aria-labelledby`, the
  title itself `aria-hidden`), `menuitemradio` items with a ✓ (while away: the remembered one); arrows, Home / End;
  Escape closes back to the ▾, Tab closes and steps on from it. The hint and notices are for the eyes
  (`aria-hidden`); a screen reader hears them through one live region the bar keeps (`announce()`).
- **Why not RealtimeKit's own device API** (`meeting.self.setDevice()`, `getAllDevices()`…): the SDK runs on a quiet
  `navigator` on purpose (`realtimekit_navigator.js`: one nameless device per kind) and gets our tracks as nameless
  clones (`track_copies.js`), so it neither knows our devices nor their names. The lists come from the page's own
  `navigator.mediaDevices.enumerateDevices()` (`call_devices.js`), shown in our menu only; what reaches the SDK is
  still a clone without label or device id (pinned in `OnlineRealtimeKitScriptTest`).
- **Names**: Chrome's "default" entry reads "System default (MacBook Pro Microphone)", its Windows "communications"
  twin is left out; a device without a name gets "Camera 2" / "Microphone 2". **The apps**: a camera that says which
  way it faces (capabilities, Android's "camera2 1, facing front") is "Front camera" / "Back camera"; a phone whose
  cameras have no names at all (a web view before the camera is allowed) gets those two as choices by `facingMode`.
  The own preview is mirrored (never a back camera, never the stage preview or what the watchers get).
- **Remembered per browser** by device id (localStorage `msp:call:devices`) and asked **exactly** at every start and
  return (Chrome leaves an `ideal` device id aside and opens the system's default - measured in the walk); gone or busy
  = whatever the browser gives (`HostPublisher.open()`), never a refusal - **per kind**: the error does not say which
  device failed, so with both remembered each is asked alone and only the failing one relaxed (a gone microphone never
  costs the remembered camera). The control room asks its microphone alone.
- **Unplugged** = the call's device is no longer listed (`devicechange`, or its track `ended` - an ended track whose
  device is still listed is read again 1 s later; still listed = taken by another app, no unplug: the page goes on as
  before), or the system's default ended (opened again: the default is another device now). On a page in front → the
  system's default (else the first left), said for 6 s with the name of the device that really opened: "Microphone
  unplugged - using MacBook Pro Microphone". Both signals of one unplug make one switch (the second gets the first
  one's answer - the control room would drop the call on a refusal). A hidden page never moves (a phone's camera
  "ends" in the background - `host_away.js` decides there); **in front again** (`visibilitychange`) the lists are read
  and an ended track gets its move then - away on the stage has no track to move (`track()` is null while paused), so
  it never races the way back; the control room keeps an ended microphone while hidden and decides once in front. The
  choice stays, so the device is used again once it is back at the next start.
- **The level on Mic** (`mic_meter.js`): a soft green ring that grows with the voice while the host is heard; it reads
  its own clone of the call's microphone (always enabled, never sent, stopped with the call's track - never a
  microphone held open by the meter; let go at once when the page hides). **"You're muted"**
  (the way to talk stands in the sign, 2026-12-29) above the bar after about 1.5 s of talking into a muted microphone (pauses between
  words count, gone when unmuted or after 4 s of quiet) - on the stage only for the host's own mute where they would
  be heard (on air, live, not hidden), never when the stage muted them. **The control room** (decided 2026-12-22, gone with its
  microphone on 2026-12-29): at push-to-talk's rest (no Space held, not latched) never "You're muted" - talking to the room around you is no mistake;
  only **"Hold Space to talk"**, once a page, when another host on the call spoke in the last 10 s (they may be
  answering; `hintKind()`, not on a phone - the Hold button is in sight). After the host shut the latch themselves (⌘D,
  Mic, "Stop talking"; never the pocket rule's latch) Meet's hint applies until they are on air again.
- **Speaker** (the stage only): only where `setSinkId` exists and not Safari or iOS (none there, or a question for
  each change); every `<audio>` / `<video>` under the page plays on it - the lounge's voices (`lounge_sound.js`, plain
  `<audio>` elements, no AudioContext) - voices that join later too (a MutationObserver, only while a speaker is
  chosen). Walked: a voice element's `sinkId` follows the pick, a later one too, back to the default.
- Texts `online_stage.devices.*` (6 locales) on the bar's `data-call-devices-texts`
  (`online_stage/_device_texts.html.twig`).
- **The walk** (headless Chrome, `--use-fake-device-for-media-stream=device-count=2`, a continuous tone as the
  microphone, `--mute-audio`, RealtimeKit's dev app): two cameras listed, a switch keeps the puzzler's frames coming
  (11-14 frames/s before, during and after), the remembered microphone after a reload, the hint after ~1.8 s, an
  unplugged microphone (emulated: `enumerateDevices` without it + `devicechange`) → the default + the notice, the control
  room's switch then on air; 390 px web, iOS and Android looks (unnamed cameras → Front / Back, no speaker on iOS).
- Tests: `OnlineCallDevicesScriptTest` (lists, names, constraints, memory, speaker, `useDevice()` with a fake session,
  the phone's one camera, the meter's clone, the hint's timing, the ▾ menu, unplugged in both orders, still listed,
  the default ended, hidden, the speaker on every player; review round: one remembered device gone, away / Leave during
  the swap, both cameras failing, the menu's groups and keys, a pick during a switch, the failed pick's words, the
  remembered ✓, unplugged behind another tab, the control room's hints), `OnlineRealtimeKitScriptTest` (the switch
  against the real adapter: one publication, muted stays muted, a nameless clone, an unplugged microphone back in the
  same place, away during the swap = nothing heard or left running), `OnlineConsoleScriptTest` (the control room's
  switch and unplug, hidden until in front, a refused swap, the hint rules, Space in the menu).
- **Open**: a real iPhone / Android walk of the menu (a web view's real labels and facings); the ▾ marks no camera when
  a phone does not report its `facingMode`; the speech threshold (0.12) was tried with a synthetic tone only.

### As built: two hosts (2026-12-22)

(Since 2026-12-29 the button says "Go live" also beside other hosts, §3 "As built: one live sign".)

Jan: "i will eventually want co-host so we will be 2 (usually comentator + host)". Two organisers, two computers.

- **Two equal tiles** (`stage_layout.js`, pure): exactly two stage cameras, both with a picture = `main: {kind: 'pair',
  hosts}` - ordered by video id, never by who joined or speaks, so a speaker change moves nothing; no small tiles, no
  "… is speaking" caption. Hosts only (a host + a venue camera keep the small tile). Three or more, a camera off, an
  away host, one blocked for this viewer (the server's
  `hidden` ref), a shared screen, a slide, results, live or a break keep the earlier layouts (a screen: the hosts as
  small tiles). Compete page (`stage_panel.js`, `data-main="pair"`, `_compete-stage.scss`): side by side, stacked on an
  upright phone under 576 px; the runtime orders the stage tiles by the stage's cameras (`style.order`, its tiles are
  made in subscription order). The host's preview (`online_stage_controller.js renderPreview()`) draws the same pair.
  Pair ↔ one speaker (a camera off, a third host) keeps the card's height `HEIGHT_HOLD_MS` (4 s, `holdHeight()`), then
  a 0.4 s `min-height` ease (none with reduced motion) - a camera back within it moves nothing.
- **Who speaks** (`voice_activity.js`, shared): RealtimeKit's `activeSpeaker` never fires in our `MANUAL` view mode,
  so the level of each host's received microphone is measured here (`streamAnalysers`, the lounge's `levelHeard`,
  800 ms hold - no flicker between words) and the speaking tile gets the ring + green name pill
  (`.is-speaking`, an `::after` border: no size change). Compete page: the stage's hosts by the voice the page plays
  (their stage microphone or their call, `hostPerson()`), never a muted one or one off air; host preview: the own
  microphone + the others' open ones; watch page (not `?obs=1`): the studio's voices. Measured in the page's voice
  context, read at every measure (`streamAnalysers({context: () => …})`): the one a tap unlocked (iOS).
- **Co-host joining**: any organiser can host (`ONLINE_ROUNDS_MANAGE`, unchanged). With another host on the stage and
  me not on it, the Start button says "Join as co-host" with the line "Another host is on the stage - you join them
  there, side by side"; with two or more on it "Join the hosts", no line (a third gets the speaker layout) -
  `stage_start.js`. Start now always joins the stage (before, a second host's Start published media without joining
  it); "Go back on air" (`comeBackNow()`) never joins, nor does a Start while the state lists this host (another tab). The server's order stays as it was - the last to join is first, the speaker of the one-host layouts
  (`testJoiningPutsTheHostFirstAndLeavingTakesThemOff`); the pair ignores it.
- **Echo hint** (`call_devices.js echoHintWanted()`): on the stage with the own microphone, no word of a headset in the
  microphone's or the chosen speaker's name (`looksLikeHeadset()`: headset/headphones/earbuds/AirPods/Bluetooth/
  hands-free + known brands - a guess, no browser tells) = "Use headphones to avoid echo." under the controls, × =
  `localStorage msp:call:echo-hint` = dismissed for this browser. Microphone constraints keep echo cancellation, noise
  suppression and auto gain (pinned; noise suppression removes a pure test tone - fine for voices).
- **Each host's mute state** on their tile in the host preview (red round mic badge, `online_stage.preview_muted`):
  own = the bar's state, others = the adapter's `microphoneState` (`open` / `paused` / null) of every entry of theirs
  (stage + call), also for a page that does not hear them; unknown = no badge. The adapter gives `microphoneState` only
  to a page joined as a host (own identity `h:…`) - a puzzler's or a spectator's page never has it (pinned).
- **Watch page / OBS**: they show the round's studio, not the stage (one device, one meeting); two hosts there were
  already two equal tiles; `gridColumns()` now puts two side by side while each keeps ≥ 0.9 of its stacked size
  (`SIDE_BY_SIDE_SHARE`: 16:9 and 16:10 side by side - before, 16:10 stacked them for a few pixels more), stacked in
  4:3, square and upright boxes (pinned); the watch page now rings the speaker too, OBS stays clean.
- Walk (RealtimeKit dev key, two organisers, fake devices): co-host sees "Join as co-host", both on air, puzzler lobby
  390 + 1440 = the pair, mute one → the ring moves and the other host's preview shows the badge, the echo hint
  dismissed once; a puzzler blocking one host sees one tile; both in the studio = watch page pair with the ring.
- Tests: `OnlineStageScriptTest` (the pair layout's cases, the panel's box + height hold, voice activity, the
  analysers' context, Start's words, the real controller's `start()` / `startMedia()`), `OnlineCompeteVideoScriptTest`
  (tile order, ring by stage voice or call, never muted / off air), `OnlineRealtimeKitScriptTest` (`microphoneState`),
  `OnlineCallDevicesScriptTest` (headset names, the hint's memory, constraints), `OnlineWatchScriptTest` (two hosts' grid).
- A private host's tile has no name for others (`people`' `hosts`: name null for a private one, as designed).
- **Open**: a real two-room echo test; the headset guess against real device names (Windows, Android).

### As built: Bring to the stage (2026-12-24, A3 of design/stage-and-broadcast.md §10)

In a demo the control room's "Invite to the studio" sent a finisher to the round's public watch-page meeting, where
nobody in the event saw them. Jan: the control room brings people to **the participants' stage** instead.

- **The camera tile's button is "Bring to the stage"** (`console_video.js renderStage()`): the same acts as the lounge
  moderation's "Ask to the stage" - `online_stage_act` `ask_guest` (participantId) / `thank_guest` (inviteId) on the
  round's day (`stage_day` = `LiveVideoScope::hall($round)->value`, in the console's video value as `stageDay`), so
  every rule is `StageGuestRules`' and a refusal shows the server's own words (`online_stage.guests.refused.*`) on the tile.
- **The tile says what is true** (`console_invites.js stageTileView()` over the stage state's `guests`):
  somebody not solving while the lounge is open = Bring (disabled with "The stage is full - thank somebody first." at
  `maxGuests`). Lounge open = the state's `lounge.open` (closed before the day's first start, after "Close the lounge", 2 h
  after the last end - the server answers `closed`). Not solving = `stageFree()`: a finisher, or anybody while the round
  waits without a start or has ended **with its extra time over** (the round view's `inExtraTime`, from the live answer's
  `round.extraEndsAtMs` - `OnlineLiveState::round()`, only in a round with extra time); from a scheduled start through
  the running round and its extra time only a finisher. The server refuses the same: `StageGuestRules` counts an entrant
  without a row on the (fresh) board as `still_solving` while the extra time runs (`stillSolvingInExtraTime()`;
  `LoungeAccess` itself is unchanged, the lounge still opens at the limit); asked = "Asked to the stage - 1:35 left to answer" + Withdraw;
  on the stage = "On the stage" + Thank you, or "On the stage - nobody sees it now" while the stage's scene shows no
  people (none, break - `SCENES_WITH_PEOPLE` = host / presentation / results / live, as `stage_layout.js`).
- **The stage state is read by `StageReader`** (`console_room.js`): `online_stage_state?day=` every 15 s, every 3 s while
  somebody is asked, every 8 s while somebody stands on it (only their leaving changes a tile), only while the page is shown; a snapshot replaces the older one whole and an older answer
  never takes back a newer one (`newerStage()`); an act's answer (200 or 409 - both carry the state) is applied at once.
- **"Stage" in the control room's top bar** (`control.html.twig`, `data-online-tool="stage"`, new tab) - for every round;
  with video it carries the state: "Live · On the stage: 2 · Asked: 1" (`stageLinkView()`), red while live. The ways
  row and the ⋯ menu lose their Stage item (`control_video_tool.html.twig` deleted).
- **Only the control room's "Invite to the studio" goes**: `POST online_studio_invite` answers 409 `studio_retired`
  after the same authorisation (an old control room open at the deploy says so, nothing is created) - the control room
  was its only caller; the studio page never invited (it ends, removes, lets speak). **The studio page stays as it was**
  (the Stage page's "Public broadcast" tab, no link from the control room): the host there is what spectators see on the
  round's "Watch live" page (`online_watch`, linked from the event page) until the spectators' page of part B replaces it.
  Kept until then for phones and pages of before: the studio JSON, "Thank you" (`online_studio_end`), the phone's studio
  code, `InviteToStudio`.
- Tests: `OnlineConsoleScriptTest` (snapshot, tile states, poll pace, link, reader order, refusals, the real
  `renderStage()` + acts), `OnlineControlRoomVideoTest` (config, top-bar link, texts, no studio trace),
  `OnlineStudioControllersTest` (409 `studio_retired`, ending an invitation of before), `StageGuestHandlersTest`
  (nobody asked while puzzling in the extra time, asked once it ends).
- Walk (headless Chrome, fake RealtimeKit keys, 1280 + 390): a finisher's tile, a real `ask_guest` refused with
  `not_in_room` (no hall camera without real video), asked and the Live link from real rows, Withdraw on the real server
  (the row ended, the tile back to Bring), on the stage, on the stage unseen and full from a rewritten state answer (a
  guest standing needs a phone in the hall), German at 390 px.

### As built: the control room's tiles stand still (2026-12-25)

In a sandbox walk (stage-and-broadcast design §12.6) a host's click landed on the wrong camera tile: the console orders
the finished first, the newest tap on top, so every finish moved a tile to the top and shifted every other tile and
page boundary - between the host aiming and pressing. **A tile never moves under the host's pointer now**, the way the
venue page's lists hold (`HeldList`, `FreshControls`):

- **The order is held while the host is at the grid** (`console_grid.js orderHeld()`): a mouse over the grid or the
  spotlight (however long it rests there - asked of the page, `:hover`, so no lost enter / leave can stick; never on a
  touch screen, whose `:hover` sticks after a tap), a touch of either within `HOLD_ORDER_MS` (3 s, the rows' and `HeldList`'s
  quiet time - a move, a press, a key, the wheel, focus; leaving counts as a touch), the spotlight open (← → walk the
  order the host sees), or a "Bring to the stage" / "Thank you" waiting for its answer. The first drawing takes the
  order as it is.
- **Held, a tile only changes its state** (`heldOrder()`): every id shown keeps its place - a finisher stays where they
  stood with the finished chip, somebody a filter would take away ("Not ready", "Offline", "Finished") keeps the place
  while still in the round (the controller hands `arrange(shown, everybody)`) - and somebody new comes at the end. So no
  page boundary moves: the next page is the one the host saw coming. Somebody gone from the round goes at once.
- **The new order comes once the host is away** (`HOLD_ORDER_MS` after the last touch, with the next drawing - the
  controller draws the grid every second): the console's order as ever (`orderTiles()`: finished first, newest on top,
  then by name), on the page the host is on.
- **A click on a tile that moved a moment ago does nothing** (`movedOnPage()`, `isFreshTile()`: `FRESH_TILE_MS` 700 ms,
  `FreshControls`' value; only tiles that moved on the page the host looks at - turning the page moves nothing under
  them; a keyboard's click, `detail` 0, always goes through). It covers a tap on a touch screen, where no pointer
  rests over the grid before it.
- **Another filter is another list**: its own order at once (`releaseOrder()`, the host chose it), held again from then
  on - as the rows (`shownOrder = null`).
- Paging is unchanged: 25 tiles a page (`control_video_config.html.twig` `pageSize`); the spotlight's page follows the
  shown order (`pageWith()`), its ← → too (`stepSpotlight()` over the held ids).
- Tests: `OnlineConsoleScriptTest` (`tests/online-console-harness.mjs`, an injected clock, no waits: the pure rules, and
  the real `ConsoleVideo.arrange()` + `clicked()` - a finish under the pointer, a page boundary, the order once away,
  a swallowed click and the keyboard's, a filter's leaver, the host's own filter, the spotlight and a stage act holding).

### Stage (A) and Broadcast (B): the model from 2026-12-24

The design of record for what follows is the Stage and Broadcast design (2026-12-24, builders' copy). (A) Stage = a
Meet-like room of the event day, joining it is going on air; (B) Broadcast = the pro show with scenes, the Live wall,
overlays and the program page for OBS, off until an organiser turns it on. Nothing is recorded, exported or streamed
by us. Both are two states of one day: `online_stage.kind` = `stage` | `broadcast`. The sections below are written by
the PR that builds each part; the stubs say who fills them.

### Spike: two RealtimeKit meetings on one page (PR A0, 2026-12-24)

**Result: go.** One page can be in the hall and in a second meeting (the public stage meeting
`stage:{competitionId}:{day}`) at the same time, and publish the same camera into both.

How it was measured: our SDK 2.2.0 built through `realtimekit-navigator-loader.js`, our own adapter
(`realtimekit_session.js` `joinRoom()`) called twice on one page, the dev app (`msp-spike-test`), headless Chrome on the
Mac with fake camera and microphone, four browsers: a host (1080p camera) and a guest (390×844 window, iPhone user
agent, 640×360 camera, `limitCamera()` as the Lounge camera) each in both meetings, a host-role watcher in the hall only,
a hidden `viewer` in the stage meeting only. Runs of 90-160 s, one after another.

| What | Hall only | Hall + stage meeting |
|---|---|---|
| Guest (phone-sized) CPU, whole browser, median | 8 % | 12 % |
| Guest memory (RSS of the browser, max) / JS heap | 1,054 MB / 10 MB | 1,136 MB / 12 MB (+82 MB / +2 MB) |
| Guest upload (both layers) | 567 kbit/s | 1,098 kbit/s (exactly twice) |
| Host CPU, 1080p into both | 26 % | 165 % |
| Host CPU, the stage copy held to 720p (`limitCamera({1280, 720})` on the stage session only) | - | 45-65 % |

- **Both meetings work at once**: the hall watcher saw the host at 1920×1080 and the guest, the hidden viewer of the
  stage meeting saw both, each meeting with its own peer connections (2 per meeting).
- **Leave and rejoin one meeting without the other**: the guest left the stage meeting at 75 s and joined it again at
  117 s. The hall watcher kept receiving the guest's camera the whole time (no gap); the stage viewer got the guest back
  on the rejoin. Each session publishes its own clone of the page's track (`track_copies.js`), so `leave()` of one stops
  only its clone.
- **Hidden viewers are billed**: the stage meeting's session reported `minutes_consumed` 8.2394 = host 2.9566 + guest
  2.2912 + the hidden `viewer` 2.9916 (RealtimeKit `GET /sessions/{id}/participants`). So a hidden viewer counts in the
  consumed minutes like any participant, as §6.2 of the design assumed. (The `meeting_id` filter of `GET /sessions`
  returned the app's sessions of every meeting.)
- **For S (spectators) to check on real devices**: with two meetings, receivers in **both** meetings saw the host's
  camera drop from the large to the small layer for about 10 s several times (hall watcher at 116 and 146 s, spectator at
  43, 73 and 103 s); the hall-only run never did. Whether the cause is the host's CPU (two 1080p encodes) or the
  module-level maps of `realtimekit_layers.js` (`rooms`, `senders`, one per page, not per meeting) is not known. The
  720p stage copy (design §6.1) is the first thing to try; it also takes the host's CPU from 165 % to about 55 %.
- **Caveats**: a desktop CPU without throttling, not a phone - a real iPhone and Android walk stays for S on the
  sandbox. The fake camera sent 1080p at about 1.0 Mbit/s, not our 2.5 Mbit/s cap (`cameraLayers()`), so a real host's
  upload into both meetings is up to 2 × 2.65 Mbit/s at 1080p, or 2.65 + 0.6 Mbit/s with the 720p copy (its bitrate
  is the Lounge's 450 kbit/s + 150). Audio was published into both meetings but not checked at a receiver.

### As built: A0 - foundation (2026-12-24, branch `online-stage-foundation`)

The seams the three tracks build on; nobody edits the shared files below after A0 except the track named.

- **Data.** `online_stage.kind` (`StageKind`: `stage` = A, `broadcast` = B; default `stage`, immutable) and
  `overlays` (jsonb, the Broadcast's, passed through only for its answer); index (competition, day, kind) - one row per
  day and kind, `OnlineStageRepository::ofDay(…, kind)` defaults to the Stage, so every reader of the release before reads
  the Stage. `online_stage_settings` (one row per event, none = all off): `spectators_allowed`, `broadcast_enabled`
  (+ `broadcast_enabled_at`, the Live wall's consent rule), `stage_screen_share`, the program link's hash
  (`BroadcastLinkToken`: 32 random bytes, kept as sha256), `youtube_url`. `online_broadcast_seat` (B3 makes them -
  "As built: B" B3): a commentator's seat per day, host or link (hash), **`public_id`** - its `k:` id in the hall (a column the
  design's table did not have: the id must not be the row's). Messages `ChangeOnlineStageSettings` (one `StageSwitch` + on/off, merged into the stored switches under the lock -
  two hosts at once keep both changes; Screen share off takes
  a shared screen off the Stage at once; Broadcast on/off sends `SignalOnlineEventPeopleChanged`; off drops the program
  link), `RegenerateProgramToken` (refused `broadcast_off`) - both under `StageLock`. Duplicating an event copies the
  switches only. Migration `Version20261224004529` (generated).
- **Which act a kind takes** = `StageActPolicy::refusalFor()`, asked by `SetOnlineStageHandler` before it makes a row:
  the Stage refuses `scene`, `go_live`, `off_air` (`scene_retired`), `share` while its switch is off (`screen_share_off`)
  and `seat_on`/`seat_off` (`not_for_this_stage`); the Broadcast takes everything, only while it is on (`broadcast_off`).
  New acts: `slide_off` (the call again, the slide stays chosen), `seat_on`/`seat_off` (a seat of that day, not removed).
  `OnlineStageActController` reads `kind` (missing = stage, unknown = 422).
- **The Stage's answer is derived** (`StageOnAir::forStage()`; the Broadcast keeps `of()`): joining is going on air - the
  hosts who joined and are there (camera or microphone; a reloading one behind), never a seat; `live` = any of them or a
  guest standing (a guest stands without any host); a slide or a host's screen = `layout: presentation`, else
  `call`. `scene` stays in the old words (`host` / `presentation` / null) so phones open at the deploy draw it as before;
  nobody there = `scene: null` - never "We'll be right back". `changesAtMs` while live. `StageHostView` takes `live` from
  the answer. Answer fields `kind`, `layout`; cache keys per kind (`online_stage.v3.`). `OnlineStageView::forPublic()`
  = the answer for spectators (no draft, no player, no guests, no `id` in any reference - only video ids) - S calls it
  (pinned in `StageGuestHandlersTest`). A `camera` reference (only in stored rows of before, no act makes one) has no
  video either, so it resolves to nothing there on purpose.
- **Video.** `LiveVideoScope::stage()` = `stage:{event}:{day}`, read back by `fromValue()`; `LiveVideoRoomKind::Stage`
  is never asked for by a page (`askable()` in both token controllers). `LiveVideoKeys`: `stageWatcher()` (hidden viewer),
  `stageHost()`, `stageGuest()` (the ban checks as in the hall), `program()` (hidden viewer of the hall, no `*`),
  `commentator()` (`k:` + the seat's `public_id`, host role for a host's seat, no `*` in its voices - as `program()`). Prune: stage rooms go with the event.
  In `RealtimeKitRequestsCarryNothingOfOursTest`.
- **Card** "Stage and spectators" on Online timing (`_stage_card.html.twig`, `OnlineStageSettingsController`: sends the
  turned switch only, 303 to `#online-stage-card`). The switches do nothing visible yet but Screen share: S reads
  Allow spectators, B reads Broadcast.
- **Pages.** `stage_layout.js` returns `layout` and `empty` (a call nobody is in) beside the old fields. The scene
  buttons are `online_stage/_scenes.html.twig` and their code `assets/online/stage_scenes_host.js` (scenes, suggestion,
  Go live / Off air, the Live preview and wall - B's); the Stage page prints neither, so its one solid button after the
  camera is none. Its start button is "Join the stage" with "Everyone on the stage and in the Lounge sees and hears you
  once you join." under it until the host is in (joining is going on air, design §4.1). It also has "Back to the call" while a slide is on (`slide_off`, `slideOffShown()`), and Share
  only while "Screen share on the stage" is on (`StageHostView` `screenShare`, `shareShown()`; a screen already shared
  stays stoppable; an answer without the field = as before). `assets/online/stage_public_room.js` is empty, called once a page is in the hall (hosts' page,
  `compete_video_runtime.js`) - S's.
- **What the Stage page has lost until B1**: the Live scene (puzzle wall), Results and Break, Go live / Off air. The
  stage answer of `/api/compete/{token}/stage` carries no `wall`; the canaries say so (Blocklist, PrivateProfile, Draft)
  and B adds its own cases for the program's wall.

### As built: A - Stage

Built 2026-12-24 (branch `online-stage-track`; the fixes of the sandbox walk §12 of the stage-and-broadcast design).

- **A guest stands without a host and with the Lounge closed.** The stage window is `StageGuests::isWithinWindow()`:
  from the lounge day's `opensAt` up to (not including) `closesAt()`. `StageGuestRules` lets Ask and Join through a
  closed Lounge inside that window (still refused: `taken_out`, `still_solving`, the day over). The Lounge's own
  switches leave the stage alone: Mute everyone and Close the Lounge skip the voices of guests standing on the Stage
  (`StageGuestsStanding`). A single Mute (`StopLiveVideoVoice`) and Thank you still take them
  off.
- **`voices`** (beside `stage` in `GET /api/compete/{token}/stage`, also in the hosts' state): the hall ids of
  everybody on the Stage now, the hosts' video ids and the spotlight's guests, `[]` off air. A host the viewer blocked
  keeps the voice (hosts keep the one-way rule, design §9.1), a blocked guest is left out like their picture. The
  pages play exactly this list for the stage (`host_voices.js` takes a list; `true`/`false` = an answer of before);
  the runtime adds it to `setVoices()` and the stage's cameras to `setCameras()`, so a guest is heard and seen with
  the Lounge closed or not listing them.
- **Standing there**: the stage panel hands the runtime `standing` + `standingAsOfMs` (the read that said so started
  after the hall's join - `standsNow()`, the same rule as the lounge's camera and microphone); the camera device then
  publishes camera and microphone for the stage, and `compete_video_page.js` keeps the camera running
  (`stageHoldsCamera`). Two paired devices: the filming one shows no stage and receives none of it, but gets `standing`
  - it holds the camera role, so it is the one on air; the other device shows the guest line.
- **`audience`** (`StageAudience`): who read the Stage in the last 45 s (presence key `stage-audience:{event}:{day}`,
  every Stage read and every read of a solver who hears the hosts, `?hear=1`, beats). The guest's `me.audience` (only invited or
  standing) counts the others - never their own page (`count(besides:)`); the hosts' counts line "… · 23 watching"
  (`compete.stage.watching`, plural in 6 locales) counts everybody. Hosts are not in either number. **Decided (Jan,
  2026-12-25): it stays so** - the hosts watching the preview are not counted in the guest's "N watching"; the number
  says how many people of the event see the guest, and the hosts are the ones who asked them up (no code change). Nobody else yet =
  "Everyone watching sees and hears you." without a count (`compete.stage.truth_alone`), the guest line without one.
  A presence error counts 0, logged at info.
- **The prompt tells the truth** (§4.1): the invitation is its own non-modal `<dialog class="compete-stage-prompt">`
  above the result's window (z-index 1075 over 1070): "The hosts ask you to the stage." + "Everyone watching sees and
  hears you · 23 watching", Join / Not now; Escape (`cancel`) and Android's Back (`close()` by
  native_overlay_controller.js, the last `dialog[open]` - the prompt moves to the end of `.compete` while open) = Not
  now, which frees the place; the page's own close is not. iPhone app: a bottom sheet; Android:
  a centred dialog. Standing: the inline line "You're on the stage… · 23 watching" + Leave, with side margins.
  **A device that can't go on air** (the video page's `canStand()` = `hallPlan()` gives it no camera role - never
  "I'm ready" there; a pair's Done device keeps Join, its filming device goes out): the prompt says "Your camera isn't
  set up on this phone." instead of the truth and offers only Not now; unknown (no plan yet) = Join, the server
  refuses what nobody could see (`camera_not_ready`, the hosts read its words on the tile). The control room shows
  Bring disabled with "Camera not set up" below and on hover for somebody whose phone never got ready in the round or
  is offline (`participantView()` readiness / online, `stageTileView()` `noCamera`; staying = unknown = Bring).
- **Never "Someone" for yourself**: a guest alone on the stage reads "You're the only one on the stage." on their own
  page (`stage_only_you`) - in the call too, where the cameras would be (`compete-live-stage__alone`; their own page
  draws no tile of them). **Never twice**: somebody the stage shows on a page is left out of its Lounge tiles
  (`compete_video_page.js` `loungeCameras()`; the runtime keeps their camera for the stage's tile, one voice per
  identity - the hosts' `LoungeSound` plays the stage's voices and leaves them out of the Lounge's).
- **The call** (`assets/online/stage_call.js`, pure, used by the stage panel and the hosts' preview): a guest on the
  Stage and no slide or shared screen = everybody as equal tiles - on a guest's own phones the others only
  (`callView(…, {without})`, keyed by the person; alone there: the results and their line) (hosts first, then guests; one column for one person,
  two otherwise), the live results beside it on a computer and under it on a phone (`[data-main="call"]`). Without a
  guest the layout stays (`stage_layout.js`). The hosts' preview draws the same call inside "What everybody sees",
  each tile named (a guest by `people.person()`); an empty Stage shows the event's logo above "The stage is empty".
- **The voices while solving** (`lounge_talk_panel.js`, since 2026-12-29 without a switch, §2 "As built: hearing the hosts"): reads
  `…/stage?hear=1`, which tells somebody still solving `live` + `voices` only, and plays those voices - never the
  Lounge, never a picture, never a microphone. The Lounge (`…/venue`) is not read while solving any more.
- **"Listen to the Lounge"** (hosts, `lounge_sound.js`): off by default, a new key `msp:stage:listen-lounge` (the old
  one turned on by itself when the host joined with sound); joining never turns it on. People on the Stage are always
  heard (`setStageVoices()`), and the switch's line counts the Lounge only.
- **"Watch the stage here"** (a pair's partner phone, which has no part in the video): one tap joins the hall as a
  screen for the Stage alone (`compete_video_page.js` `watchStage()`, no host videos, never the participants' strip
  even with "Participants see each other" on - `stageOnly`), never by itself; it leaves
  when the stage panel goes.
- Not built here: the public line ("The stage is public…") waits for S's switch. The control room's stable tile order
  (§12.6): "As built: the control room's tiles stand still" below.
- **A draft event's Stage is its team's** (Jan, 2026-12-25 - was `stage: null` for every link since A0): an organiser's
  test run on a draft has the Stage, so the team rehearses before publishing; nobody else sees it, as every draft
  (404 for anybody else, never in a list, a public watch page or a push to the public). The one rule is
  `StageDraftTeam::mayHaveStage()`: a published event = yes; a draft = the personal link's own player, proven to be
  theirs (`isProvenToBeThePlayers()`: an organiser's link of their own row, or opened signed in), may edit the event
  (`COMPETITION_EDIT`'s set: creator, maintainers, the series' and organization's team; an admin). The link's API is
  stateless, so the signed-in browser does not count - only whose link it is; a join-link guest without a player is
  never the team. Readers: `ApiStageController` (the answer via `OnlineStageView::forViewer(…, draftTeam:)` and the
  solver's `live` / `voices`). **Since 2026-12-29 the voices and `live` of a draft go to every personal link**, only the picture
  is the team's: a stranger's answer is `{stage: null, live, voices}`, `isLive()` (no caller today); `StageGuestRules::assertMayStand()` refuses anybody
  else on a draft (`draft_team_only`, "This event is a draft: only its team is on the stage…", 6 locales), so a
  stranger is never asked onto it nor stands there. Unchanged and closed: `forPublic()` (spectators, the program
  page) and every public surface of a draft (`DraftCanaryTest` reads through a stranger's link and a guest's).
  The hosts' own pages had the Stage of a draft before (the Stage page, its preview, the control room). Test:
  `ApiStageControllerTest::testADraftEventsTeamRehearsesOnItsStageAndNobodyElseSeesIt`.
- **Extra time on the Stage's results** (`stage_results.js`): a board row marked `inExtraTime` carries the shared
  "Extra time" tag (`extra_time.tag`), on the phones and in the hosts' preview, and the rows keep the official
  ranking's four groups (`official_results_ranking.js` `compareResults()`) - the board's places unchanged.

### As built: the start on the Stage (2026-12-29, branch `online-stage-start`)

A host on air with one tablet does not leave the Stage page to start the round: a hidden page loses its camera (on a phone the
microphone too, `host_away.js`). `online_stage/_clock.html.twig` stands over the call: the round's clock, its state, how many
phones hold the start, "Start in 10 s" and in its place "Cancel the start", with "Reveal … at GO" and "Test start" where the
round has puzzles waiting for it.

- **Behind another tab** the clock is right the moment it is seen: drawn in the very task the tab comes to the front (browsers
  slow a hidden tab's timers down), and a Stage the push does not reach goes on reading while hidden
  (`readsWhileHidden()`) - it would else show "Not started" over a running round until its first answer.
- **One start logic**: the control room's own controller (`online_control_controller.js`) without its `grid` target, the same
  routes, the same partials. "Start at", "End now", the people and the review stay in the control room.
- **Which round** (`LoungeDay::roundToStart()`): the one running (extra time too), else the next to start, else the last.
  The counts and the messages keep `roundNow()`, the round just played - after its end the two may differ. On a day of
  several rounds the others are links in the card.
- **A frame of its own** (`online-stage-clock`): another round changes the card only, the host stays on air. The frame is
  rendered without a clock too - an answer without it would load the whole page.
- **Nobody in the page nor in its poll**: hosts share this page on a screen, and the control room's list says who solved in
  advance (§7 "The secret"). The card reads its own answer, `event_round_clock` (`OnlineLiveState::forClock()`): the clock and
  how many phones hold the start, numbers only - "Not yet: names" stays in the control room.
- **A double tap never undoes itself**: "Start in 10 s" and "Cancel the start" stand in one place, so whichever comes rests
  for a second (`online_control_controller.js` `REST_MS`) - in the control room too, and when another host started.
- **One height on phones** in every phase and language: "Join the stage" and "Mute" below never move in the ten seconds
  before GO.
- **A secret puzzle around GO**: the page names it no earlier than a puzzler's page does - "Reveal … at GO" comes from
  `OnlineControlSecretPuzzles` as in the control room, its list read again on a reveal elsewhere (`secret_puzzles.js`, here
  without rows). From the tap until ten seconds after GO its place keeps its height and says one line: revealed at GO /
  stays secret / is revealed - in the ten seconds on both sides of GO nothing below moves. `event_round_clock` says it as
  numbers (`secretAtStart`: how many, and their moment - null = a test start), so a start from the control room reads the
  same; a test start is marked "Test start" beside the state for as long as its clock runs.
- **"Counting down" from the tap**: a start is stored in whole seconds, so ten seconds begin at up to eleven; the card says ten
  (`stage_clock.js countingDown()`). "Start scheduled" is a start planned at a time.

### As built: A4 - the Stage and the Lounge video for simple-timer rounds (2026-12-24, branch `online-stage-simple-timer`)

A simple-timer round (`camera_mode` none) has no puzzle camera, and `changeSettings()` still forces its `video_enabled`
off. It gets a **hall for talking** all the same: `OnlineRound::hasHall()` = `videoEnabled || cameraMode === None`.

- **Server: who reads `hasHall()`** (everything else stays on `videoEnabled`; since 2026-12-31 the two hall keys, the phone's
  `settings.hall` and the spectators' gate ask `hostsCanBeHeard()` instead - the next section): the hall key (`LiveVideoKeys::mayBeInTheHall()`,
  `ApiVideoTokenController`, the hosts' `OnlineVideoTokenController` - the old studio stays `videoEnabled` only, 409
  `video_unavailable`), the venue's `me.video` / `me.roundVideo`, `LoungeModerationView` (the Cameras section, the
  microphones, "Ask to the stage"), `OnlineStageWatchGate` (spectators) and the event page's "Watch live"
  (`GetEditionRounds.online_video`). The phone learns it from `round.settings.hall: true` (`OnlineParticipantSettings`, a key
  only for such a round: camera rounds keep their settings and hash; a simple-timer round's hash changes once at the deploy).
  The control room console (camera tiles), the Puzzle wall (`LoungeWall`), the studio and its handlers are unchanged.
- **The phone joins the hall only for a reason it has now** (`compete_video.js talkingHallPlan()`, `hallOn()` / `talkingHall()`
  in `compete_video_basics.js`; the controller loads the video chunk for it): while solving (countdown, running) only when
  "Hear the hosts" was tapped and the Stage is live (`lounge_talk_panel.js` → `stage({live, voices})` without a container) - sound
  only, never a camera there; in the lobby (waiting) only once the hosts are heard in this round and the Stage is live, or after
  their own tap in the Lounge (talking camera open, Microphone let speak, sat down at a table) - never because the Stage
  is live or the Lounge open, also between two rounds (the Lounge there shows no one's camera until such a tap). **A
  live Stage in the lobby offers "Watch the stage here"** (the pair partner's button and words, `compete.stage.watch_here`,
  without its line about a partner's phone): the tap joins the hall with the device's camera role, publishing nothing,
  for the Stage's picture and sound alone (`talkingHallPlan()` `stageOnly`, `compete_video_page.js lobbyWatchable()`;
  the runtime gets the Lounge panel's "leaving" plan meanwhile - `forwardLounge()` - so no Lounge voice or tile), until
  the Stage panel goes at the countdown; from there the voices go on (the tap counts as "Hear the hosts"). The tap is also the one
  the browser needs for sound. Nothing reads or polls for it; on Done, time's up and after
  while the person is inside the Lounge, their talking camera is open, or the Stage is live and the hosts were heard in this round.
  RealtimeKit bills every connection, so what this costs is: nothing for a phone in the lobby or solving that never
  tapped "Hear the hosts" (no hall connection, no `video-token` request); one receiving connection for each finisher in the Lounge and
  each phone that hears the hosts (sound only while solving); a sending one only for a camera turned on by its tap.
  The device holding the entry only, never a second screen (a pair's partner phone keeps "Watch the stage here"). Out of
  the hall the Stage shows its logo and words without the picture, never "Video can't be reached" (`loungeStatus()` says
  `videoRole: false`).
- **The talking camera** (`assets/online/talking_camera.js`, in the video chunk, never `camera.js`: no frame grabber,
  evidence or photo consent reads it): the Lounge's Camera on such a round first says "Everybody in the event may see you.
  Not recorded." with "Turn on camera" / "Not now" (`lounge_panel.js`, texts `compete.lounge.talking_camera_*`); only
  "Turn on camera" calls `getUserMedia` (front camera, 640×360, no audio - the microphone is asked by the voice alone,
  as before), so the browser's permission prompt comes then and never before - also not by "Camera as it was" (it asks
  only a device that publishes). A refusal sends nothing to the server and says why (blocked / no camera / didn't start);
  an open camera is then shown (`ShowLoungeCamera`). It goes out by the runtime's own rule (`showsCameraNow()`: the
  Lounge shows it, or the person stands on the Stage), at the Lounge camera's size. It closes at the countdown of the next
  round, on the Lounge's Camera off (the lens at once), and once nothing has held it for 8 s (`TALKING_RELEASE_MS`; the
  tap holds it 20 s until the Lounge shows it) - never on one look, so the Lounge mounting again on time's up / after, a
  failed read or a stream that came back keeps it. Closed while the browser still asks (the page left, the countdown
  came): `stop()` starts a new generation and the camera that arrives for the old one is stopped at once (`open()` says
  `stopped`, the Lounge says nothing) - never a lens left on. Shown on the server but not open on this page (a reload): the button says "Show my camera" again.
  Standing on the Stage after a reload opens it again (their Join was the tap; the permission was given).
- **Bring to the stage** (Lounge moderation's "Ask to the stage"): `StageGuestRules` `camera_not_ready` asks, for a
  round without a puzzle camera, `talkingCameraIsOut()` - the Lounge camera row is shown, its device beats and reported a
  hall connection within the last 62 s (presence keeps the last one while the device beats, `connectionAtMs` says when
  it was reported; the page reports one only while it sends a camera) - instead of `cameraDeviceIsHere()` (a ready phone
  proves nothing there). A camera the page closes is reported at once: one heartbeat right away with `cameraOff: true`
  (`compete_video_page.js closeTalkingCamera()` / `takeCameraOff()`, `OnlineHeartbeat::$cameraOff`) makes presence forget
  that device's connection (`OnlinePresence::seen(cameraOff:)`), so Bring and Join are refused from that beat on; a page
  that cannot say it (a reload, a crash) is refused once its last report is 62 s old. The phone asks its own question on top: Join only while the talking camera is open there
  (`compete_video_page.js canStand()`), else the prompt's "Your camera isn't set up on this phone." The guest then goes out
  with camera and microphone, and Mute, Leave, Thank you and the tidy are the camera round's (the code is shared). A Thank
  you leaves the Lounge camera they turned on themselves.
- **Spectators**: a simple-timer day is watched like a camera day; the guest's public stage key never asked for video.
- **One's own camera in the Lounge** (every round, camera rounds too): the tiles never list the viewer's own camera
  (`tileSources()`), so with nobody else's on the Lounge said "No cameras in the lounge yet" while theirs went out - as
  if it did not work. Now the camera this page shows the others (`compete_video_page.js ownLoungePicture()`: the
  runtime's `cameraShown`, the talking or the round's track) is a tile of its own, first, labelled "You"
  (`compete.lounge.tile_you`), in Everyone and at a table: the same track, muted, a mirror unless the camera says it
  faces away (a puzzle camera on the back), no spotlight button, never one of the runtime's tiles, let go when it stops;
  the empty line is not said over it.
- Limits: with the Lounge closed a simple-timer person cannot turn a camera on, so nobody of such a round can be brought
  to the Stage then; the control room's console has no camera tiles for such a round, so Bring is in the Lounge
  moderation only.
- Tests: `tests/online-compete-video-harness.mjs` (the plan per screen and wish, the talking camera from tap to
  countdown, its close told at once, a camera arriving after its stop, the hosts' voices sound only, the lobby's "Watch
  the stage here" without the Lounge until the countdown), `tests/online-stage-harness.mjs` (the lobby's offer without
  the partner line),
  `tests/online-lounge-panel-harness.mjs` (the line before the browser's question, a refusal sends nothing, a reload,
  the own tile "You"), `StageGuestHandlersTest` (refused without a camera going out, right after a `cameraOff` beat,
  standing with one), `OnlineHeartbeatTest` (`cameraOff`), the presence tests (a `cameraOff` beat forgets the connection), `ApiVideoTokenControllerTest` (a hall key, no studio), `OnlineParticipantSettingsTest` (`hall` only there),
  `OnlineStageWatchControllerTest`, `OnlineModerationControllerTest`. Existing assertions changed only for the new
  `connectionAtMs` key of `devicesOfPeople()` (`InMemoryOnlinePresenceTest`, `RedisOnlinePresenceTest`,
  `LoungeVenueQueryCountTest`'s stub); the camera rounds' stage, lounge and token tests are unchanged.
- Walked 2026-12-24 with real RealtimeKit (two phones at 390 px, a host and a spectator at 1280 px, the browsers' fake
  camera): waiting with the Stage live = no `video-token`, no meeting, the Stage card says "The hosts are speaking."
  without picture or sound (main: "The stage is empty."; the first walk joined the hall here, changed after review), with
  "Hear the stage" on = in the hall with the host's picture, nothing sent, no camera asked; "Watch the stage here" there =
  one `video-token` on the tap, the host's video and (unmuted) audio subscribed, 0 bytes sent, no `getUserMedia`, the
  meeting left at the countdown with "Hear the stage" off; solving
  without "Hear the stage" = no hall; with it = an audio-only subscription, 0 bytes sent; after Done the Lounge offers
  "Show my camera" (main: "This round has no video, so the lounge is the chat"), its line comes before any `getUserMedia`,
  "Turn on camera" asks once (video only) and sends 480×360, another finisher's Lounge plays it as a tile, their
  Microphone asks for sound only and is heard (hosts: "Open microphones (1 of 12)", "Cameras (1)"); Bring refused for a finisher without a camera, accepted with
  one; on air with camera + microphone in the hall and the spectators' meeting; Mute, Leave, a second Bring + Thank you
  (the Lounge camera stays); the spectator page shows the guest (main: 404 "No live video"); a reload closes the lens,
  and Bring is refused 66 s later while the Lounge still lists the camera; "Turn my camera off" beats at once with
  `cameraOff` (56 ms after the tap) and a Bring 1.8 s later is refused; the own tile "You" shows (mirrored) with the
  empty line hidden; the camera stays through the round's stop (finished → after); "Turn my camera off" ends the track. Not walked: a refused permission (the harness covers it), a
  real iPhone or Android.

### As built: hosts are heard in every round (2026-12-31, branch `online-stage-hall`)

**The fault.** A round with the camera required for the proof photos and "Live video" off had no hall (`hasHall()` false), so
the server answered the host's key 409 `video_unavailable`. The Stage page still showed "Go live", counted the host as on the
stage (`join` was sent without a connection) and said nothing but small words beside the sign: "Not live", however often
they tapped. The puzzlers of such a round had no way to hear a host either.

**The rule.** A camera for photos, or Live video off, says something about the puzzlers' cameras and nothing about the
hosts. Two questions, two methods of `OnlineRound`:

| | `hostsCanBeHeard()` | `hasHall()` (unchanged) |
|---|---|---|
| True | every online round | Live video on, or a simple timer |
| Decides | the hosts' key, the puzzlers' hall key, the phone's `settings.hall`, "Watch the stage" (`OnlineStageWatchGate`) | the Lounge's microphones and cameras, hands, moderation, coming on the stage, "Watch live" on the event page |

`puzzlersOnlyListen()` = the first without the second. Live video off for the whole site (`LiveVideoSettings`) still refuses
everybody. The studio stays `videoEnabled` only.

- **A key that sends nothing.** Such a round's puzzlers get `RealtimeKitKeys::listenerKey()`: the role `viewer`, which has no camera and
  no microphone at RealtimeKit, under a number of its own `l:{random}` - one per person and event day, a second
  `LiveVideoMember` row beside the `p:` one. Two rows because a participant keeps the role it was made with, whatever key is
  asked for later: with one, a person who listened in the first round could not film in the second. `l:` and not `s:`, because
  `s:` people are nobody's and stay when a meeting is cleared. A ban finds both rows; `OnlinePeople` and the advance run read
  `puzzler` rows only, so the number is told to nobody. A `p:` key made earlier the same day, in a round with Live
  video, keeps its rights until it expires; the page sends nothing either way.
- **The phone** (`compete_video_basics.js onlyListens()` = `settings.hall` without `video`, and `camera` is not `none`;
  `compete_video.js listeningPlan()`): the simple timer's rules for the Stage alone. No connection before a tap: "Hear the
  hosts" while solving, "Watch the stage here" on the other screens - after Done too, because no Lounge with a picture brings the
  Stage there. Only the device holding the entry. The plan carries `listen`, and the runtime publishes nothing with it
  (`mayPublish()`), whatever else the plan says. The puzzle camera is never handed over. "Video on" is not said: it would read
  as their camera. The Lounge stays a chat.
- **Two rounds of one day with different settings**, or Live video switched during a round: the phone leaves the hall and
  asks for the other kind of key (`listen` changed).
- **"See each other" stored as on while Live video is off** shows no strip (`stripPlan()` asks `videoOn()`).
- **The hosts' page** asks for the key of the day's round now, not of the first (`StageHostView`, `BroadcastHostView`
  `tokenUrl`): the round's end decides how long the key lasts. The hall is the day's either way.
- **`join` only once the page is in the video** (`online_stage_controller.js` `awaited`, `joinStage()`): the host and the
  server agree. A refusal after the tap closes camera and microphone, says "That did not work. Try again." and brings "Go
  live" back; every tap asks anew (`RoomLink.retryNow()`). A server that cannot be reached is not a refusal: the page keeps
  trying and joins by itself.

**Not built, on purpose:** an own camera in the Lounge and coming on the stage in such a round (docs/TODO.md).

### As built: S - Spectators (2026-12-24, branch `online-stage-watch`)

Jan's decisions (design/stage-and-broadcast.md §6.1, §7, §9): "Allow spectators" is a switch per event, off by default.
On = a public watch-only page of the Stage, its cameras played straight from RealtimeKit next to live results; off = no
public page. No recording, no livestream, no Cloudflare Stream. A spectator's key never reaches the hall.

**The switch is read** (A0 stored it, nothing read it): `OnlineStageSettingsRepository::switchesOf()->spectatorsAllowed`
by the gate below, both publishers' keys, the phones' settings (`OnlineParticipantSettings::of($round, $spectatorsAllowed)`
= `settings.studio`, the link "Watch live" on a compete page - the round's own `studio_enabled` is read no more; the
settings hash folds it in: `OnlineRoundState`, `OnlineAccessLight`, `OnlineRoundSettingsLiveUpdates`) and "Watch live" on
the event and edition pages (`GetEditionRounds` selects `spectators_allowed` in its rounds statement - no statement more,
`OnlineWatchLinkTest`; `RoundsTimelineBuilder` links a round only with video + the switch). A change of it is
`SpectatorsSwitched` (dispatched by `ChangeOnlineStageSettingsHandler` after its commit, `HandledOutsideTransaction`):
every online round's phones hear `online.settings`, every day's pages `online.stage` (an open page reads again and
closes), and off also takes everybody out of each day's public stage meeting (`RemoveFromLiveVideo`, the whole scope).
Each part alone; a failure is a warning, the pages catch up by polling.

**The page** `online_stage_watch` - `/online-souteze/{competitionId}/scena/sledovat`,
`/{en,de,es,fr,ja}/online-competitions/{competitionId}/stage/watch` - `?day=` a hall scope (the event's days as chips,
default the day now or next), `?obs=1` the video alone (no bar, side or curtain; transparent). `no-store`, `noindex`, no
session for a guest. Its reads `…/state`, `…/people` (GET) and `…/token` (POST), all JSON, `no-store`.
- **Who** (`OnlineStageWatchGate::open()`): a public event (a draft, pending or rejected one: its editors only, told so on
  the page), "Allow spectators" on, a media server, a day of the event with a round on live video - otherwise
  `StageWatchDayNotFound`: the page answers 404 with a polite one-thing page (`closed.html.twig`, reason `off` or
  `no_video`, "Go to the event"; under OBS an empty page), the reads 404 `not_found`.
- **State** (`StageWatchState`): `OnlineStageView::forPublic()` (no draft, no ids, `guests` and `quiet` empty) filtered
  by this viewer's people answer - a guest not named to them leaves, a host they blocked keeps the voice as
  `{kind: host, video: null, hidden: true}`; `round` = the round now's name + clock (`RoundStopwatchState`); `results` =
  the live board's official and just-finished rows, ≤ 10, names only (a row with somebody not named is left out, places
  kept); `serverNowMs`. Signed out = one shared answer for 2 s, forgotten with the stage's and the board's generations
  (200 spectators after a signal = one build); signed in = built for the viewer.
- **People** (`OnlinePeople::forStageWatch()`, the one method S added there): the guests standing (keyed by their video
  id, never a participant id) and the hosts, blocks **either way** left out, and **a public page reveals nobody**: a
  private player has the organiser's name and no picture for everybody, her friends too (`revealed` emptied; hosts named
  only to themselves).
- **Key** (`OnlineStageWatchTokenController`): `LiveVideoKeys::stageWatcher()` = a hidden `viewer` of
  `stage:{event}:{day}` hearing everybody, `s:` + random, called `Guest`. Limits: `online_watch_ip` per address (429 +
  Retry-After), `ONLINE_WATCH_MAX_SPECTATORS` per meeting (default 200, RealtimeKit's own count through
  `StudioSpectators::admitToStage()` - the studio's window and lock under the meeting's key) → 409 `stage_full`,
  `video_unreachable` 503.
- **Script** `online_stage_watch_controller.js` (lazy, entry `online_watch`): no video before the page is open and shown;
  `stage_layout.js` decides what is drawn (grid, or the main picture with the others small), `people.js` names it and
  subscribes nobody it does not know (fail closed); results by `stage_results.js`; Mercure `online.stage` / `online.board`
  + a 15 s poll, reads spread over 2 s; hidden 60 s = leaves the meeting, shown again = reads and joins; sound needs a tap
  ("Sound on"), Mute after. Curtain states: connecting, empty, full, lost, unreachable, reconnecting, closed (a 404 of
  the state closes the page at once). Texts `online_stage_watch.*` in 6 locales (cs/de ty/du).

**Who publishes there** (`assets/online/stage_public_room.js`, A0's empty seam filled): a host on the Stage page (key
`POST /online-stage/{competitionId}/public-key` `{day}`, `OnlineStagePublicKeyController`, the stage tab's own rights:
422 `unknown_day`, 409 `spectators_off`) and a guest standing on the stage (`POST /api/compete/{token}/stage/public-key`,
`ApiStagePublicKeyController`: 409 `spectators_off` / `not_standing`, 403 `video_banned`; `stage_panel.js` tells
`standingOnStage()` from the stage answer). `joinPublicRoom()` never throws: it mirrors the hall session's own
publications (`publish` / `unpublish` / `replaceTrack`, mute and unmute) into a second session limited to 1280×720 for a
host, 640×360 for a guest (the spike: a 720p copy), subscribes to nobody there, and after a refusal or a lost meeting
asks again every 30 s. Same ids as in the hall (`h:` / `p:`), so the stage answer's refs match.

**Standing ends = out of the meeting, by the server** (review of #1405: a guest who began solving kept mirroring their
puzzle camera there, where a spectator's key may subscribe to it directly). The page: `stage_panel.js` says
`standingOnStage(false)` when it unmounts (their round's countdown and start are no screens of it), and a hidden page
(`pagehide`) leaves the meeting at once, hosts' too (back from the back/forward cache = asked again). The server, never
relying on a page: **`StageMeetingRemoval::tidy($round)`** - a reconcile, not "remove X", since standing is derived
(`StageGuests`: the joined invitation, their page, the round's clock - never the voice): every participant member of the day's stage meeting whom
StageGuests does not show now is deleted there (`RemoveFromLiveVideo` with the stage scope - the hall keeps them; a stale
second Thank you never takes out somebody standing again). Called after the commit by a host's Thank you
(`StageGuestActs::thank()`: also the lounge's moderation lists and `RemovedGuestsLeave`), the guest's Leave
(`ApiStageAnswerController`) and every clock change of a lounge day's round (`RoundStopwatchLiveUpdates`, the website's
and API v1's; `clockMoved()`): a start further ahead than `LoungeAccess::SOLVING_BEFORE_START_MS` plans
`TidyStageMeeting` (`async`, delayed to a second after that moment - no request marks it); a host's mute
(`OnlineModerationActController`) and a control-room mute (`OnlineLiveVideoVoiceController`), both ending the stage
invitation first (`RemovedGuestsLeave`, `stageOnly`); a Done taken back thanks them (`LoungeSolvingAgain`). "Mute
everyone" and closing the lounge tidy and leave the guests in; the guest's own microphone off or "Raise hand" keeps them
standing, muted (as built "A - Stage": self-mute), so `ApiLoungeVoiceController` does not tidy. A ban or a take-out and "Allow spectators" off
delete already. A delete RealtimeKit refused is tried again (`RetryLiveVideoRemovalHandler` asks
`StageMeetingRemoval::staysOut()`: a guest not standing, anybody - hosts too - while spectators are off). The key is
refused to anybody StageGuests does not show at that moment (`not_standing`: solving, thanked, never asked), and asked
again once its participant was made, with the day's rounds and lounge read again from the database
(`LiveVideoKeys::stageGuest()` → `tidy(asItIsNow: true)` → `NotStandingOnStage`, deleted again - a Thank you or a countdown
while the key was made). A1's guest lifecycle calls `tidy()` wherever it ends a standing too. `StageMeetingRemovalTest`;
harness cases for the unmount at the countdown and `pagehide`.

**The studio's old addresses**: `online_watch` (`/online-rounds/{roundId}/watch`) → 302 to the round day's stage page
(`?obs=1` kept) while spectators are allowed, 404 while not; `online_watch_token` → 404 `watch_moved` always (an old page
open stops asking); `…/watch/people` and `…/watch/puzzle` stay (the control room's puzzle card reads the latter). The
old template and script stay until the cleanup (docs/TODO.md).

**Known limits**: two paired devices of one guest would both try the same `p:` id there (the second replaces the first); no "N watching"
count yet; the compete page's "Watch live" still goes through the 302.

**Tests**: `OnlineStageWatchControllerTest` (page, closed, draft, key + cap, old addresses, both publishers' keys),
`OnlineWatchControllerTest` / `OnlineWatchTokenControllerTest` (the moved addresses, the cap's env and the address
limit), `OnlineWatchLinkTest`, `SpectatorsSwitchedHandlerTest`, `StageWatchScene` in the Blocklist (host, guest either
way, results), PrivateProfile (guest + result, also for her friend), Draft and HtmlEscaping canaries, the stage-slide
secret in `SecretPuzzleRoutesTest`, harness `tests/online-stage-watch-harness.mjs` (`OnlineStageWatchScriptTest`).

**Walked** (2026-12-24, real RealtimeKit on the local stack, headless Chrome with fake camera and microphone): the page
closed while the switch was off; the host turned "Allow spectators" on in the Online timing card and joined the Stage;
two spectators (390 px and 1280 px, not signed in) played the host's camera and voice from the public stage meeting; a
puzzler finished, was asked to the stage from the moderation page and joined - both spectators played host and guest
side by side, the stage meeting holding exactly those two; the switch turned off closed both pages within 7 s ("The
stage is closed"), emptied the stage meeting (the hall kept host and guest, the host stayed on air) and a new visit
answered 404. Mercure was not reachable from the walk's browsers, so that close came from the removal from the meeting
and the state's 404, not from the push (its topics are the public stopwatch topics). Found on the way and fixed: the
page's texts were escaped twice (no script ran; the page test now decodes every value), and the closed page kept a
ticking clock and the last results (`close()` stops reading and hides them). Note for walks: a walk server shares the dev Redis with other worktrees' walks of the same fixture event -
give it its own Redis databases (`-e REDIS_CACHE_DSN=…/13 -e REDIS_STATE_DSN=…/13`).

### As built: B - Broadcast

Design of record: `stage-and-broadcast.md` §4.2 (handoff notes). Built in three PRs; this section grows with each.

**B1 - the director page (2026-12-24).**
- **Page** `online_broadcast` (`/en/online-competitions/{id}/broadcast`, cs `/online-souteze/{id}/vysilani`, `?day=`,
  `?round=` = that round's day) - the event's hosts only (`COMPETITION_EDIT` + `ONLINE_ROUNDS_MANAGE`), `no-store`,
  `noindex`, `Referrer-Policy: strict-origin-when-cross-origin`; quiet for announcement modals, no pull-to-refresh in the
  apps, the old flash box (`OLD_LOOK_ROUTES`). Tabs "Stage" | "Broadcast". The way in: "Open the Broadcast" on the
  Online timing card's Broadcast row while the switch is on (`_stage_card.html.twig`) and, since B2, the Stage's own second tab (shown while the switch is on). **While the event's "Broadcast" switch is off
  the page is one notice** linking the switch (`online_links#online-stage-card`) and every act is refused 409
  `broadcast_off`. The studio page `online_studio` stays as it is in B1: it is still the hosts' only way into the public
  "Watch live" meeting until S replaces it; since B2 it is a 302 to this page while the switch is on, else to the Stage.
- **State** `online_broadcast_state` = `BroadcastHostView`: the broadcast row's preview (`OnlineStageView::preview(…,
  Broadcast)`), its own `version`, the chosen `scene`, `live`, the day's slide deck (the Stage's one deck, read-only here:
  added and ordered on the Stage tab), `overlays`, `clock` (the round now, `ofOnlineRound()`), `results` (Results / Live
  scenes and the results strip), `wall` (Live: `LoungeWall::forHosts()` - the program's own is `forProgram()`, B2),
  `suggested`, `screenTaken`, `me.sharing`, and the **line-up**: the Stage's hosts on air and standing guests, each with
  `hidden`.
- **Acts** `online_broadcast_act`: the Broadcast's StageActs through `SetOnlineStage` with `kind: broadcast` and the
  broadcast row's number (`scene`, `go_live`, `off_air`, `slide`, `next`, `back`, `slide_off`, `share` + `replace`,
  `stop_share`, `seat_on` / `seat_off`; `join` / `leave` are the Stage's = 422); `overlay` + `name` + `on` and `hide` /
  `show` + `kind` (`host` | `participant`) + `id` → `ChangeBroadcastShow` (no number: one switch each, merged; StageLock;
  it moves the row's `version` too, so a page sends the number of its last answer). After any act only the hosts' topic
  hears `stage.signal` (`StageSignal::broadcastChanged()`): the phones' answer is the Stage's, never `online.stage` to the
  whole event for a director's click.
- **Who is on the Broadcast** (`OnlineStageView::compute()`, broadcast branch): the Stage row's hosts on air and its
  guests, minus whom the director hid (`BroadcastOverlays`, stored in the broadcast row's `overlays.hidden`; the fallback
  camera never brings a hidden host back); the broadcast row's own `on_air` holds commentator seats only (B3). **The
  hidden ids never leave the server**: a page gets `BroadcastOverlays::answer()` = the five overlays (`name` and `logo` on
  by default, `clock`, `results`, `soon` off) - `BroadcastOverlaysTest`, `OnlineBroadcastEndpointsTest`.
- **The page** (`online_broadcast_controller.js`): joins the hall with the host's key (`online_video_token`), receives only
  what the preview shows, muted; the picture = `broadcast_program.js` `ProgramPicture` (the pure `stage_layout.js`, a
  `seat` placed like a host's camera by `programStage()`, the Live scene's grid through `stage_scenes_host.js`), the
  overlays = `broadcast_overlays.js` `OverlayLayer` (HTML over the picture; filled only when its words change - the clock
  ticks every second on the server's time and counts on through the extra time with "Extra time" beside it -
  `inExtraTime()`; the suggested scene stays Live until the extra time is over, `RoundClock::ofOnlineRound()`). Scenes, suggested scene, Go live / Off air: `stage_scenes_host.js` +
  `online_stage/_scenes.html.twig` (`controller` variable). The page publishes nothing but a screen the director shares:
  the picker, a beat to the Stage's act with its own device id (`msp:broadcast:device`, StagePresence `screen`), then the
  Broadcast's `share`; Stop or the page going = `left` for that device only. Pure parts:
  `tests/online-broadcast-harness.mjs`.

**B2 - the program page for OBS, "Watch the broadcast", the consent line (2026-12-24).**
- **The link**: "Make the link" on the director page's "Program for OBS" card (`online_broadcast_program_link`, POST,
  the event's hosts, StageHostApi write) = `RegenerateProgramToken` with a new `BroadcastLinkToken` (43 characters
  base64url; only its hash is stored). The answer carries `programUrl` once (`no-store`, `?lang=` the director's
  language) - the director state only says `hasLink`. A new link or "Broadcast" off (`OnlineStageSettingsController`)
  kills the old one at once: its pages 404 and its participant is deleted from every day's hall
  (`ProgramKeys::removeOf()` → `RemoveFromLiveVideo` with the day's scope, never `everybody`).
- **The page** `online_program` (`/program/{token}`, locale-free, `?lang=`, `?day=`) - stateless firewall, no session,
  no cookie, no analytics, `private, no-store`, `noindex`, `Referrer-Policy: same-origin`; 1920 × 1080, transparent,
  nothing but the picture and the overlays (`online_program.js` → `assets/online/program_page.js`, the director's
  `ProgramPicture` + `OverlayLayer`; never an operator text). A 404 anywhere (a new link, Broadcast off, a draft) =
  the page leaves the hall and goes blank (`data-gone`). Rate limit `online_program` 180/min per link (`ProgramApi`).
- **Its reads**: `/state` (`ProgramState`) = `forPublic(…, Broadcast)` + `voices` + overlays + clock + results (top 10,
  ids only) + `wall`; `/people` = `OnlinePeople::forProgram()` - only whom the answer may show, public forms (a private
  player under the event's name, no card, no following); `/key` (POST) = `LiveVideoKeys::program()`: a hidden viewer in
  the hall, one participant per link (`s:` + 16 hex of the link's hash, recorded as a member so it can be deleted),
  hearing exactly `voices`, valid until the day's last round + 1 h, at most 6 h. **Its signal**: the hosts' topic
  (`stage.signal`, `broadcastChanged()` now forgets the shared answer first) and the day's stopwatch topics; any message
  = one read (debounced, jittered), else a poll every 10 s; each read with `?page=` beats "Program pages open: N" on
  the director's card (`ProgramKeys::connected()`, 25 s).
- **Who is heard** (`OnlineStageView` broadcast `voices`): while on air only - the Stage's hosts on air and its guests
  standing, each not hidden from the Broadcast, and the seats on air; exact ids, never `*` (`<audio autoplay>` per
  voice, each asked for with `setSubscribed(true)` - the page receives only what it asks for; OBS needs "Control audio
  via OBS"). **Off air the program shows one calm frame** (coordinator 12-24): `ProgramState` sends no stage, voices,
  results or wall, only `offAir {name, logo}`; `OverlayLayer` (`offAirFrame()`) draws "Starting soon" while that overlay
  is on, else the event's logo, the event's name under both - never the slide, Results or a camera the director left on.
  The director's preview keeps showing the chosen scene (it passes no `offAir`); `/people` names nobody off air. Harness
  scenario "the program off air", `OnlineProgramEndpointsTest::testOffAirTheProgramShowsOnlyTheNeutralFrame`. A slide on
  the program has an empty alt and stays hidden until its picture loaded (`pendingUntilLoaded()`, `onAir`): a failing or
  loading slide leaves the calm background, never a broken icon or its words. The name
  pill's tile rule is a class there (`is-named`), not `:has()`.
- **The Live wall on the program** = `LoungeWall::forProgram()` with `GetBroadcastWallConsents`: only a participant of
  the round whose `consent.given` carries `broadcast: true` and was both received and stamped on the phone after the
  switch went on (`broadcastEnabledAt`), and nobody the camera films withdrew their media consent or has a live video
  ban (a take-out is one) - in a pair/team round every member of the entry's team in that round, not only the one whose
  phone agreed (`GetBroadcastWallConsentsTest`). The director's preview keeps `forHosts()` and the card says "Puzzle cameras the program may show: N of M".
- **The consent line** (`compete/_consent_text.html.twig` `consent_video_broadcast`, the welcome's summary
  `consent_summary_broadcast`): shown while the event's Broadcast is on (`broadcast_line`, fixed at the page's load -
  `data-compete-broadcast-line-value`). The phone stores with the agreement whether its card carried the line
  (`saveConsent(…, broadcast)` / `loadConsentBroadcast()`; a pair/team round: `progress.teamConsentBroadcast`) and
  `consent.given` says `{broadcast: true}` only then (`consentData()`, compete_flow.js): an agreement from before the
  line, carried into a later round, never puts anybody on the wall. **Not asked again** (Jan, 12-24): whoever agreed on
  a card without the line competes on as before and simply stays off the wall; only agreements on cards shown after the
  switch, carrying the line, count (a new pair/team round or a new device shows a new card). The server stores the data
  as sent and counts only `broadcast: true` later than the switch. Harness scenario "the broadcast line".
- **"Watch the broadcast"** `online_broadcast_watch` (`/en/online-competitions/{id}/broadcast/watch`, cs
  `…/vysilani/sledovat`, `?day=`): the organiser's own YouTube stream beside our live results (under them on a phone),
  in the stage watch's dark frame (`online_watch` entry, `_online-broadcast-watch.scss`). **It exists only while the
  Broadcast is on and has a YouTube link** (`BroadcastWatchGate`: visibility as the stage watch - a draft for its
  editors only, `DraftNotVisible` - then `broadcastEnabled` + `YoutubeVideoId`; "Allow spectators" decides nothing
  here); else the closed page with 404. **Performance first**: the first answer is YouTube's still
  (`i.ytimg.com/vi/<id>/hqdefault.jpg`, preconnected), a Play button, the round's clock and the results in HTML - no
  iframe, no YouTube script before a tap; then `youtube-nocookie.com/embed/<id>?autoplay=1&playsinline=1&rel=0`
  (`online_broadcast_watch_controller.js`; `sandbox="allow-scripts allow-same-origin allow-presentation"`,
  `referrerpolicy="strict-origin-when-cross-origin"`). The results fold says "ahead of the video" (YouTube runs 10-30 s behind).
  `no-store`, `noindex`, `Referrer-Policy: strict-origin-when-cross-origin`. State `online_broadcast_watch_state`
  (`BroadcastWatchState`: `video`, `round {name, clock}`, `results` = `StageWatchState::results()` with
  `OnlinePeople::forStageWatch()` names - blocks either way, a private player under the organiser's name; signed out
  one shared answer per day + video, 2 s, the board's generation; limiter `online_watch_people_ip`), read on the day's
  stopwatch topics, every 15 s and when shown again; a 404 = the page says the broadcast ended and drops the player.
  **No site-wide CSP exists** (only the embeds' own), so design §6.4's `frame-src` step has nothing to extend. The
  gate follows §6.4 (Broadcast on + link; Jan's "only as long as there is broadcast to an external source", design §4.4
  fixed to match 12-24). **The event page** (`_round.html.twig`, `_round_results_inline.html.twig`) links it per round
  as "Watch the broadcast" (`data-round-watch-broadcast`, its day's `?day=`) next to "Watch live" when both exist: a
  public page, a round with online timing, until a while after it (`RoundsTimelineBuilder::stillWatchable()`), riding
  on GetEditionRounds' rounds statement (`broadcast_youtube_url`, `OnlineWatchLinkTest`, the draft canary).
- **The director's YouTube card** (aside, after "Program for OBS"): `online_broadcast_youtube` POST `{url}` (`""` =
  remove) → `ChangeBroadcastYoutubeLink` (StageLock; 409 `broadcast_off`; 422 `not_youtube`) - any YouTube shape
  (watch, youtu.be, live, embed, shorts) is kept as one plain watch link (`OnlineStageSettings::youtubeStream()`, the
  link stays when Broadcast goes off); the answer and the director state's `youtube {url, watchUrl, embeddable}`. The card says to
  allow embedding in the stream's YouTube settings (`online_broadcast.youtube.embedding`).
- **The link checked with YouTube's oEmbed (2026-12-26)**: before dispatching, `OnlineBroadcastYoutubeController` asks
  `YoutubeOembed` (`GET https://www.youtube.com/oembed?url=<plain watch link>&format=json`, own client
  `youtube_oembed.http_client`, no redirects, 3 s timeout + max duration; only the watch link built from the id leaves
  us, only the status is read) - in the controller, so no StageLock or transaction waits for YouTube; the verdict rides
  on `ChangeBroadcastYoutubeLink::$embeddable` into `online_stage_settings.youtube_embeddable` (nullable). What YouTube
  really answered on 2026-12-25 (`YoutubeEmbedCheck`): **200** a playable video (one scheduled, not yet started public
  stream too) → `true`; **401** "Unauthorized" = "Allow embedding" off → kept, `false`, the answer's `check:
  embedding_off`; **403** "Forbidden" = a private video → kept without a verdict, `check: private` (a stream may stay
  private until the show); **400** "Bad Request" or **404** "Not Found" = unknown ids (both seen) → kept
  without a verdict, `check: not_found` ("YouTube doesn't know this video yet - check the link"): never refused, a
  director setting up minutes before a show is never blocked by an answer we cannot be sure of (a stream created
  seconds ago, a brief 404, a regional quirk - coordinator 12-26); anything else (timeout, 429, 5xx) → kept without a verdict, `check: unchecked`,
  logged at info, never a refusal. The same link saved again without a verdict keeps the stored one
  (`OnlineStageSettings::youtubeStream()`): YouTube unreachable says nothing new, and a link out always works. The card
  while `embeddable` is false: a waiting notice with the steps (YouTube Studio → Content → the stream's Details →
  "Show more" → tick "Allow embedding" → Save) and "Check again" (= the same link posted again); the status line says
  the page links out; private / not known / unchecked are said by that save's status line only, and the page keeps its player. **"Watch the broadcast" with
  `embeddable` false** (`BroadcastWatchDay::$embeddable`, state `embeddable`, shared answer keyed with it, prefix
  `v2`): the still stays, the Play button is hidden and a link out over it ("Watch on YouTube", `target=_blank`,
  `rel=noopener noreferrer`, `youtube.com/watch?v=<id>`) - the player is never built; a page not playing follows a
  change of `embeddable` in the state at once. Tests: `YoutubeOembedTest` (`MockHttpClient`), `OnlineBroadcastWatchTest`
  (`YoutubeOembedHttpMock`: every video 200 unless a test says otherwise). Not measured: a live stream (not a video)
  with embedding off, an unlisted video, and what YouTube answers the production server's address (403 was measured
  from a home connection only). The Studio labels of the steps follow YouTube Help's "Embed videos" article in each
  locale (2026-12-26). The director page without live video now draws its aside too (the screen
  share targets are absent there).
- **The ways in**: the Stage's second tab "Broadcast" (only while the switch is on, `online_stage/page.html.twig`);
  `online_studio` → 302 to `online_broadcast` while it is on, else `online_stage`; the old `online_watch` → the stage
  watch while spectators are allowed (`?obs=1` kept), else "Watch the broadcast" when it exists (never for `?obs=1`),
  else 404.
- **Privacy policy** (`LEGAL_TEXTS_V2`, `UPDATED_ON` 2026-12-24): the online section's YouTube bullet (the stream is the
  organiser's, the camera only after the line, the player only after a tap, the still from YouTube's image server) and
  its closing sentence (only the organiser's broadcast can reach YouTube).
- Tests: `OnlineProgramEndpointsTest`, `OnlineBroadcastWatchTest`, `YoutubeVideoIdTest`, `DraftCanaryTest`,
  `PrivateProfileCanaryTest`, `BlocklistCanaryTest`, `HtmlEscapingCanaryTest` (`BroadcastWatchScene`),
  `OnlineTokenRedactorTest` (`/program/<token>` in every shape), `RealtimeKitRequestsCarryNothingOfOursTest`.

**B3 - commentator seats (2026-12-24).**
- **The director's "Commentators" card** (`online_broadcast/_seats.html.twig`, `BroadcastHostView` `seats`: `list`
  {id, label, kind host/link, onAir, video, mine}, `hosts` = `OnlinePeopleDirectory` hosts without a seat that day,
  `max`, `mySeatUrl`): "Add a host" or "Make a link" (`online_broadcast_seat_add`: `AddBroadcastSeat` under `StageLock`
  - refused `broadcast_off`, `seats_full` (`MAX_SEATS_A_DAY` 4), `already_seated` (one per host a day), `not_a_host`
  (not in `live_video_host`), `seat_label_missing`); a link seat's address only in that answer (`seatUrl`, `no-store`,
  `BroadcastLinkToken`, its hash stored). A host's label defaults to their public name - **a private profile's never**:
  the director types one. "Put on air" / "Take off air" = the act `seat_on` / `seat_off` (the broadcast row's `on_air`),
  "Remove" = `online_broadcast_seat_remove` (`RemoveBroadcastSeat`: `removedAt`, out of `on_air`; then
  `BroadcastSeatKeys::removeFromHall()` deletes its `k:` participant). "Broadcast" off **revokes every link seat** (removed,
  as the program link: the director makes new links once it is on again) and takes the hosts' seats off the air
  (`ChangeOnlineStageSettingsHandler` - on again, nobody is on air by an old choice); every seat's participant leaves the
  halls (`removeAllOf()`). A delete RealtimeKit refused is tried again (`RetryLiveVideoRemovalHandler`: a `k:` member
  whose seat is removed, or with "Broadcast" off, is still out). The key asks again once its participant exists
  (`isOpenNow()`): removed or off meanwhile = deleted there, `CommentatorSeatClosed`, 404.
- **The seat's page**, two doors (`BroadcastSeatAccess`, same 404 for every refusal): `online_broadcast_seat`
  `/broadcast-seat/{token}` (+ `/state`, `/people`, `/key`; stateless like the program, `ProgramApi` rate limit,
  `OnlineTokenRedactor`, `?lang=`) and a host's own `online_broadcast_host_seat` `…/broadcast/seat` (signed in,
  `ONLINE_ROUNDS_MANAGE`, CSRF on the key). Standalone (`online_broadcast_seat/page.html.twig`, entry `online_program`
  → `seat_page.js` over `ProgramPage`): the program as OBS shows it + "Join the broadcast", Mute, Camera, Leave.
  **State** = `ProgramState::of()` (the public answer, never `forHosts()`) + `me` {video, label, host, onAir}, its own
  id left out of `voices`; **key** = `LiveVideoKeys::commentator()` (hall, `k:`). **Nothing leaves the seat while it is
  off air** (`me.onAir` = on air and the broadcast live): the microphone muted, the camera held - not even published
  (`HostPublisher.hold()`, the own preview keeps it); off air the seat sees the calm frame and hears nobody, like the
  program. Removed or off: camera and microphone stop, "This commentator seat is closed".
- **The program's tiles** (`online_program.scss`): the cameras beside the main picture - seats on air, a second host - are a
  row of real tiles under it, 384×216 in the 1920 stream (192×108 in the 960×540 layout), each with its whole name
  (wrapped, never "…"); the speaker's name and the results stand above the row (`has-tiles`, `ProgramPicture.markTiles()`),
  never over a tile. The frame is measured border-box like the site's pages. **The seat's page shows the program's own
  960×540 picture scaled to its box** (`scaleToBox()`, `--online-seat-scale`), the program's font faces
  (`online_program/_font_faces.html.twig`) and the browser's 100 % root size (`online-seat-root`): the same composition as
  the stream at every width.
- **Commentators alone** (nobody of the Stage on air): the Host scene shows the seats (the first one speaks) instead of
  the break it falls back to without a host (`OnlineStageView`, Broadcast only). A seat on air that has not joined is an
  empty tile with its name - the director takes it off air. The seat's page draws its own camera from the track itself
  (`ProgramPicture` `ownTrack`; the room never sends a page its own).
- **Names**: `ProgramState` `seats` [{video, name}] of the seats on air; `seat_names.js` `withSeatNames()` lets the
  program, the seat and the director name a `k:` tile by its label (text only). A seat never reaches the Stage
  (`StageActPolicy`; `OnlineBroadcastSeatEndpointsTest`).
- Tests: `OnlineBroadcastSeatEndpointsTest`, `DraftCanaryTest`, `PrivateProfileCanaryTest` (a private host's seat),
  `OnlineTokenRedactorTest`, harness scenarios (seat names, the seat's microphone).

## 4. Part F - lounge, chat, tables, moderation

### Who gets in

Everybody whose run is over: own standing Done, time-up, or the round ended; people of the event who are not in the
running round; hosts. Somebody **still solving cannot get in or write there**, the server refuses (`still_solving`). An
undo takes the person back to the round: microphone closed, table left. It opens with the first round's real start - for
whom, the event chooses ("As built: when it opens") - and closes 2 hours after the last round (the host can close it
sooner or keep it, at the latest when the venue's window ends).

### The puzzler's lounge

A panel of the compete page, after the mockups. On top the clock ("Round running 1:24:10"), so everybody knows who is
still solving.

- **Lounge**: "Speaker" (the stage or who talks), "Everyone" (finishers), "Puzzle wall" (those still solving; this is how
  one watches the rest). Pages of 16 tiles on a computer, 4 on a phone, "Next". Only the shown page is loaded
  (venue.md §2). On a tile: name, flag, time, the small puzzle picture when the person films it.
- **Results**: the board and "My result" (the window after Done).
- **Tables**, **Chat**, **People** (search by name, where they are, card on tap).
- Bottom bar: Microphone, Camera, Raise hand, Applaud, Leave. Applause = a small animation, counted, at most one signal
  per 2 s for everybody; no sound.

A person comes in with **camera as it was and microphone off**. Their puzzle camera goes on showing the finished puzzle
until they turn it or switch it off; the page says so in one line the first time.

### Who may be heard

The rule is venue.md's: freely until 12 microphones are open, then raise a hand.

- "Microphone" asks the server (`AskToSpeak`). Under a lock per event day it counts open voices: fewer than 12 and hands
  not forced → the voice is open; else the hand is raised and the page shows "You are 3rd in line". The page says
  "8 of 12 microphones open" only from 8 open on (`VOICES_COUNTED_FROM`, 2026-12-21), and the button is outlined with a
  mic-off icon while off (solid while on) - the solid red one read as "danger".
- The voice is open only when the server says so. A page that unmutes without it is heard by nobody, because nobody
  subscribes to it. The button shows the truth: "Waiting for the host".
- Turning the microphone off frees the place. A page gone for a minute (heartbeat) frees it too. The first hand in line is
  **not** let in by itself - hosts do that, or the person taps again when a place is free ("You can speak now").
- Hosts are not counted. "Mute everyone" empties the list and turns hands on.
- Pages learn of it by the `online.venue` signal; that is the push of voices missing in part V. Measured: the sound stops
  at once in every page (muted there), the data after 14 s.

### Chat

- The lounge's chat for the event day, one chat per table, and "From the host" on top (the hosts' messages of part D).
  Text only, 500 characters, no pictures, links are plain text. One message per 2 s per person; **slow** = one per
  30 s; **closed** = hosts only.
- Signed-in people chat with their player name, guests with the name of their entry. Names by `people`; messages of
  somebody the reader blocked are missing. A blocked person is never told.
- Own message: delete within the event. Somebody else's: **Report** and **Hide this person** (on this device, for this
  event; for signed-in people "Block" is the real one and is offered beside it).
- The chat is in our database and pruned after 30 days. RealtimeKit's chat stays off.
- Somebody new in the lounge reads what was said since it opened, the newest 100 first.

### Tables

A table is its own meeting of at most 8 people, so a page leaves the hall and joins the table (2-3 s; the page says
"Moving to Table 2"). At a table everybody hears everybody (`LiveVideoVoices::of()` answers `*` for a table, as for
a studio); no hands.

- "Open a table": a name (40 characters), open or "Knock first". At most 25 open tables. It closes 2 minutes after the
  last person left.
- Join when there is a seat; knock = the people at the table see "Anna would like to join" and any of them answers; no
  answer in 60 s = no.
- Hosts visit any table, and **the table sees it at once** ("A moderator is here"). No silent listening.
- Hosts' messages and the stage's results still arrive (they are ours); the stage's sound does not. "Call tables back"
  closes all of them with a 30 s countdown; a new round does the same 5 minutes before its start.

### Moderation

Hosts: `online_moderation`, `/en/online-competitions/{competitionId}/moderation`, works on a phone (one column, the most
urgent first). Blocks, each with its count:

1. **Messages to the hosts** (part D) with "Use this time" and Reply (a message to that person only).
2. **Raised hands**: Let speak, Lower.
3. **Tapped Done, waiting**: only what waits for a host, with the photo → the review.
4. **Reports**: Delete, Keep, Remove the person.
5. Switches: Mute everyone, Hands only, Slow chat, Close chat, Call tables back, Close the lounge.
6. **People**: where, microphone, camera; Mute, Ask to the stage, **Remove** → "Only take out" (may come back) /
   "Take out for the rest of the event" (`LiveVideoBan` without an end: the whole event, all its days; no cron deletes it, venue.md §7). A ban is by person: all rows and devices of the same player,
   and chat and tables with it. It never touches the round: their clock, Done and result go on.
7. Tables with Visit. 8. **What happened**: who did what when.

The existing endpoints `online_live_video_voice` and `online_live_video_ban` do the voice and the ban; they are called
from here and from a tile's menu. Their known gaps (other rows of the same player, a guest leaving) are closed here.

**Reports and the app stores.** The stores want for content of others: a way to report, to block, and somebody who acts.
During the event the hosts are first. A report of a signed-in person **also** becomes a `content_report` (new type
`online_message` / `online_person`, with a copy of the text), so MySpeedPuzzling's admins see it as any other; a guest's
report goes to the hosts and, when nobody answered within a day, to the same list.

### Video down

Chat, tables' chats, results, messages, hands (shown, without use) work. Cameras and microphone show "Video can't be
reached" + Try again; a table without video is a chat.

### Privacy

The lounge asks nothing new: the get-ready page already says others may see the camera. Microphone and camera are
off-able at any time. Nothing is recorded, and the lounge says so once. Private players are masked by `people`. The
customary sentence in the consent text is part of the privacy branch.

### Platforms

Computer: tiles + side panel (Chat, Tables, People). Phone and apps: tabs Lounge / Results / Tables / Chat, host tile and
2 × 2. iPhone: sound needs a tap ("Join the talk" is it); in the background iOS stops the camera, the page shows "Paused"
and takes it again. Android: Back closes the sheet, then asks "Leave the lounge?". Pull to refresh is off on this page
already. The keyboard of the chat follows the rule of the sheets above the keyboard.

### Data, messages, files

- `online_message` (part D), `online_message_report`, `online_raised_hand`, `online_table` (+ scope `table:{id}` in
  `LiveVideoScope`), `online_table_seat` (sitting / knocking), `online_lounge` (per event day: chat open / slow / closed,
  hands forced, closed at), `online_moderation_action` (log, 30 days).
- `AskToSpeak`, `StopSpeaking`, `OpenOnlineTable`, `JoinOnlineTable`, `AnswerTableKnock`, `LeaveOnlineTable`,
  `CallTablesBack`, `ChangeOnlineLounge`, `ReportOnlineMessage`, `AnswerOnlineMessageReport`, `DeleteOnlineMessage`,
  `TakePersonOutOfVenue`.
- Branch `venue-lounge` in three pull requests that can go live one by one: **F1** voices + chat + moderation, **F2**
  cameras (Everyone, Puzzle wall, stage tile), **F3** tables. Owns `assets/online/lounge_*.js`,
  `assets/controllers/online_moderation_controller.js`, `src/Services/Lounge/`, `templates/compete/lounge/`.

### Tests

12 voices at once from 20 parallel requests; a solver refused everywhere; undo; ban with two rows of one player; hands in
order; blocked and private in chat, people, tables (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`,
`HtmlEscapingCanaryTest` for names, table names and messages); prune; the report's copy. Load: §2.5's run includes 150
pages with the chat open.

**Built last:** tables (F3), applause, "Knock first", the log's page. **Never:** voices with the limit, chat, report, take
out.

### As built: when it opens (2026-12-29, branch `online-lounge-opens`)

"The lounge opens" on the card "Stage and spectators" of the Online timing page (`_lounge_opens_row.html.twig`,
`OnlineLoungeOpensController` → `ChangeLoungeOpens` under the event's `StageLock`), one choice per event
(`Value\LoungeOpens`, `competition.online_lounge_opens`; migration `Version20261228194003`, generated):

| Choice | Who gets in |
|---|---|
| `finished` "For whoever has finished" | whoever is done in a round of the day that has started; the others are answered `closed`, so their page shows no lounge yet |
| `first_start` "When the first round starts" | everybody of the event who is not solving - the rule from before the choice |
| `nobody` "No lounge" | nobody; the Stage has its hours all the same |

- **Nothing chosen (null) = `first_start`**: events from before keep their rule. An event whose online timing is turned on
  for the first time gets `finished` (`OnlineRoundSetUp::presetEvent()`: the round's switch, "for all rounds", the set-up
  of an evening). A duplicate takes the choice along. The same moment turns "Screen share on the stage" on for a new event
  (only a host can share); an event with an online round, or with a row of `online_stage_settings`, keeps what it has.
- **A round starts by its clock, never by its plan** - for every choice: a late start keeps the lounge closed past the
  planned time, "Start in 10 minutes" opens it at GO, a Reset closes it again (`LoungeDay::isOpenAt()` /
  `hasStartedAt()`; `LoungeAccess::nextChangeAt()` tells the open pages the moment). `LoungeDay::isUnderWayAt()` = the
  day's hours by the plan, for what does not depend on the lounge (`StageGuests::isWithinWindow()`).
- **Done** (`LoungeAccess::notFinishedAmong()`) = a row on the board of a running round, or the round is over for
  everybody with its extra time (whatever they reported; a round without a limit: when a host stops it), or solved in
  advance once that round has started. One done round is enough, so it stays theirs between two rounds; a minute before
  their next start they count as solving, as ever. Somebody in no round of the day never finishes one. A Done taken back
  closes it again.
- **Changed during the evening** the handler closes the microphones of whom the new choice leaves out - not those of
  guests on the Stage (`StageGuestsStanding`); cameras and seats at tables go by the rule of reading. "Close the lounge"
  in the moderation stays what it was, for any choice.
- **A host cannot open it before the first real start.** The moderation page says so beside its switches ("The lounge
  opens when the first round of the day starts, not at the planned time.", or "This event has no lounge.", both with the
  way to the choice; `LoungeDay::closedBecause()`). There the button is "Keep the lounge closed": the line says "The lounge
  stays closed today." from then on, "Let it open" takes it back (`close_lounge` / `reopen_lounge`; taken back before the
  start it keeps its usual hours, `OnlineLounge::reopen()`). "Reopen" is for one a host closed later, or past its end.
- **With `nobody` or before the first real start nobody can be brought to the Stage from the control room** (its button
  reads `lounge.open`, as after "Close the lounge"); the Stage's own rules would let them.
- Tests: `LoungeOpensTest`, `StageGuestHandlersTest`, `OnlineLinksControllerTest`, `DuplicatedEventDecisionsTest`.

### As built: F1 - voices, chat and moderation (2026-12-18, branch `venue-lounge-voices`)

- **The lounge's day** = the hall's scope `hall:{competitionId}:{Y-m-d}` (`LiveVideoScope::hall()`); `LoungeDays` groups
  the event's online rounds by it, `Value\LoungeDay` says when it is open: from the first round's real start (its
  clock, never the plan: "As built: when it opens") until 2 h after the last round's end (`CLOSES_AFTER`); a host's Reopen keeps it until 6 h after
  (`KEPT_OPEN_UNTIL`), Close shuts it. `online_lounge` (one row per day, made on the first switch): chat open / slow /
  closed, hands forced, closed at, kept open. Its writes are serialized by `LoungeLock::key($scope)` (also
  `AllowLiveVideoVoice` / `StopLiveVideoVoice` now).
- **Who gets in** = `LoungeAccess` (the one rule, asked by every lounge write and read): `closed`, `taken_out` (a
  `LiveVideoBan` of the row or its player), `still_solving` (recording a solve in advance right now, §7 "The lounge"; or
  entered in the link's round, not solved in advance, while its clock runs and in no
  row of `OnlineBoard` - a standing finish; handlers read the board fresh). People not in the running round get in. A
  Done undone = solving again: the events controller asks `LoungeSolvingAgain`, which dispatches `StopSpeaking`.
- **Voices**: `POST /api/compete/{token}/lounge/voice` `{action: open|hand|stop}` → `AskToSpeak` / `StopSpeaking`.
  `AskToSpeak` (fresh refusal, then `not_in_room` without a video identity) counts the open voices of the day, frees a
  voice whose page has not beaten for 62 s (`LiveVideoVoices::isGone()`, presence stored on the voice row: round +
  team or participant), opens the voice below 12 (`LoungeVoices::MAX_OPEN`) without Hands only, else raises the hand
  (`online_raised_hand`, place = order raised) - nobody is let in from the line by itself. Hosts: Let speak (beyond 12
  too, lowers the hand), Lower, Mute, Mute everyone, Hands only / free. `LiveVideoVoices::of()` = `h:*` + the open
  voices' identities (the studio stays `*`); the shared answer `GET …/venue` (`LoungeVenue`, ids only, 1 s,
  `SharedAnswers`) carries `heard` and `me` (refused / voice / hand).
- **The video** (pages call only `live_session.js`; `SESSION_METHODS` is the contract the adapter's harness
  checks): `setVoices()` - a microphone not on the list is reported as none, so no page subscribes to it or plays
  it. No new REST call (the puzzler preset already publishes audio; take out = `RemoveFromLiveVideo`).
  A key carries `voices` (`LiveVideoKey`); without them the page starts with `['h:*']` (hosts only). **A ban against an old
  key**: every key goes through `LiveVideoKeys` (a ban = `video_banned`); RealtimeKit's Delete Participant revokes every
  token of that participant at once (Cloudflare docs), and `RemoveFromLiveVideo` uses it. **Degraded, said here on
  purpose:** the rule is enforced by who subscribes (a page that publishes on its own is heard by nobody, as designed); a
  person without an entry in a round of the day has no hall key, so is chat-only. **Blocked = not heard**: the `venue` answer leaves out of the blocker's `voices`, `hands` and `heard`
  whom they blocked (`LoungeVenue::forViewer()`), so their page never subscribes to that microphone.
- **The page** (`compete_video_runtime.js` `lounge({voices, hear, speak})`, `loungeStatus()`): publishes the microphone
  only while `speak` (the server lists the voice), subscribes and plays only `voices` while "Hear the talk" is on,
  closes both on `letGo` / unmount.
- **The panel** `assets/online/lounge_panel.js` (screens waiting, finished, timeup, after, not_entered - and between two
  rounds also welcome and checklist, `loungeApplies()`: who went on to their next round is as free to be in it, with the
  chat only until that device is set up, so no camera or voice of theirs by itself; before 2026-12-20 it was gone there; texts
  `compete/panels/_lounge_texts.html.twig`): two `PacedReader`s - the venue on `online.venue`, the chat on
  `online.lounge` (data-free, the first round's stopwatch topic, `LoungeSignal`); Microphone / Raise hand / Lower hand
  and the place in line; "Hear the talk" (the device's one `hearTalk` key, below); video down (`video_reach.js`
  unreachable, no video, the microphone refused, no room on this device) = voices off with Try again where it helps,
  the chat goes on. **The microphone refused while the server opened the voice** (2026-12-23, found on the sandbox: the
  line said "You can speak now" under a solid "Turn microphone off" beside "could not be opened"): the line is the failure
  with Try again alone, the button off (`aria-pressed=false`, outline; a table's microphone too), and the page gives
  the place back - one `stop` per refusal, counted once answered `done` (after a request on its way; one that did not
  get through goes again with a newer venue answer - `closeRefusedVoice()`), so no voice that nobody can hear holds one of the 12
  and is listed to everybody; an answer read before the stop's answer is not believed about the voice (`ownVoiceView()`:
  no "You can speak now", no microphone on it). Try again forgets the refusal and asks `open` again by the Microphone
  button's rule - right after a stop on its way, also while the cached answer still says speaking (`micRetried()`:
  free = open, Hands only = a hand). The chat is a non-modal `<dialog>` (Android's Back closes it): lines by `textContent` only, names
  from `people` (`OnlinePeople::inTheLoungeOf()` adds the day's entrants and the chat's writers - a line whose writer is
  not named there is not drawn and its name asked for), own line Delete, others' Report and "Hide this person" (this
  device, `msp:compete:lounge-hidden`) and, for the link's own signed-in player and a writer with an account (`account`
  on the line), **Block** - asked first in the line ("Block X? … They won't be told."), then `POST
  /{_locale}/compete/{token}/lounge-block` (`CompeteLoungeBlockController`, `main` firewall like Connect, stateless CSRF
  `compete_lounge_block` whose token the page carries only for that player): the site's own `BlockUser`, so the writer's
  lines, name, voice, hand and camera go for the blocker here (chat read, `people`, `LoungeVenue::forViewer()`) and
  everywhere else; refused for one's own line, a host's, a guest's (`guest` - Hide is theirs), another day's or a
  deleted line, and while the reader may not be in the lounge. Composer 500 characters with a counter; a refusal says why (`too_soon` keeps the
  text).
- **Chat**: `online_message` channel `lounge` with `scope` + `scope_seq` (numbered under the lounge's lock, unique),
  ≤ 500 characters (the column grew), `deleted_at` / `deleted_by`. `SendLoungeMessage` (idempotent by id, `taken` for
  another writer): one line per 2 s, slow 30 s, closed = hosts only. `GET …/lounge?after=<seq>`
  (`GetLoungeMessages::forViewer()`): the last 50, then pages of 50, deleted ids of the last 200, **lines of writers whose
  player the link's player blocked left out on the server**; whoever may not be in the lounge now (closed, taken out,
  still solving - `LoungeAccess::refusal()`) reads nothing, with `refused` saying why. Delete (own, or a host);
  Report (`ReportOnlineMessageHandler`): only of a line the reporter may read now - not deleted, of the link's day,
  while they may be in the lounge; one per reporter and line (a repeat answers `already: true`, hosts not signalled
  again), at most 20 a day per reporter (player, else participant - guests too: `too_many`); a signed-in reporter's also becomes a
  `content_report` (type `online_message`) at once, a guest's when no host answered within a day
  (`EscalateOnlineMessageReports`, run by `myspeedpuzzling:prune-online-messages` - its daily lily cron exists).
- **When the lounge is open, a late start**: a round started without a time limit counts as running until its clock
  stops (or now), never ending before it started (`LoungeDays::spanOf()`).
- **Moderation** `online_moderation` (`/en/online-competitions/{id}/moderation`, COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE,
  no-store; linked from the event's "More" page): day and round switch, the round's messages box (the control room's
  `_messages.html.twig`, once), and a list part (`online_moderation_list`, live by `/online-lounge/moderation/{id}` + the
  20 s poll of `online-messages-host`): hands + voices, tapped Done and waiting (→ review), reports (Delete / Keep /
  Remove = for the rest of the event), switches, chat (host line, delete), people (Only take out / For the rest of the
  event - by person: `TakePersonOutOfVenue` takes every row of the same player out of every voice and hand, a ban is a
  `LiveVideoBan` of the row and player for the whole event, without an end; the round is never touched), the log
  (`online_moderation_action`, 30 days). Actions `POST …/moderation/act` → messages, JSON `{level, message}` to fetch,
  else flash + 303. **Reply** to one person: `online_round_message_reply` → `SendOnlineReply` (`to_one` with a
  recipient; the participant's messages read shows it with `reply: true`).
- **After the first browser walk** (2026-12-18, same branch):
  - The moderation forms post `act`, never `action`: a field named `action` stands in for `form.action` in the browser,
    and the host's script posted to "[object HTMLInputElement]" (every button 404). The script reads
    `form.getAttribute('action')`; `OnlineModerationControllerTest::testEveryFormOfThePagePostsToItsAddress` posts every
    form of the page to its own address and refuses a field named like a form property.
  - **The lounge opens after Done without a reload**: every board move that may change who gets in (a Done standing, an
    undo, a result) ends in `LoungeSolvingAgain::check()`, which sends `online.venue` after the commit (take out, ban,
    open / close already did); the panel also reads the venue again whenever the page's state changes what it shows
    (`accessKey()`: screen, round, status, review, decided, taps).
  - Styles: `.compete-lounge*` in `compete.scss` with the page's `--compete-*` tokens (dark mode included), long words
    wrap (`overflow-wrap: anywhere`), the chat a card like the messages sheet.
  - **No video for the person = chat only**: `LiveVideoKeys::mayBeInTheHall()` (video available, the link's round films
    with video, an entry) - `venue` `me.video` false, the panel says so calmly and shows no Microphone or hand.
    **One rule for a voice**: `LiveVideoKeys::hallIdentityOf()` - the person's own Microphone (`AskToSpeak`) and a
    host's Let speak both ask it with what the person's personal link resolves to (`OnlineAccess::forToken()`: the round
    they are entered in that day, their next; Let speak only when that round is the page's day) - no video there =
    `not_in_room` for both; the voice's heartbeat is that round.
  - **One "Hear the talk"** (`round_settings.js` `hearTalk`, `msp:compete:hear-talk`) - since 2026-12-29 the Lounge's toggle
    alone (§2 "As built: hearing the hosts"); as it was built:
    while solving it follows the switch, off by default - `lounge_talk_panel.js` (running screen, nothing to see) reads
    the venue only while it is on and plays `heard` while the lounge is open and the person is not taken out, only on
    the device with the sound, never a microphone; in the lounge after one's round it is on unless the device said off
    (Get ready or the lounge's own toggle - one key, so off in the lounge stays off on that device, also while solving
    next time, and on in the lounge is on while solving too). The lounge's own key is gone.
  - **After a rejoin the microphone starts unpublished**: the panel hands every plan the moment its venue read
    started (`speakAsOfMs`); `ParticipantVideo::speaksNow()` publishes only for a read that started after the hall's
    join, and the hall tells the panel it joined (`onHallJoined` → a read). An old answer redrawn never publishes.
  - **Let back in = joined again**: the hall's link asks for a fresh key after the server removed it (`RoomLink`
    `rejoinAfterRemoval`, the hall only - RealtimeKit's kick arrives as the same reason; a ban is refused
    by the key endpoint, the studio's "Thank you" ends it for good). "Only take out" stores no ban, so the person is back
    in the hall within seconds - without their voice or hand, which the take out deleted; their camera of the round
    goes on. RealtimeKit's removed participant is forgotten (`ForgetLiveVideoMember`), so the next key is a new
    participant, never a refresh of the revoked one (`OnlinePeopleTest`). After a lifted ban the panel asks the video
    to try again when the venue says the person may be in again.
  - **A voice opened late on one phone** (heard ~60 s after the others): the phone had given up on that person's name
    while their camera was not shown (three reads), so their newly listed microphone waited for the minute's read of
    `people` - without a name nothing is subscribed. `people.js` `missed()` gives somebody given up on one fresh round of
    tries each time they matter more (a shown camera, then a microphone the server lists - `live_session.js` passes
    `voice`), so their name, and with it their sound, comes within a read of the venue's signal.
- **After the re-walk** (2026-12-19, same branch):
  - **Light mode AA for the quiet buttons**: the lounge's `.btn-link` buttons (Report, Hide this person, Delete, Close,
    Cancel of the Block question, Mute the talk) took the site's coral link (2.8:1 on white; the page's override was in
    its dark block only). `.compete-lounge .btn-link` now takes `--compete-info` (colour + Bootstrap's `--cz-btn-*`
    states), outside any media query and after the page's dark rule, so both schemes pass on the surface and on the
    Block question's warn background (the harness compiles `compete.scss` and checks both).
  - **A host's click right after a redraw went nowhere**: `FreshControls` matched the buttons of the new list to the old
    ones by `data-venue-*` marks, which the moderation and messages lists do not have - so every button of a redrawn list
    counted as new and refused clicks for 0.7 s, while the old "Done." stayed above. The hosts' lists now match a button
    by its form (`formControlKeyOf()`: address + the form's own fields - act, person, report, message - never the CSRF
    token): a button that stood still takes the click, one that moved or appeared still waits 0.7 s, and a swallowed
    tap clears the old answer (`swallowFreshTap()`, shared with the attendance view).
  - **Taken out or banned while the chat is open**: once the venue read refuses the person (`taken_out` - a ban too -,
    `closed`, `still_solving`) the Send box goes, the lines read so far stay (the refused chat read is empty, nothing is
    forgotten) and one calm line says why; a line the server refuses for that reason reads the venue at once, so the box
    goes within the pace, not at the next 20 s poll; let back in, the box returns with what was typed.
- **Keeping**: `PruneOnlineMessagesHandler` deletes lounge lines too (a deleted line's text is kept until then, 30 days,
  for its reports) and the log; reports go with their line (FK); a `content_report` keeps its own copy. Account deletion
  deletes a player's reports before the messages.
- **Tests**: `LoungeHandlersTest` (12 of 20 then hands in order, Hands only, mute everyone, still solving / closed /
  reopened / not in room, a late start without a limit, a ban across two rows of one player, text limits and pace,
  blocklist + deleted lines, reports (once, visible lines only, 20 a day) and escalation, prune),
  `ApiLoungeControllerTest` (a solver reads nothing), `CompeteLoungeBlockControllerTest`, `ApiVideoTokenControllerTest`
  (a banned person gets no key, hall TTL ≤ 10 min), `OnlineModerationControllerTest` (another event's organiser 403), canaries (Blocklist,
  PrivateProfile, Draft, HtmlEscaping), `tests/online-lounge-panel-harness.mjs`, the `SESSION_METHODS` scenario in the
  adapter's harness.

### As built: F2 - cameras in the lounge (2026-12-19, branch `venue-lounge-cameras`)

**The server decides whose camera the lounge may see**, as it does for voices. **It is
page-enforced**: every page draws only what its `seen` lists, but a
scripted participant with a day-hall key could pull a camera through the SDK - the same as for the round's puzzle
camera on main. Never call it "enforced" (docs/TODO.md: provider-level camera permissions).

**Decisions** (relayed by the review of #1053, 2026-12-19): a host's Stop lasts for the day (the row's lounge is the day); no camera cap; "camera
as it was" comes back only within the same day and never turns on by itself on a new day (a new day = a new lounge, no
row).

- **Data**: `online_lounge_camera` (per lounge day = hall scope + participant, unique): the video number the camera goes
  out under (`custom_participant_id`), `shown_at`, where it was shown from (`presence_round_id`, and `presence_key` = the device id), and a host's stop (`stopped_at`,
  `stopped_by`), and the person's own Off (`turned_off_at`: kept, not deleted - their last choice for every device of
  theirs). Pruned with the chat after 30 days (`PruneOnlineMessagesHandler`).
- **Shown only while its person may be in the lounge now - a rule of reading** (walk of #1053, 2026-12-19: "Camera as
  it was" fired on phones still waiting, the server took it - nobody solves before the clock runs - and the round's
  start left a solver's live camera in the lounge): the shared answer leaves out every row whose person is still solving
  in **any online round of the event, whatever its day** (a round at 23:30 and one at 00:30 are two lounge days; one without
  a time limit whose clock nobody stopped counts for 24 h there) whose clock runs **or is scheduled to start within `SOLVING_BEFORE_START_MS` (60 s)**
  (`LoungeAccess::solvingRoundsOf()` / `stillSolvingAmong()`: entered there by the event's directory, not on its live
  board - one board read per such round) and shows none while the lounge is closed. So "Start in 10 s" takes the
  entrants' cameras out at the click, before GO (the camera's own "on" is refused then too, `still_solving`); GO adds
  no read of its own - except when it opens the day's lounge (its first round: the opening is a `changesAtMs`). Moments the clock alone changes the answer (the lounge opens or closes, a scheduled start comes within 60 s,
  a running round's time is up) are in the answer as `lounge.changesAtMs` (`LoungeAccess::nextChangeAt()`), and the
  panel reads then (`changeReadDelayMs()`, 250 ms after it, spread by the paced reader) - nothing else signals them
  (walk 2 of #1053: the lounge opened late on the pages). Their
  own `me.camera` reads `off`, so their page stops publishing it at once; after their Done it is back as it was. A
  round's clock change tells the lounge (`RoundStopwatchLiveUpdates` → `LoungeSignal::venueChanged()`: the shared answer
  forgotten, the pages read it again), never a cached second late. Taken out / banned rows are deleted when that is
  written (`TakePersonOutOfVenue`). Pinned: `ApiLoungeControllerTest::testACameraTurnedOnWhileWaitingLeavesTheLoungeWhenTheRoundStarts`.
- **A camera stays with the device that turned it on, over the whole event** (walk 3 of #1053: a camera dropped ~45 s after
  its page moved on to the next round by itself; its review: a laptop tab kept the phone's camera alive, and the phone
  published by itself when it was opened again). Every heartbeat writes the device's last beat in the event, also of a page
  without an entry (`OnlinePresence::seen()`: the person's last 4 devices, each with `since` when it beats without a gap
  over 62 s). A camera is gone once **its own device** did not beat for 62 s (`GONE_AFTER_MS`: a beat every 15 s, so a page
  that goes silent has **at least 45 s** to come back, 62 s at most; a lost beat takes 15 s of it), in whatever round its page is by now, **and
  stays gone when it is back** (`since` later than the camera): only "Camera" shows it again, and "camera as it was" never
  asks where a camera of theirs was shown before (`me.cameraAsItWas`). On another device of theirs it reads as off
  (`me.cameraDevice`), so nothing goes out by itself after "Use this device". An open **voice** still goes by person (any
  page): the voice request carries no device. `LiveVideoVoices::pagesAreGone()`, one HMGET for all. Presence lost (Redis started empty) = cameras off until tapped.
  **Another device takes the entry over** (`device.ready` there): the camera of the device before goes off with it, kept as
  an Off, and the pages are told (`LoungeCameraTakenOver`) - both devices are in the room under the person's one video id,
  so the phone's open page would have the lounge see the laptop's puzzle camera, also on pages that read all the time.
  That write is only the quick way; **the read decides** (`LoungeCameraDevices`, worked out with the shared answer, one
  statement for all shown cameras): a camera whose entry is held by another device now is not listed. The person's entry
  of **another** round of the day counts only while the device holding it is here: seen in the last 62 s. Presence that does
  not answer (Redis down) counts as here; presence that answers but does not know the device (never seen, or Redis started
  empty) as not here - the phone is unknown to it then too, so its camera is off anyway until it is tapped. A laptop set up
  the evening before takes nothing from the phone. `ApiVideoTokenController` notes a device as here before it gives it the camera's key, and gives that key only to the device the entry is stored with, so a device that
  **takes over** can never have its camera in the hall before the read knows of it.
- **Only the connection the camera's own device reports is shown** (round 11 of #1053; measured first, venue.md §2.1). Two devices of one
  person are one RealtimeKit participant under one video id, and either may send a camera: also an old device cut off from our
  server whose video still runs, while the phone that took over has lost its own. The server cannot take one of the two
  out of the room, so it says which one it means:
  - The page's heartbeat carries `connection: {id, sinceMs}`: the id its camera is in the hall under (`OnlineVideoConnection`) and
    since when the camera goes out. One more beat goes out each time it does, also after one that was under way. `null` while
    the page sends none or is in the studio. It is kept **beside its device** (`OnlinePresence::seen()`, Redis, no statement),
    so whatever another device reports, however late, never touches it.
  - **Two tabs on one device** are one device to the server: the tab whose camera went out last counts. A tab whose camera is busy
    or refused sends none, reports none, and the other one stays shown. When the tab that counted stops sending while the other one
    still does, the lounge shows nobody until it was not reported for 62 s (`GONE_AFTER_MS`), or at once when the other
    tab's camera goes out anew.
  - `sinceMs` is the **server's** time as the page knows it (`clock_sync.js`), and the server never keeps one later than its own now:
    a device whose own clock steps back over a reload is not refused for it. Only a page that never got one answer of the
    server's time would still say its own, and at most 62 s long.
  - **Back after a lost connection** the page joins anew (`REJOIN_NEEDED`, §3): what it sent before is seen by nobody, so the
    id it came back under is never reported. The participant's link waits its usual first retry (2 s, growing up to 30 s while a
    connection did not hold a minute; the hosts' link joins at once), then joins, reads the venue, publishes and beats with the new id.
  - **The stage, the studio and the hosts' pages are outside of these rules**: only a participant's camera in the hall is vouched
    for or named, the studio and the hosts' pages join without them. Too old an answer of the lounge takes the participants'
    cameras off and leaves the hosts' (`h:*`): the stage on the same page shows them. A host shown by the stage and
    by the Speaker view is received once, at the large layer, until neither shows them.
  - The answer takes the id of the device the camera was turned on from (`LoungeCameraDevices::connectionsOf()`):
    `cameras[].connection`, and `cameraConnection` in `people`, only for a person whose lounge camera this viewer may see -
    never across a block, for a viewer who may not be in the lounge now (solving, taken out: `ApiVenueController` leaves it `null`)
    or over a puzzle still to solve.
  - The page shows and receives that connection only (the adapter's `connectionOf`): tiles, spotlight and strip. **`null` =
    not shown**: not reported yet, or presence does not answer. So while Redis is down the lounge shows no camera (before: those
    it had). It does not matter any more how many connections of the person are there, so a reload no longer hides them for ~10 s.
  - A new connection is read for as any camera that came (1.5 s / 3.5 s after it), also while the old one is still listed. The answer may be
    ahead of the page's report: then again 5 s and 17 s after it came - past one heartbeat - and from there only with
    whatever else is read (`UNNAMED_AGAIN_MS`), so an old device costs no reads without end.
  - **The strip's other people** - whoever's camera is not a lounge camera - have no such id; the strip shows the latest of
    theirs to join, as before. That is their round's puzzle camera, which "Participants see each other" shows to this viewer anyway, from
    whichever of their devices, and `stripPeopleOf()` leaves out who solves another round. In the case above the old
    device's picture can stay on the strip. The **Puzzle wall** shows the same cameras and keeps the stricter rule it had:
    two connections of one person with a camera, none is shown (`alone`). The hosts' pages show the latest to join.
- **An answer speaks only for the cameras that were there when it was read** (walk 4 of #1053: a camera lapsed, its person came
  back with the round's puzzle camera under the same video id, and a page holding the old list showed it for 3 minutes):
  - The RealtimeKit adapter notes since when each connection's camera is in the room. Another connection, or the same one
    on again after it was off starts anew (its producer's id stays the same, venue.md §2.1: off and on between two looks, 2 s
    apart, goes unseen - the same device's camera either way. So **the same connection going from the lounge camera to the puzzle
    camera is not bounded by the vouching**, but by the signal and its read, about 2-3 s, or by the next re-read, 30-35 s,
    when the signal is lost); the session asks `ParticipantVideo.vouches()`, and
    a camera nobody vouches for is reported as none and not received. Enforced below the tiles, so it holds for every
    view of the lounge, the spotlight and the Puzzle wall at once.
  - In the lounge only a venue answer **built after** the camera came vouches for it. The shared answer may be a second old
    when it is read, so it says its age (`ageMs`) and the page counts it as of then - both measured on one clock each,
    so a wrong clock of a device changes nothing. The panel asks for that read by itself (`confirmCameras()`, 1.5 s
    after the camera came, spread over 2 s, one for all that came): a camera is shown 2-6 s after it is in the room. No
    exception for a "Camera on" a moment ago - another device may take over within those seconds - so every "Camera on"
    costs each page one read more.
  - A camera without a producer's id (never seen, venue.md §2.1) or one the adapter did not
    look at yet is not vouched for. The first one a page refuses for the missing id is said once in its console, without an id.
  - **One that keeps going and coming** (`confirming_reads.js`): after 3 such reads for one person within a minute their camera
    stays hidden until it was there for 15 s, with at most 3 reads a minute for them, and then comes back by itself.
    Cameras met again within 5 s of the **viewer's own** (re)connection (`OWN_RETURN_MS`) are read for but not counted: the
    viewer went, not they. Others' cameras are confirmed as ever. The "Camera" button itself signals like a microphone does: bounded by the
    link's 60 writes a minute and a page's one read per 3 s.
  - On the strip the same for a camera that came **back** (`people.js` `vouchesForCamera()`, `camerasBack()`), except
    `stripStays`. The `people` answer says its age too (`ageMs`: the oldest of the cached directory, 3 s, and the boards that
    say who is done), so the read that confirms starts 3.5 s after the camera came back: shown again after 4-6 s. A first arrival needs no read: 150 people arriving must not make 150 pages read 150 times, and whoever
    leaves the strip is signalled, never lapsed. After the page's own new connection to the hall everybody is a first arrival there.
  - **The server tells of a lapse** (`LoungeLapses`): the first venue read that finds a camera gone sends `online.venue`, once per
    turning on (one entry of the shared cache per lounge, `LoungeLapsesTold`, read only when the answer is worked out). Nothing on the heartbeat: it stays without a statement.
  - **A net**: while cameras are listed, or the own camera or microphone is on, a page reads again 30-35 s after its last read
    (`checkAnswer()`, `CHECK_MS` + `CHECK_SPREAD_MS`), whether its own camera is on or off. 150 pages = **4.6 reads/s** (46
    small statements/s); right after a signal that had them all read together at most 21/s for a few seconds. A camera that
    comes back (a reload, a reconnect, a lens flip) costs one read per page more, however many come at once; one person's that flaps all the time costs 3 reads a minute per
    page, 7.5 reads/s at 150 pages. A page that shows only the strip (solving, waiting) has no such net:
    whoever is on it is of the viewer's own round and does not lapse.
  - A page whose connection to RealtimeKit stays up while its heartbeats fail for a minute lapses too: its camera goes with
    the signal above, and when it beats again nothing of it comes back (heartbeats
    that failed for everybody are no such minute: venue.md §2.6, `OnlineEventSigns`). This one is bounded by the reads, not by the rule above.
  - Pinned by `tests/online-lounge-cameras-harness.mjs`: panel, runtime, `people.js` and adapter together, the viewer's own
    camera off and on, the old connection still listed or gone, spotlight, wall, strip.
- **A row follows the device that asks** (`OnlineLoungeCamera::shownAgainFrom()`): turned on from a later round's link,
  another device, with a new video id, or from the same device after it was gone - the row is shown anew from there; kept as
  it was, a row whose device is gone would never be shown and keep the camera off for good.
- **Messages** (all under `LoungeLock`): `ShowLoungeCamera` - refused like a voice: `closed`, `taken_out` (a ban too),
  `still_solving` (LoungeAccess, read fresh), `not_in_room` (no number in the day's rooms - a simple-timer round, so the
  same refusal), `camera_stopped` (a host's stop holds until Allow again), `hands_only` (with Hands
  only on, a new camera only with an open voice; cameras already shown stay, as open microphones do; Mute everyone
  leaves cameras alone). **No cap of its own**: §4 sets none, and what a page receives is bounded by the page (below).
  `HideLoungeCamera` (the person's Off - kept as `turned_off_at`; never lifts a stop), `StopLoungeCamera` /
  `AllowLoungeCamera` (hosts, logged `stop_camera` / `allow_camera`; a stop may come before any camera; **Allow turns
  the row into an Off** - the person turns it on, never the host's Allow). `TakePersonOutOfVenue` deletes the person's
  shown cameras on every row (a stop stays), `LoungeSolvingAgain` deletes the row of somebody solving again
  (`HideLoungeCamera::$byPerson` false - not their choice, so "camera as it was" may ask again after their Done).
- **Endpoint** `POST /api/compete/{token}/lounge/camera` `{action: on|off, deviceId}` (`compete_api_lounge_camera`),
  answers `{done, status}` or `{done: false, refused}`, and sends `online.venue`. **Only the entry's camera device**
  (`OnlineEntry::$activeDeviceId`, the device the hall's camera key goes to) turns it on or off: any other device of the
  entry is refused `not_camera_device` (an entry without an active device: allowed).
- **Shared answers** (`SharedAnswers`, used by the lounge, the stage, the live board, the people of an event and the lookup
  of a link). Walk 5 of #1053: after several people tapped Camera at the same moment 1 of 79 rounds of taps answered with
  an older list - and a page that used its signal up on it kept it for 30-37 s. **The rule: an answer given to a request
  was either built from database reads that began after the request began, or it carries the generation current when the
  request began and is within its age limit.** How: the generation is part of the answer's key (read first) and is
  replaced in place once a write is committed, never deleted; 150 reads after one write cost one build (the others wait
  for it). Two things a build must not do, each gave everybody an old answer: take rows the request read before - Doctrine
  gives the rows it holds, so `ApiVenueController`, which asks for the lounge several times, built its second answer from
  the camera rows of its first (`OnlineLoungeCameraRepository::allOf()` reads them over) - and use what the request read
  before the generation without saying so (the day: its rounds' clocks, the lounge closed or not - `LoungeDay::stateHash()`
  is in the key). **An answer made of another one names its generations too**: only the lounge is (who still solves = the
  people of the event with their rounds, and the boards of the rounds that run), so a change there gives it a new key
  whichever is forgotten first; all generations are read at once. **The cache refuses to store a new generation**
  (`changed()`): tried twice, then the old one is deleted and a warning logged; the request goes on. Certain then is only
  the age limit (1 s for the lounge, on top of 3 s for the people and 2 s for a board). `SharedAnswersTest` runs readers and writers in 400 orders, `SharedAnswersOfAnEventTest` each of the five.
  Not under the rule: the round's clock and hashes in the heartbeat's answer (`OnlineAccessLight::roundHashes()`), up to
  2 s old after a start, told from newer ones by their `asOfMs`
- **The venue answer** (`LoungeVenue`; **one read costs the same with 1 or 20 cameras** -
  `LoungeVenueQueryCountTest`: the camera rows read once into the shared answer, with the stopped ids and every row's
  video id kept beside it for the viewers' filters, and the devices' presence asked once for
  all - `LiveVideoVoices::pagesAreGone()`, `OnlinePresence::devicesOfPeople()` = one HMGET): `lounge.cameras` = typed source references
  `{kind: 'participant', id, round, video}` (`round` = the round of the link it was shown from, `video` = its id in the
  day's rooms, so a page matches the tile without waiting for `people`), `lounge.seen` = `h:*` + their
  video numbers - the list the session may report. Per viewer (`forViewer()`): whom the viewer blocked is left out of
  both, with the rest of their pair or team in the viewer's round (`OnlinePeople::hiddenParticipants()`), **a camera of
  somebody who blocked the viewer too** (a live camera counts a block both ways, one statement only with cameras),
  **a camera whose person the event's directory does not know (yet) - fails closed**, and **no camera
  that might show a puzzle the viewer has still to solve today** (`cameraHidesASecret()`: the camera's started rounds'
  puzzles against the viewer's rounds not started yet; **a round without puzzles listed counts as any puzzle** - the
  cheapest safe reading). `wall` = the Puzzle wall (`LoungeWall`: exactly the round strip's rule - the link's round,
  running, video and "Participants see each other" on, entrants without a standing finish, never oneself, the own
  line-up, and **a block either way** - whom one blocked and, since 2026-12-21, whoever blocked one, with the rest of
  their pair or team; one statement, only when somebody is on the wall). The round's strip of "other participants"
  counts a block both ways too (`OnlinePeople::stripPeopleOf()`: whoever blocked the viewer gets no `strip` mark; one
  statement only when somebody else could be on it). `me.camera` = `on` / `stopped` / `off`. `people` (`OnlinePeople::metBy()`, memoised for the request, `ResetInterface`) now names
  whoever shows a camera in the lounge, with their video id, so a tile has a name (the event's name for a private player,
  as everywhere) - only for a viewer who may be in the lounge now. **The venue answer, not `people`, decides which
  lounge cameras are shown and received** (walk 2 of #1053: a camera turned on showed 20-57 s late - `people` listed the
  person with `video: null`): the RealtimeKit adapter reports a participant camera the lounge's `setCameras()` list names
  even before `people` knows the person (`listed: true`, never its voice), the panel matches it by the ref's `video`
  and takes the name from `people` by id; a camera the answer stops listing goes - tile and subscription - at once,
  whatever `people` says. **The compete page's strip** shows only people `people` marks `strip: true`
  (`OnlinePeople::stripPeopleOf()`: the own team in the link's round, or "Participants see each other" and entered in
  the link's round) - never somebody met only through a lounge camera, so a waiter never sees another round's solver
  there (walk 2: shot 27). **Who is solving another round of the event now is left out too**, entered in the viewer's round
  or not (`LoungeAccess::solvingRoundsAmong()`, the lounge's 60 s window), until they are done there - never somebody
  solving the link's own round, nor the own team. The page reads `people` again when another round's clock changes
  (`compete_controller.js`: the push of a round it knows, and **`online.venue` with `clock: true`**, below), when it is shown / online / its stream open again, and at the answer's
  `stripChangesAtMs` (a start comes within 60 s), else within its minute.
- **The strip fails closed like the lounge** (`people.js` `onStrip()`): when `people` must be read again and no good answer
  came for 8 s (`STALE_ANSWER_MS`, shared with the lounge), only whom the answer marks `stripStays` stays - the own team and
  whoever solves the link's own round; the others' cameras are unsubscribed, not only hidden. The next good answer brings
  them back; names and voices keep the last answer. Pinned by `tests/online-compete-page-harness.mjs`, which runs the whole page
  (real controller in jsdom).
- **A round added while pages are open** (walk 3: its solvers stayed on the strip until GO+26-34 s): its push went only to its
  own stopwatch topic, which no open page follows, and `online.venue` only to the topic of the day's first round.
  `LoungeSignal` now sends one update on the stopwatch topics of **every online round of the event** (a page following
  several gets it once), so a page always has one of them. A clock change carries `clock: true`: only then is `people`
  read again (spread), not at every hand and microphone.
- **Without a live stream** (walk 3: solvers visible until GO+49 s) the venue is read every 7-8 s and `people` too while
  somebody is on the strip who may leave it; an answer older than 9 s is not trusted. "Start in 10 s" gives 10 s, so nobody is
  still shown at GO. Cost: 10 small statements per venue read and 14 per `people` read, **the same for an event of two rounds
  and of eight** (`CompetitionRoundRepository::withOnlineTimingOf()`; pinned, `LoungeVenueQueryCountTest`); 150 pages
  without a stream ≈ 20 reads/s each ≈ 500 small statements/s.
- **A page that was away trusts nothing** (review of #1053: the old list counted for 8 s more after the return): hidden,
  asleep, offline or its stream lost for more than 5 s (`AWAY_MS`), the lounge has no tiles and the strip only its
  `stripStays` people at once, until an answer whose read began after the return (read without the spread when only this
  page was away). A shorter absence is trusted for 9 s from its beginning, so the stream's own reopening every ~10 minutes
  blinks nothing.
- **A stream silent for 50 s is gone for these two** (`CAMERAS_SILENCE_MS`; the hub's heartbeat comes every 40 s, everything
  else and reopening it wait `SILENCE_MS` = 100 s): the cameras go at that moment and the pages read by themselves. So a
  network half dead without an error shows a solver for 50 s at most. The heartbeat is one setting of the whole hub (no
  shorter one for some pages): 15 s there would cost one tiny write per open stream of the whole site every 15 s.
- **A tile without a picture** (walk 3: 6 of ~200 empty for 36-261 s): `watchPictures()` (compete_video_runtime.js) counts the
  frames once a second; none for 6 s = subscribed to again (`resubscribe()`, venue.md §2.1 "Layers"), 3 times at most after
  6, 9 and 13.5 s, then the name alone in the tile - until a frame comes. A paused camera, a hidden page and a reconnecting
  room do not count; the tries start over only after a picture that lasted 30 s.
- **The panel fails closed**: when the venue must be read again (a signal, `changesAtMs`, a page shown again, the poll
  without a stream) and no good answer came for `STALE_CAMERAS_MS` (8 s - a failing or a hanging read; with the 1 s tick
  still before GO of "Start in 10 s"), or a poll without the stream failed, the old list is not trusted: `tiles: []` and
  `cameras: []` (never `null` = unfiltered), the "No connection" line instead of the tiles. The next good answer brings
  them back. A quiet lounge with its stream keeps its tiles.
- **The puzzle camera is the lounge camera's device, not its permission.** The round's evidence publication follows the
  round as before (to the hosts; Off, Stop, take out never touch it). The lounge's publication is the same device camera
  going out to the hall for everybody, and only while a venue read **started after the hall's join** lists it
  (`compete_video_runtime.js` `showsCameraNow()`, the twin of `speaksNow()` - a rejoin publishes nothing from an old
  answer). RealtimeKit has no permission per camera:
  page-enforced by the receivers' `setCameras()` (below).
- **Receivers**: `setCameras(list | null)` (`live_session.js` `SESSION_METHODS`): a camera not on the
  list is reported as none and its subscription dropped at once; `null` (the default) = not filtered, so the console,
  studio and watch page see what they saw. The lounge sends `seen` ∪ the wall's video numbers (from `people`).
- **Camera as it was**: somebody whose puzzle camera still goes out when they come in (`loungeStatus().publishing`) asks
  `on` once by itself **only once their round ran** (`me.cameraAsItWas`: in the lounge, entered in the link's round,
  its clock running or ended - after their Done or the round's end; never while they wait for it, nor while another round
  of theirs that day runs or starts within a minute), never over their own
  last Off from any device (`turned_off_at`, the server's - the old device key `msp:compete:lounge-camera-off` is no
  longer read) nor after a host's Allow, never over a host's stop (a refused
  ask is not used up: asked again once the server took `cameraAsItWas` back and gave it anew),
  and the page says once per device that it shows the finished puzzle (`msp:compete:lounge-camera-told`).
- **The panel** (`lounge_panel.js`): Camera beside Microphone (hidden without video, after a host's stop - one calm
  line then - and on a device that does not hold the camera in the hall: the clock-only phone of a pair, somebody not
  entered; `loungeStatus().canShowCamera` - on or off, the server refuses the others: `not_camera_device`), views Speaker (hosts' cameras, then whoever may be heard; the first one is the spotlight) / Everyone /
  Puzzle wall (only while the wall has somebody), pages of **16 tiles on a computer (≥ 768 px), 4 on a phone**, Previous
  / Next, a tapped tile is the spotlight (a whole row). A tile: the video, the name with a flag (`flagOf()`), "Speaking",
  and the small puzzle picture only when the camera's round is the viewer's own and the viewer's page shows that picture
  (`puzzleCard()` - never a held-back picture). "Hide this person" hides their tile too. Tiles are drawn by
  `textContent` only; the room is looked at again every 1 s for cameras that come without a venue read (tiles only, never
  the chat; the video hears of it only when the tiles changed). While the lounge shows cameras the round's
  strip steps aside (`CompeteVideoPage.lounge({owns})`), and the lounge's camera keeps the camera running.
- **Layers and bandwidth at 150 people** (venue.md §2.1 "Layers" - measured): nothing is received but the tiles of the shown
  page. Small tiles ask the small layer and stay on it (`STRIP_LAYER` 320 × 180, ~150 kbit/s), the spotlight the large one
  (`SPOTLIGHT_LAYER`: 450 kbit/s of a lounge camera, 900 of a round's). So a phone receives 4 × 150 = **0.6 Mbit/s**
  (3 tiles + a spotlight ≈ 0.9), a computer 16 × 150 = **2.4 Mbit/s** (15 + a spotlight ≈ 2.7), however many cameras are
  on. A lounge camera uploads ≈ 0.6 Mbit/s, a round's ≈ 1.05. New subscriptions go
  in steps: at most `LOUNGE_NEW_TILES_PER_STEP` (4) per `LOUNGE_TILE_STEP_MS` (400 ms) window - a window, not a count per
  call, because every subscription that lands re-reports the room and re-runs the sync. **The lounge-only camera goes out
  at most 640 × 360** (turned for an upright picture: 360 × 640; `LOUNGE_CAMERA_SIZE`, RealtimeKit adapter
  `limitCamera()`: `applyConstraints` on the clone only, so the round's evidence keeps its size; the bitrate follows).
- **Moderation page**: a "Cameras" list under the voices (Stop camera; stopped ones with Allow again) - left out on a
  day without video (no round of the day with video, nothing shown or stopped: a simple-timer day); Take out / Ban
  cover cameras. **A block or an unblock** (`BlockUser` / `UnblockUser` → `SignalOnlinePeopleChanged::$venueToo`) also
  sends `online.venue` for the lounges of the rounds concerned and forgets their cached answer, so the blocked
  person's page reads at once.
- **A reload on the finished / after screen** (walk 2: a track ~4.5 s after the reload while the venue answer was
  held back) publishes the round's **puzzle camera** to the hosts (`hallPlan()` `publish`, by the round's rules, no venue
  read needed) - never the lounge's, which waits for a fresh read (`showsCameraNow()`); pinned by the compete-video
  harness.
- **Apps**: nothing to change. iOS `NSCameraUsageDescription` already names live video, Android's manifest has CAMERA
  and both shells already grant `getUserMedia` (the puzzle camera); the lounge asks for no new permission, it reuses the
  open camera. Portrait only, no sheet added (the chat stays the non-modal dialog Back closes).
- **Not built**: the tile's time, "Paused" while iOS holds the camera in the background (the tile just freezes), the
  stage tile of Part E (Speaker shows hosts and voices until the stage exists), applause.
- **The page in the background** (2026-12-22, join-link.md "As built: the puzzler's page in the background"): the
  lounge's Microphone and the studio on air are stopped while the page is hidden on a phone (the track, not a mute; a
  computer's hidden tab keeps them) and come back
  by themselves within 50 s, later by one tap (the lounge's line `compete.lounge.mic_held`, the studio's Unmute); on a
  phone the lounge's and the talk's sound pauses while hidden; the page tells the hosts at once (one keepalive beat).
- **Tests**: `LoungeCamerasTest` (shown / hidden, refusals, Hands only, stop is sticky + allow, take out and ban, block,
  the secret rule, prune, solving again, a row following a new page, an unknown person fails closed),
  `ApiLoungeControllerTest` (no video = `not_in_room`, still solving, stop / allow through the moderation page,
  `me.camera`, the Puzzle wall, `people` only for whom may be in the lounge), `LoungeVenueQueryCountTest`,
  Blocklist + PrivateProfile canaries (`cameras`, `seen`, `people` by a lounge camera: a solving viewer, a secret, the
  event's name, a block either way),
  `online-lounge-panel-harness.mjs` (Camera, refusals, as it was, tiles, pages, spotlight, picture, CSS), the
  compete-video harness (fresh-read publishing, `setCameras`, tiles' layers and
  spread), the adapter's harness (`setCameras()`). Walk 2 of #1053:
  `ApiLoungeControllerTest` (a scheduled start before GO + `changesAtMs`, a lounge not open yet, the camera device only +
  the kept Off, `strip`), `OnlinePeopleTest` (a block tells the lounge), `OnlineModerationControllerTest` (Cameras only
  with video), the panel harness (read at `changesAtMs`, tiles driven by the answer with see-each-other on and off,
  a camera shown by its video id, the device id sent), the compete-video harness (`allCameras` vs the strip, the
  640 × 360 cap, the reload's puzzle camera), the RealtimeKit harness (`listed` cameras, `limitCamera()`).

### As built: Hosts hear the lounge (2026-12-20, branch `venue-host-hears-lounge`)

Until now the stage page played only the other hosts and the moderation page nothing, so a host asked "how was it?" and did
not hear the answer, and muted people they could not hear. `assets/online/lounge_sound.js` (`LoungeSound`) plays it on both.

| Page | The lounge's microphones | The other hosts |
|---|---|---|
| Stage | switch "Lounge sound": on by itself once the host joined with sound, the choice is kept in this browser (`msp:stage:lounge-sound`) | always, as before |
| Lounge moderation | switch "Listen to the lounge": off until tapped, also after a reload (a browser wants a tap for sound) | no - the stage page has them |
| Control room | no | calls, as before |

- **Who is heard is the lounge's own rule**, no second one: the hosts' answers carry `open` and `heard` of `LoungeVenue::of()`
  (the list the phones get), the session is told it (`setVoices()`) and `mayBeHeardIn()` (`host_voices.js`, shared with the
  compete page) asks only for microphones on it. So no solver, nobody at the microphone test (it never leaves their
  device), nobody muted, taken out or solving again. A voice that goes off the list is silenced at once (the element), its
  bytes end within seconds. The page reads on the lounge's signal and every 5 s.
- **The list has an age** (`LIST_COUNTS_FOR_MS`, 15 s = three polls, from when the server built it: `ageMs`, the rule the
  phones have for cameras). Older than that nobody is heard and the line says that our server does not answer - a mute
  that cannot reach the page must not leave the voice on. A new session, a connection that broke and switching off forget the
  list; a new one is asked for at once, and only an answer asked for after that counts (`reading()`). The other hosts do not
  hang on it. Counted by `performance.now()`, a clock nobody sets. **The phones have the same** since
  (`lounge_panel.js` `syncVideo()`): 15 s after the last answer without a live stream, 14 s after a read was wanted and none came
  - the age of its cameras + 6 s (`VOICES_TRUSTED_LONGER_MS`), so that one slow read is no gap in the talk - only the hosts
  are heard, and the next answer brings the voices back.
- **Whoever solves is heard by nobody, and no microphone comes back by itself** - one rule where the list is read
  (`LoungeAccess::countingAmong()`), for `voices`, `heard`, `me.voice`, the places, "Hands only" and the camera alike: not of
  somebody solving (`stillSolvingAmong()`), and none opened before the start of a round its person is entered in, from a minute
  before that start on and for good, whatever anybody else does. After the Done, or the end of the round, the lounge shows the
  ordinary "Microphone", off; a tap opens it, and so does a host's "Let speak" or a raised hand the host accepts then.
  Deleting the rows is only tidying - with one exception: **a start called off, moved or reset leaves no trace on the round**, so
  the microphones it had switched off are deleted just before (`RoundStopwatchLiveUpdates::clockWillMove()` →
  `DropVoicesOfBeforeTheRound`, without the lounge's lock, never failing the clock). Off they stay; a tap opens them again. Of a
  pair or team everybody's is off, also when one of them takes the Done back (`LoungeSolvingAgain`). Rounds in parallel: the Done
  of one is not the end of the other. **Kept**: who is not entered in the round, and who solved it in advance (also once
  that result is official, `recordedRounds`) - there their own recording is the round (`filmedFromMs`). "Let speak" for somebody
  who solves is refused and the host told (`flash.still_solving`), the hand stays up: let in then, the microphone would open by
  itself at the Done. Known: somebody entered into a round that already runs, or taken out of it while solving, is not covered -
  an open microphone of theirs counts again after their Done, or at once.
- **The camera is the other way round, on purpose** (Part C: "camera as it was and microphone off"): turned on while
  waiting, it leaves the lounge a minute before the start and is back after the Done (`LoungeVenue`, `me.cameraAsItWas`), the
  notice says that it stays on. Not after a round solved in advance or an Off, a host's stop or another device: then only a tap.
- **Decision: a host hears everybody in the lounge, also somebody they blocked as a player.** They moderate the event and
  are heard as its voice; whom they could not hear they could not mute. For the same reason the hosts' pages list and name
  everybody. The block goes on everywhere else.
- **Cost**: only open lounge microphones are subscribed, about 25 kbit/s each - at most 12 open by themselves (a host's "Let
  speak" goes beyond). 150 people in the hall change nothing. The moderation page joins the hall only while its switch is on.
- **Nothing twice**: one window of a browser plays the lounge (Web Lock `msp-lounge-sound:{day}`): the one tapped last; the
  other says "plays in another window of yours" and takes over when that one goes or is switched off. The other hosts have
  a lock of their own. A window that cannot get into the hall (video off, no right any more, signed out, server not
  reachable) lets both go and says why; once it is in again it waits in line. Nobody hears themselves (their person is left out, whatever page), a host with stage and call is
  played once (`hostVoices()`). **Two computers of one host cannot know of each other** - switch one off. Echo between
  loudspeaker and microphone is the browser's echo cancelling, as in any call; headphones are better.
- **"Tap to hear"** when the browser refused to play (a page loaded again, never touched): the line says so too, and says
  "the other hosts" when only their voice waits for the tap. It goes as soon as sound really plays, by whatever tap, and
  what was refused before plays then too (`realtimekit_session.js`, for the phones as well).
- **Who speaks** stands under the switch and, in the moderation list, beside the Mute button (a level of the sound received,
  `AnalyserNode`; the place is reserved, nothing moves).
- A stage page in a background window goes on reading while it plays, or a mute would not reach it.
- **Not built**: sound in the control room (audio code and an identity of its own, its answer knows no `heard`, and it is
  mostly open beside the stage). A day whose **first** round has no video has no hall for hosts - no switch on the
  moderation page (`canListen`), as before on the stage.
- **Measured** with real RealtimeKit (2026-12-20, three browsers): a finisher's microphone = 24 kbit/s on the stage page 2.6 s
  after the tap (0 before this change); on the moderation page the same 2.6 s after the switch, the stage page 0 then;
  mute 1.4 s, the own Off 0.6 s, taken out 1.1 s, solving again and a closed page under 0.4 s to silence, 0 bytes after; a
  microphone test 0. **A list that is too old**: the host's network cut for 30 s, the finisher's voice taken away meanwhile,
  joined again after 1.9 s with her still sending 23 kbit/s in the room: no subscription, 0 bytes, 0 elements for 12 s. The state
  that does not answer: silent 15 s after the last good one, back with the next. **The host on the stage with camera and
  microphone, then "Listen to the lounge" in the same browser** (and the moderation page loaded again): on two phones no
  gap in the host's picture over 77 ms and none in the sound, the same as without it; each voice in one window. The stage page
  loaded again ends its camera as always; the moderation page plays on, and the host is back 1.1 s after Start.
- **Measured again for the rule above** (2026-12-20, real RealtimeKit): microphone open while waiting (25 kbit/s at the host), "Start
  in 10 s": silent within 0.9 s; solving 0; **45 s after the Done: 0 bytes sent, 0 received**, the button off; her tap: the
  host hears her after 1.5 s. A countdown called off after 3.5 s: 0 kbit/s, off, her tap opens it (1.8 s).
- Tests: `LoungeVoiceOfBeforeARoundTest` (the rule: whoever asks meanwhile, places, a pair, starts taken back, parallel rounds),
  `AdvanceRunInLoungeTest`, `LoungeHandlersTest` (a microphone still open when its round starts), `online-realtimekit-harness.mjs` (blocked,
  then playing), `online-lounge-sound-harness.mjs` (who is heard, the list's age, one window, no hall, the switch, the tap), `online-stage-harness.mjs`,
  `OnlineStageEndpointsTest`, `OnlineModerationControllerTest`, `OnlineGiveawayPagesTest` (the link in More).

### As built: F3 - tables and "Knock first" (2026-12-20, branch `worktree-agent-a0baea62e45262ca1`, PR #1113)

The design is "Tables" above; this is how it was built and where it differs. F1 and F2 above still hold at a table.

**Data and writes.** `online_table` (scope = the hall's, "Table n+1" of the day, name ≤ 40 characters or empty,
`knock_first`, `empty_since`, `called_back_at`, `closed_at`) and `online_table_seat` (`sitting` / `knocking` / `visiting` - a
host, `h:{publicId}`). Messages `OpenOnlineTable`, `JoinOnlineTable`, `AnswerTableKnock`, `LeaveOnlineTable`,
`VisitOnlineTable` (visit / leave), `CallTablesBack`, `TidyOnlineTables` - all `SerializedByLock` on `LoungeLock` (the
caps of 25 tables and 8 seats are counted under it until the commit, `LoungeTablesTest`). Writes: `LoungeTableWrites`.
One table per person: opening or joining another leaves the old one. A ban and a take-out delete the person's seats
(`TakePersonOutOfVenueHandler`); somebody who starts solving keeps the row, it only stops counting (the read rule below)
until the tidy; the daily prune (`PruneOnlineMessagesHandler`) deletes old tables, their seats by the foreign key.

**The one rule of reading** is `LoungeTables` (its docblock): a seat counts while its person may be in the lounge now -
not solving (`stillSolvingAmong()`, the 60 s before a start included), not taken since before a round of theirs began,
and their page beats (62 s) - a knock for 60 s. A table is open until the earliest of: closed by a write, 2 min after it
became empty, 30 s after "Call tables back", 5 min before the next round of the event (a round overdue by 15 min no longer
counts), the lounge's end; every close but the empty one shows a 30 s countdown first (`closesAtMs`, `countdownFromMs`).
**No cron**: the venue answer carries a fingerprint of what is due, and whoever reads it first dispatches
`TidyOnlineTables` (`LoungeTablesTidy`, claimed like the lapses before the work, so 150 pages tidy once, and given back
when the work fails, so the next read tries again), queues taking whoever no longer counts out of the table's video room
(`LoungeRemoval::fromTables(queued: true)` → `RemoveFromLoungeTables` on `async`: up to 25 × 8 RealtimeKit calls never
wait in a phone's read - until the worker ran, the read rule already left them out of every page's voices and of the key)
and signals the venue. Solving again (an undo or "Keep puzzling" in the events POST, `LoungeSolvingAgain`) queues it
too: the solve's request never waits on RealtimeKit, and the read rule already leaves a solver out. After a person's
own act in the lounge (a host's Leave or Close, somebody leaving or moving) the same message runs at once (`sync`): an
old key must not keep hearing the table once its pages no longer show that person. A failed deletion is retried either
way (`RetryLiveVideoRemoval` on `async`). The worker of a queued removal leaves in the room whoever sits at that table
again by then. A live-video ban (`BanFromLiveVideo`) takes the person off every table and knock through
`LeaveOnlineTable` per lounge day (its `LoungeLock` - seats are written under it only; a table left empty closes or
counts down as on any leave).

**No flooding** (2026-12-21): only tables somebody sits at count toward the 25 (`LoungeTables::countingTowardsTheCap()`,
the open write and `tablesOpenable` alike) - an empty table waiting its 2 minutes holds none; a table its opener leaves
within 60 s of opening it, with nobody else sitting or knocking, closes at once (`closesAsItsOpenerLeaves()`, in
`LoungeTableWrites::leaveOthers()` - also when they open or join another). The worker (`RemoveFromLoungeTables`) empties
the room of every closed table (whoever queued it: the tidy, the opener's leave, a host's Close) and then forgets its
`live_video_room` row (`ForgetLiveVideoRoom`, members cascade) - only when every deletion succeeded, a failed one keeps
the row for its retry and the 7-day prune. The RealtimeKit meeting is not ended: it bills only participants' minutes and
nobody is left in it. Hosts get **Close** per table on the moderation page (`close_table` act → `CloseOnlineTable`,
logged): it closes at once, its pages see it closed and go back to the hall - nothing else, no reason, nobody named.

**A block counts both ways at a table** (in the hall it is one way: the blocker never sees the blocked). Whom the viewer
blocked and who blocked them (`GetOnlinePeople::relationsOf()` `blockers`, read in the same statement as the blocks) is
left out of a table's seats, knocks, voices, cameras, the table mates `people` meets and the table's chat. The two never
sit together, and nothing tells a block apart from what happens anyway: such a table is not listed to the viewer at all
(a listed table of two that refuses would hint at a hidden third) unless they sit or knock there themselves (a block made
while both sat there: the table stays, the other is gone from it for them); sitting down or knocking there is answered as
at a closed table (`table_gone`); letting in a knocker blocked either way by somebody sitting there (a block made since the
knock) does not seat them - the knock goes, as a "Not now" ("Not this time" to them, a knock that went to whoever
answered), never a "full" at a table that is not. A block made while both sit there also takes back the other's lines
the page already shows: the table chat's `deleted` lists them (`GetLoungeMessages::forViewer()` with `since`, the same
statement, only lines since the viewer's seat), so they go as a host's deleted line goes. A lounge Block
(`compete_lounge_block`) signals the chat of the line's table and of the blocker's own table (a hall line while both
sit together) and the venue at once (`CompeteLoungeBlockControllerTest`), so the pages there read again and let go;
a block made elsewhere on the site is taken at the table's next read (walked 2026-12-21: gone 0.9 s after that read).

**Answers.** `…/venue`: `lounge.tables` (refs `{id, number, name, knock, seats, knocks, hosts, closesAtMs, countdownFromMs}`
- ids only, never a name; a table with somebody the viewer blocked or who blocked them is not listed, at their own table
that person is left out of `seats` and `knocks` by seat player, `PrivateProfileAccess` masks by `people` as everywhere), `tablesOpenable`, `maxTables`,
`maxSeats`, and `me.table` = `{id, status, knocks, voices, cameras, seats, moderator}` (`LoungeVenue::tableOf()`).
`POST /api/compete/{token}/lounge/table` (open / join / answer / leave; refusals 200 `{done: false, refused}`),
`POST …/lounge/table/video-token` (`ApiTableVideoTokenController`: only for whom the read rule seats there, read fresh,
asked again after the key was made; `not_at_table` 409), the table's chat = `GET/POST …/lounge?table=` (channel `lounge`,
scope `table:{id}`, only for who sits there; signal `online.table` `{table}`). **A newcomer reads only what was written
since they sat down** (Jan, 2026-12-21: like walking up to a table in a room) - `LoungeTables::seatedSince()` (the seat's
`since`: sat down, let in, or taken anew after leaving) bounds the read (`GetLoungeMessages::forViewer($since)`), so
neither earlier lines nor those of somebody who left before are theirs. **The cut is by whole seconds, inclusive**
(`received_at >= since`, both `timestamp(0)`): a line written in the same second just before somebody sits down is
theirs too - on purpose, the cheap side (the line was said as they walked up); an exact cut would need a sequence
number on the seat (`scope_seq` at sitting down), a column and migration of its own, not worth it for one second. Hosts
on the moderation page keep the whole table's chat (moderation).

**Voices at a table are not `*`** (the design said so): the room's default is `h:*` (the hosts) until the page's first
read tells whom of the table this viewer hears and sees (`me.table.voices` / `cameras`), so somebody who blocked another
never hears them, not even for a moment. A table camera is shown only while that person's lounge camera is shown in the
hall answer (F2's rule).

**The page** (`assets/online/lounge_tables.js`, inside the lounge card - F1/F2 built no Lounge / Results / Chat tabs, so
the design's phone tab "Tables" is a section of the card, also in the apps' web views): the list (Join / Knock / Full),
"Open a table" (name, Knock first), one's own table (knocks with Let in / Not now, Sit down, the table's microphone,
Leave, its chat), all text by `textContent`. **The video moves only on the person's own tap** (Open, Join, Sit down after
being let in); `compete_video_runtime.js` then joins `table:{id}` instead of the hall (`tableOf(plan)`) and back. **The
round's camera always wins**: while the page publishes for the round (`plan.publish`) it stays in the hall and no table key
is asked. A refused key is never asked again for that tap; a table room that ends (the table closed) goes back to the hall
silently and reads the venue at once. "A moderator is here" comes from the room itself (`tableModerators`) before any read,
and from `me.table.moderator`. A countdown counts down by itself (1 s tick only while it stands). Video down
(`unreachable`), chat-only days and a round's camera = the table is a chat (no microphone; "No video now - the table is a
chat"). A page's own act reads the venue at once (`PacedReader.readAtOnce()`); everybody else on the signal (spread).

**Hosts** (`online_moderation`): the Tables card (name escaped, seats by name, knocking, "A moderator is here", "closing"
only during a countdown), Visit / Leave the table (`visit_table` / `leave_table` acts, logged), "Call tables back"
(`call_tables_back`), and while visiting the table's chat with the host's own line (`host_message` with `table_id`) and
Delete. `assets/controllers/online_table_visit_controller.js` (lazy, outside the redrawn lists, only where the host can
listen - `canListen`) joins the room as a moderator with `voices: ['*']`, plays it, shows its cameras and has a
microphone; closing the page sends `leave_table` by `sendBeacon`.

**Cost** (statements per request, `LoungeVenueQueryCountTest`): a cold venue build +1 without tables, +2 with one (tables,
seats); a warm venue read unchanged (a seated viewer adds 0); `…/lounge?table=` = the hall chat + 2 (warm 12 vs 10);
`people` of a seated viewer +0 warm, +1 cold (the shared tables read; the table mates come from the cached venue it
already reads - pinned); the moderation page + the tables read for the visit and one chat statement while visiting. No new
polling: the tables ride on the venue's paced reads and signals; the table chat reads only on its own signal (and the
20 s pace without a stream). Since the blocks both ways (2026-12-21) a cold venue build and the warm venue and `people`
reads are one statement cheaper: who blocked the viewer comes with the viewer's relations, not a read of its own.
`GetLoungeMessages::writersOf()` (every `people` build) is a UNION of indexed arms - the hall's lines and each table's
lines by `online_message_scope_seq`, the tables by `online_table_scope`. EXPLAIN ANALYZE on a seeded big day (808,000
lounge lines in the database, 3,000 in the hall of the day, 25 tables × 200 lines, 150 people): the former
`scope = :scope OR scope IN (…)` was a Seq Scan of every lounge line, 139 ms and 28,000 buffers; the UNION reads only the
day's 8,000 lines by index, 9 ms.

**Walk** (2026-12-20, real RealtimeKit dev app, 3 participants + the host, Selenium Chromium with fake devices, own
Mercure hub; screenshots in the session's scratchpad): Open → own table 0.35-1.2 s, others see it 0.2-0.6 s later;
knock seen by the table 2.1-2.6 s (the signal's spread); Let in → the knock gone on the host's page 0.35 s (before the
fix 0.7-5 s, and a second tap on the gone knock was refused), the knocker may sit 0.5-0.9 s; Sit down → at the table at
once, its key and room join behind it; Not now → gone on the knocker's page 1.2-1.7 s. Visit → "Joining the table…" 0.8 s,
"A moderator is here" on both seated pages' own card 1.8 s (3.2-4.3 s on a slower run); the table's row in the list says
it to everybody in the lounge (`hosts`), the own-card note only to who sits there; host tab closed → the note gone
2.7-2.9 s. Table chat line on the other seated page 0.8-2.3 s, the host's 2.7-3.5 s; nobody else sees it.
Call tables back → "Closes in 28 s" 2.4 s after the tap, counting each second, the table gone 30-31.5 s, back in the hall
(own microphone, camera button) within 1.5-4.5 s more. A device whose video is blocked: "No video now - the table is a
chat", no microphone, its chat read by the other 0.8 s. A lounge camera that sits down leaves the hall's tiles 1 s after
Open; the table's other people see it after ~9 s (F2's camera rule). **Sound, measured by `getStats()`**: the table's room
connected 2.5-3.6 s after Open / Join ("Moving to Table 1 · …" meanwhile); the table microphone sends 0.5 s after its tap,
the other seated page receives it 1.6 s after the tap (~12 kbit/s); a page in the hall and the host's page (not visiting)
receive 0 bytes. A table of three (after the `people` fix below): the one seated first hears a newcomer 2.6 s after
the newcomer's tap, a third person hears an open microphone 2.1 s after their own join, both others hear the third 0.5-2.1 s
after their tap; a lounge camera turned on at the table reaches the table's others after ~8 s (F2's camera rule, in TODO). "Start in 10 s" for a seated person's round: the other seated page stops receiving them 1.4-4.2 s after
the press (before GO), their seat leaves the list within 2.5-4.6 s, and they send nothing afterwards.
Fixed after the walk: own acts read at once, a close says nothing by itself, "closing" only during the countdown;
**`people` gives the others at the viewer's own table their video id** (`OnlinePeople::loungeMetBy()` - without it the
table's room played nobody: two re-walks measured 0 bytes at a table of two; the first audio run heard 13.8 kbit/s, its
cause not confirmed - the two may have been met another way; a mate who solved the round in advance keeps the id without
a camera, and the table's key refuses whom the hall keeps out of its video, `ApiTableVideoTokenControllerTest`); the page says "Moving to …" while the table's room joins, never
"No video now" (`loungeStatus().videoRole`); a table's end (closed) reads the venue by the spread signal (every seated
page at once), a refused key at once.

**Left out** (docs/TODO.md): Report / Hide on table lines and knock names, the device's own hidden set at tables, a visit
on a day without live video (the visit card stands under `canListen`), the phone tab row, applause and the log's page.

- Tests: `LoungeTablesTest` (caps under the lock until the commit, knock, close rules, tidy, solving again), the
  Blocklist / PrivateProfile / HtmlEscaping canaries (a table's seats, knocks, chat, the moderation list), 
  `LoungeVenueQueryCountTest`, `SerializedByLockMessagesTest`, `OnlineModerationControllerTest` ("closing"),
  `ApiLoungeControllerTest::testPeopleNameTheOthersAtTheViewersTable`, `ApiTableVideoTokenControllerTest` (only who sits
  there; never more open than the hall),
  `tests/online-lounge-panel-harness.mjs` (9 F3 scenarios), `tests/online-compete-video-harness.mjs` (a table is a room
  of its own; the round's camera wins), `CompeteTextsTest` (the panel's own `lounge_*.js` parts).

## 5. Part H - unofficial results

Somebody who did not take part live: a time for the record, beside the ranking and never in it.

### Who sees what

- **Everybody**, on the round's results page after the official ones: "Unofficial results", sorted by time, **no
  places**, a line what it means. Also on the board's full list once the round is published.
- **Hosts**: a section of the results desk (`results_desk`) - Add (name or somebody from the list, time or pieces, note),
  waiting ones with Accept / Refuse / Correct, take out.
- **The absent participant**: "Send your time" on their personal link and on the venue's page `/play/{slug}`, after the
  round's end. The second way is the usual one: passcode + name, as at check-in. The
  venue's page offers it also on days without an event.

### Steps of the absent one

Which round (those that ended and that they have no result in) → time, or "not finished" with the pieces → optional photo
and a note to the hosts → "Sent. The organiser will check it." They can change it until it is accepted. The answer is
seen on the same page; a signed-in player also gets a notification.

### Rules

- Open from the round's end for 14 days ("Allow late times" + its days in the Online timing settings, No = 0 days -
  whether check-in is open does not matter, "As built: late times"). Before the end nothing is
  offered and nothing is said about the round - the puzzle may still be secret to others.
- One per person and round. Somebody with an official result or a finish in the round cannot send one. A name nobody has
  on the list may send (the passcode is the ticket), marked "not on the list" for the host. Limits as at check-in.
- A pair or team sends one, with all names.
- The host may turn an accepted one into an official result only by entering it on the desk as any result - a separate,
  deliberate step. There is no button that does it by itself. (A checked solve in advance is part J.)
- It never reaches places, qualification, leagues, the ranking (K), statistics, ratings or the profile. The person may
  add the time to their profile by the normal form; the sent page links it.

### Export, privacy

- `results_desk_export`: Excel gets a second sheet "Unofficial results"; CSV gets the rows at the end with an empty place
  and a last column "Unofficial". Both only when there are some, so every other export stays byte for byte what it is.
- Public rows follow the official ones: private players masked, blocked left out (`OfficialEntrantsView` rules), shown
  only with the published round, hidden for drafts. The photo and the note are for hosts only.

### Data, messages, files

- `round_unofficial_result` (round, participant?, player?, names, seconds or pieces, missing pieces?, note, photo,
  `source` host / sent, `status` waiting / accepted / refused, decided by, at). **Its own table on purpose**: every reader
  of official results - ranking, standings, leagues, displays, API - stays as it is.
- `AddUnofficialResult`, `SendUnofficialResult`, `AnswerUnofficialResult`, `RemoveUnofficialResult`, under
  `CompetitionParticipantsLock` (they look at participants and official results).
- Branch `venue-extras` with part I. Owns these files, the desk's section, the exporter's addition, the results page's
  section. Needs only part A (the venue's page) and nothing of the video.

**Offline / video / platforms:** a plain form; the same on web and apps.
**Tests:** `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`, `SecretPuzzleRoutesTest`,
`HtmlEscapingCanaryTest`; places and standings unchanged with and without; export unchanged without.
**Built last:** sending it in (the host adds by hand), the photo. **Never:** the host's way.

### As built (2026-12-18, branch `venue-extras-unofficial`)

- **Data**: `round_unofficial_result` (`RoundUnofficialResult`: names jsonb ≤ 8 × 100 characters, seconds **or** pieces,
  missing pieces, note ≤ 500, photo `private/unofficial-results/<round>/<hex>.jpg`, `source` host / sent, `status`
  waiting / accepted / refused, `on_the_list`, `sender_key_hash` = sha256 of the guest browser's key, decided by / at).
  `online_round.unofficial_days` (0..90, 0 = off) - a row of the round's Online timing settings
  (`online_rounds/_setting_unofficial_days.html.twig`). **Off by default** (column default 0: no existing round opens by
  the deploy); a round turned on while its organisation has a venue gets `OnlineRound::VENUE_UNOFFICIAL_DAYS` = 14
  (`EnableOnlineRoundHandler`, beside "publishes itself") - Jan, 2026-12-18.
- **The window** is one rule, `UnofficialResultWindow`: from the round's end (`RoundClock`: the stop or the time limit) for
  its days; a clock that never ran has no end. Asked by `GetUnofficialResultRounds` (the venue's list) and the handler.
- **Messages**: `SendUnofficialResult` is `HandledOutsideTransaction` (the shape of `AddEventPhoto`): the photo is checked,
  made a plain JPEG and stored **without the participants lock and without a transaction**, then `RecordUnofficialResult`
  (under `CompetitionParticipantsLock`, its own transaction) checks every rule and writes the row; when that throws (a
  refusal, a failed commit) the object is deleted again. `RecordUnofficialResult`: venue + passcode = the ticket; public
  event of the venue's organisation; names, a result that fits the round; "mine" = the same account, or the same browser
  key on a row of no account or of the account signed in (a key never reaches another account's row - `ofSender()` the
  same), changed until accepted - `AlreadyAccepted`; a guest's row sent again by the same browser signed in becomes the
  account's (`becomeTheSendersOwn()`: the bell and account deletion reach it); another row with an equal name
  (`VenueNameMatcher` keys) or the same account = `AlreadySent` - **a refused row holds no name**; a result or a Finished /
  time-up tap of the account's own participant or of an exactly matching name = `HasResult`. `AddUnofficialResult` (host;
  from the list = that participant's name + account, typed = never an account; accepted at once), `AnswerUnofficialResult`
  (Accept / Refuse / Correct = the host's numbers + accepted; **Accept and Correct check again** the names against the
  other rows and that nobody of it got an official result or a finish since - `official_result_since`, the host refuses or
  leaves it; **Refuse deletes the photo** after the commit; a signed-in sender gets `UnofficialResultAccepted` /
  `Refused` on a change - bell + push, leads to `unofficial_result_of_round` → the venue's send page),
  `RemoveUnofficialResult` (under the participants lock: Add, Answer, Remove, Record). Refusals = `UnofficialResultRefused`
  with `UnofficialResultRefusal` (one translated line each). Nothing here writes an official result.
- **Send your time**: `online_venue_send_time` (`/en/play/{slug}/send-your-time`, cs `/hrat/{slug}/poslat-cas`): rounds
  that take one now (names only, never a puzzle), the passcode (`OnlineVenueAttempts`), the name (a signed-in player is
  themselves, partners typed), time or "did not finish" + pieces, optional photo (checked on the page before anything is
  dispatched and again before storing, `UnofficialResultPhotos::isAcceptable()`: `FinishedPuzzlePhoto` = the site's
  types and size - no SVG, no PDF -, at most `MAX_PIXELS` 210 Mpx read from the header by `pingImage()`; a failed upload
  is refused too, never saved without it - 422 on the photo), a note; Turnstile for guests (the venue's
  action), the venue's stateless CSRF id. 303 to `?sent=1`, a refusal = 422. The browser keeps `msp_unofficial` (venue
  paths, 60 days, redacted like the venue's cookies); "What you sent" lists this browser's / account's rows of the
  organisation's public events with their status and "Change" while not accepted. The venue's pages link it
  (`_send_time_link.html.twig` in `_head`) only while a round takes one - the check-in form as a small grey link under
  the form (`send_link_below` / `send_link_quiet`, 2026-12-21: the coloured link above the form read as the way in).
  Native: a form route (no pull-to-refresh).
- **Public**: `round_results/_unofficial.html.twig` after the official ranking and before the time-lapses - "Unofficial
  results", no place column, sorted by time then pieces; only accepted rows of a **published** round; nothing at all (no
  statement: `GetEditionRounds` carries `has_unofficial_results`) otherwise. `GetUnofficialRoundResults::publicOfRound()`:
  blocked players left out (`HiddenPlayers`), a private player masked (`PrivateProfileAccess`: nothing of the profile; a
  host's row keeps the organiser's name like `OfficialEntrantsView`, a row the player sent shows "Hidden Puzzler"),
  drafts: the round page's own rule. Photo and note are hosts only.
- **Hosts**: the results desk's section (`unofficial_results/_desk_section.html.twig`, `#unofficial-results`): the window
  (its end in the round's own zone, named - `zoned_datetime()`, as the send-your-time page says it; 2026-12-23),
  every row (waiting first) with source, "not on the list", the photo (presigned 15 min), the note, Accept / Refuse /
  Correct / Remove, and Add (from the list = people of the round without a result, or a typed name). Rounds with online
  timing only.
- **Export**: XLSX a second sheet "Unofficial results"; CSV the rows at the end in the same columns, no place, a last
  column "Unofficial" - both only with accepted rows, otherwise byte for byte as before.
- **Account deletion**: rows the player sent are deleted with their photo; rows a host added stay, without the account.
- **Retention** (Jan, 2026-12-18): rows and their photos go `GetUnofficialRoundResults::RETENTION_DAYS` = 90 days after
  the round's window closed (`UnofficialResultWindow::closingMoment()`: the end + its days, 0 days = the end; a round
  without an end - never run, Reset - counts from the row's last change). Daily `myspeedpuzzling:prune-unofficial-results`
  (`PruneUnofficialResults`, outside a transaction → `DeleteUnofficialResults`), which also sweeps every object under
  `private/unofficial-results/` older than 24 h that no row references (`GetStoredFileReferences` knows
  `round_unofficial_result.photo_path`): rows gone with their round or event by the database cascade, a send whose
  process died after the upload, a failed best-effort delete.
  **Accepted rows are kept like official results** (Jan, 2026-12-20): `expiredIds()` takes only rows never accepted
  (waiting or refused); an accepted row past the 90 days keeps what the public results show - names, time or pieces, the
  round, the player link, who decided and "on the list" - and loses the photo (object deleted after the commit), the
  note and the browser key (`keptToTrimIds()` → `KeepUnofficialResultsLikeOfficialOnes` →
  `RoundUnofficialResult::keepOnlyWhatIsPublic()`; the prune's answer counts `kept`). The privacy table has two rows for
  it in all 6 locales; account deletion still takes the rows a player sent.
- **The deadline** on the send page is said in the round's zone, named (`zoned_datetime()`, `_send_time_until.html.twig`,
  `UnofficialResultRound::$timezone` from `RoundTimezone`), with the visitor's own time beside it when it differs
  (`event_local_time_controller.js` on the page root, as on the join link's "You're in") - never the server's Prague time.
- Tests: `UnofficialResultsHandlersTest`, `UnofficialResultsPagesTest`, the Blocklist / PrivateProfile / Draft /
  HtmlEscaping canaries (`UnofficialResultsScene`).

**Decided (Jan, 2026-12-18)**: "Send your time" on the personal link - yes, later with part B; unofficial results on the
board's full list - later; hosts adding one for a round without online timing - no; a private signed-in sender reaches
the hosts under their profile name - kept (docs/TODO.md "Online venue - unofficial results").

### As built: late times (2026-12-23, branch `online-late-times-own-switch`)

Design: "Time's up: extra time, and late times on their own switch", Part 1 + Jan's decisions (2026-12-23): late times
stay per round, and **closing check-in stops only new arrivals**.

- **The switch**: the round's Online timing settings line is "Late times" with **"Allow late times"** (a switch,
  `OnlineRoundSettingsFormData::$allowsLateTimes`) and, while on, "For how many days after the round" (1-90). Stored in
  `online_round.unofficial_days` as before - **No = 0**, one mapping `OnlineRoundSettingsFormData::lateTimeDays()` used
  by the round's page and the season page (`series_online_timing`, the same two fields under "More"). No new column,
  no migration, the same defaults: a venue's new round 14 days, otherwise off. While No the days field is hidden, never
  disabled (`online_round_settings_controller.js`; it keeps a valid number, 14 by default, so Yes never starts at 0).
  An unticked switch sends nothing, so the form also posts `lateTimesSwitchShown`: a page opened before the deploy
  (days alone, 0 = off) is read as before by a `PRE_SUBMIT` listener of `OnlineRoundSettingsFormType`, never turning
  late times off on its next save. Copies, the season, the online evening and the wizard carry `unofficial_days` as before. The internal API's
  `PutRoundOnlineTimingController` carries no days and stays as it is.
- **Check-in closed** (`online_venue.is_open` false) no longer refuses a late time: `OnlineVenueAttempts::attemptLateTime()`
  (the send page) never asks whether check-in is open, and `RecordUnofficialResultHandler` checks the passcode alone.
  A wrong passcode there always counts among the wrong ones (the same limits as an open door). The passcode is still the
  ticket and an accounts-only door still wants a signed-in sender (`account_required`). Check-in itself is unchanged:
  `attempt()` / `attemptDoor()` still refuse everybody while closed. The hosts' check-in card says "Closed: nobody new
  can check in. Late times follow each round's setting."
- **Off** (0 days, or no round in its window): no "Not there live? Send your time" link on the venue's pages (it already
  asked `GetUnofficialResultRounds`, `unofficial_days > 0`), the send page says "No round takes times right now." A wrong
  passcode on the send page reads `unofficial_results.refusal.door` ("The passcode is wrong. Check it and try again.") -
  the check-in's `online_venue.error.door` keeps its "or check-in is not open yet".
- Tests: `UnofficialResultsHandlersTest::testAClosedCheckInStillTakesLateTimesAndTheRoundsSwitchDecides`,
  `UnofficialResultsPagesTest::testALateTimeComesWithCheckInClosedAndANewCheckInDoesNot`,
  `OnlineVenueAttemptsTest::testALateTimeIgnoresAClosedCheckInAndAGuesserThereStillWaits`,
  `OnlineRoundSettingsControllerTest::testTheLateTimesSwitchIsSavedAsItsDays`.

## 6. Part I - giveaways

### Who sees what

- **Hosts**: `online_giveaways`, `/en/online-competitions/{competitionId}/giveaways`, linked from Moderation and from the
  event's menu. Any number of giveaways per event.
- **Everybody**: "Giveaways" on the round's results page and on the event page: the prize, the winner's name as the
  official results show it. No prize value, no address.
- **The winner**: a card on the personal link ("You won! Choose your prize"), the venue's page, and the results page
  (signed-in player: choose right there; guest: "Is it you? Choose on your personal link").
- In the lounge the draw can be shown on the stage: the names roll for 3 s and stop at the one the server already drew.

### Steps

1. The host types a title and the prizes: name, number of pieces, optional picture. One prize or several to choose from.
2. Who can win: **everybody who came** (default), everybody who finished, everybody on the list, unofficial ones too or
   not. The page shows how many that is. Hosts are never in. Single names can be taken out.
3. How many winners → **Draw**. The server draws with `random_int` under a lock and stores the order, the number of
   people in the draw and the time. Nobody can draw again unseen: "Draw another one instead" (not here, already won)
   marks the first as replaced and stays in the history.
4. One prize = it is theirs. Several = winners choose **in the order of the draw**, each among what is left. The next one
   can choose as soon as the earlier ones have; the host can choose for somebody ("told us by e-mail") or skip ahead.
5. The host sees the list: winner, prize, chosen when, and the contact the event has anyway. Excel with the results: a
   sheet "Giveaways".

### Rules

- A pair or team wins as single people; the pool holds people, each once, also with several entries.
- Two winners tapping the last piece at once: the lock gives it to one, the other sees what is left.
- Same person twice in one event: not by default, a tick allows it.
- **Postal addresses are never asked for.** The organiser has them from their own ticketing.
- A winner without an account chooses through the personal link. A lost link: check in again at the venue, or the host
  chooses.
- A private winner is masked in public, the hosts see the name. A blocked one is left out for the viewer.
- The organiser runs the giveaway: the page says "A giveaway by {organisation}". Apple's rules want the sponsor and the
  rules shown and a sentence that Apple is not involved; that sentence stands on the winner's card in the iOS app. Check
  guideline 5.3 once more before shipping.

### Data, messages, files

- `online_giveaway`, `online_giveaway_prize` (name, count, picture), `online_giveaway_winner` (giveaway, participant,
  order, prize?, chosen at, chosen by, replaced at).
- `SaveOnlineGiveaway`, `DrawOnlineGiveaway`, `ReplaceGiveawayWinner`, `ChooseGiveawayPrize`, `RemoveOnlineGiveaway`.
- Branch `venue-extras`. Nothing depends on video. Offline: choosing needs the network and says so.

**Tests:** pool rules, parallel choices, replaced winners, the canaries for names, escaping of prize names, nothing for
drafts. **Built last:** the rolling names on the stage, pictures, choosing on the results page (the personal link stays).
**Never:** draw, winners with the results, choice.

### As built: I (2026-12-19, branch `worktree-agent-a957cbf98bcdc6f5a`)

- **Data**: `online_giveaway` (event-level: `competition_id` cascades, title ≤ 120, `pool`, `repeat_winners`,
  `excluded_participant_ids` jsonb, `removed_at`), `online_giveaway_prize` (label ≤ 100, pieces 1..999, ≤ 20 per giveaway, position; no
  picture yet), `online_giveaway_winner` (participant, `draw_order`, `turn`, the **sorted `pool` jsonb + `pool_size` +
  `pick`** of that draw, drawn by / at, `prize_id` (no cascade: a held prize is never deleted - `prize_in_use`), chosen
  at, `choice` draw / winner / host, skipped at, `replaces_id`, replaced by / at). Migration generated by diff.
- **Who may win** = one rule, `OnlineGiveawayPoolRule` over `GetOnlineGiveawayPool` (one statement): *came* = checked in
  at the venue or an `online_entry` of their own / team entry; *finished* = an official result; *unofficial too* =
  finished or an accepted `round_unofficial_result` of their row (a sender not on the list has no row and is never drawn -
  hosts add them to the list first; Jan, 2026-12-19); *on the list* = every going row. Always out: hosts (the event's / series' / organisation's creators and
  maintainers), anybody with an active `LiveVideoBan` of any of their rows or their player (Jan, 2026-12-19: a ban = out of the
  giveaways too), names a host took out, everybody drawn in this giveaway (replaced
  ones too), a winner of another giveaway of the event unless "may win again" is ticked; withdrawn and waitlisted rows
  (`CompetitionParticipantGoing`). A pair/team member came when the team's phone did (only the captain has the entry). One person = one player: the lowest row id stands
  for them, and what any of their going rows did counts (came / finished / unofficial). The page shows each pool's count.
- **The draw** (`DrawOnlineGiveaway`, `SerializedByLock` on the event's participants lock): `random_int` over the sorted
  pool, one winner after another (each from who is left), every winner row stores its pool, size and pick.
  `OnlineGiveawayWinner::isDrawnFromItsPool()` shows that the stored pool, pick and winner agree - it is no proof of
  fairness: the randomness is `random_int` (a CSPRNG) under the lock, and every draw stays a row (replaced ones too). More winners than pieces left = `too_few_pieces`, than people
  = `too_few_people`. One prize = given at once (`choice = draw`).
- **Choosing** (`ChooseGiveawayPrize`, same lock): winners choose in turn order (`OnlineGiveawayTurns`); a host may
  choose for the winner whose turn it is or skip it (`skip_turn`; a skipped winner may still choose later). Under the lock
  the last piece goes to one: the other gets `gone`. `ReplaceGiveawayWinner` draws a new one from the giveaway's pool now,
  who takes the replaced one's **turn** and, when it had one, its prize (a replaced row holds no piece); the replaced row
  stays as history. **A winner out since the draw** (row taken off the list, waitlisted, kept out of the venue -
  `GetOnlineGiveawayPool::outOfGiveaways()`) chooses nothing: `out` for the link and for a host, no card on the link, the
  hosts' row says "Draw another one instead" (a prize already chosen stays theirs). Remove = deleted while
  nobody was drawn, else `removed_at` (history kept, nothing public). **Deleting a participant row deletes their wins**
  (`online_giveaway_winner.participant_id` cascades - Jan, 2026-12-19: kept; the sheet's removal is a soft delete, so
  this happens only with a hard delete or the event's own deletion).
- **Hosts' page** `online_giveaways` (`/en/online-competitions/{competitionId}/giveaways`, `ONLINE_ROUNDS_MANAGE`,
  no-store, noindex), linked from the event's **More** tab, the lounge's Moderation page (one include,
  `online_giveaways/_moderation_link.html.twig`) and the control room. Forms
  answer 303 with a flash (also a stale CSRF token), anchors `#giveaway-<id>`; winner rows show the e-mail (mailto) for
  the hosts only. **Spreadsheet**: XLSX of a round's results gets a last sheet "Giveaways" of the event
  (`OnlineGiveawayExportRows`; CSV unchanged).
- **Winner card** on the personal link: panel `assets/online/winner_panel.js` (texts `compete/panels/_winner_texts.html.twig`,
  styles `.compete-winner` in `compete.scss`, `--compete-*` only), `GET/POST /api/compete/{token}/giveaways` (own wins
  only, refusals answer 200 `{chosen:false, refused}`; the data-free `online.giveaway` signal on the stopwatch topics of
  the event's rounds around now after every draw / choice / replace - `OnlineGiveawaySignal` - and the panel reads again
  through `paced_reader.js`). One request at a time, offline = "Choosing needs the network", preview = nothing sent. "A giveaway by
  {organisation}" always; the Apple sentence only on the iOS app (`is_ios() and is_native_app()`). The venue's welcome
  back page says "You won N giveaways - choose" (`online_giveaway_choices_waiting()`). The apps' bundled path configuration copies
  know the new API address (mobile-apps CHANGELOG 1.3.0; the server's rules reach every installed version anyway).
- **Public**: `online_giveaways/_public.html.twig` on the event / edition page and every round results page of the event
  (`has_giveaways` rides on `GetCompetitionEvents::byId`, zero statements without any), `GetPublicOnlineGiveaways`:
  `IsCompetitionPubliclyVisible`, `HiddenPlayers` (a blocked winner left out), a private winner keeps the event's name
  without a profile link (as official results), no e-mail, never a value or address.
- **Tests**: `tests/OnlineGiveaways/` (handlers through the bus, the pool rule, pages + API + export), harness
  `online-winner-panel-harness.mjs`, the CSS scenario in `online-round-screens-harness.mjs`, cases in the Blocklist /
  PrivateProfile / Draft / HtmlEscaping canaries (`OnlineGiveawaysScene`).
- **Not built yet** (docs/TODO.md): rolling names on the stage, prize pictures,
  unofficial senders not on the list, a live refresh of the hosts' page.

### As built: choosing on the results page (2026-12-23, branch `giveaway-choose-on-results-page`)

- **Who**: only a signed-in player, and only for a win of a row **proven to be theirs**
  (`CompetitionParticipant::isProvenToBeThePlayers()` - the bar for handing them the personal link; a name only picked
  from the list proves nothing). `OnlineGiveawayWins::ofPlayerInEvent()` = their wins of the event, keyed by giveaway,
  each with the row that won. A guest is not recognised here: the venue's cookies (`msp_venue*`) are scoped to the venue
  paths on purpose (they hold the personal-link token), so the results page never sees the check-in device - guests keep
  "Is it you? Choose your prize on your personal link."
- **Page**: `online_giveaways/_public.html.twig` with `choose_return` (only the round results page passes it, its own
  address): inside the giveaway's card "You won! Choose your prize" and one coral `btn-primary` per prize with a piece
  left (gone ones disabled), or "N winners drawn before you choose first"; the Apple sentence on the iOS app. Everybody
  else - visitors, other players - sees exactly the list as before; the winner's own row keeps "choosing a prize" until
  the choice. Texts are the winner card's (`compete.winner.*`), no new keys. The viewer's wins are read only for a
  signed-in viewer (`online_giveaway_viewer_wins()`), so an anonymous page runs no statement more and starts no session;
  a signed-in page is `private` already (the session).
- **POST** `online_giveaway_choose_on_results` (`/en/online-competitions/{competitionId}/giveaways/my-prize`; fields
  `winner`, `prize`, `return`, session CSRF `online_giveaway_choose`): the participant comes from the viewer's proven
  row, never from the form - somebody else's winner id is refused like an unknown one - then `ChooseGiveawayPrize` as the
  personal link does (same handler: turns, one choice, the last piece under the lock, `out`). Always 303 back to
  `return` (`ReturnUrl`, else `/events`) with a flash ("Your prize: …" / "That did not work…" / `gone`); the phones are
  told (`OnlineGiveawaySignal`). Plain Turbo Drive form - web and both apps.
- **Tests**: `OnlineGiveawayChooseOnResultsPageTest` (the winner chooses once; a visitor, a picked-name player and
  another winner with a valid form cannot; no session for visitors; a foreign return address is not followed).

### People who solved offline (2026-12-29, branch `online-solved-offline`)

A giveaway leaves them out unless the hosts tick "Also people who solved it offline" (`online_giveaway.include_offline`, off
also for giveaways that exist). It holds for every pool, also "Everybody on the list".

- **Who that is** (`GetOnlineGiveawayPool`, `offline_only`): an official result marked "Solved offline" (§7) and no round of
  the event taken part in live: nothing sent from their page while the round ran (`LiveOnlineEntry::tookPartCondition()`), no
  official result without the mark. Checking in or opening the personal link is not taking part. One round offline and one live = they were there, the draw takes them.
- Keyed on the released mark only, never on a recording: until the release such a person counts like anybody else, so the
  number tells nobody that a recording exists.
- One rule for the count and the draw (`OnlineGiveawayPoolRule::inPool()`). The hosts read "without 3 people who solved
  offline" beside the number.
- The tick shows only in an event with a round that could ever be solved in advance, or when it is on.

## 7. Part J - a solve recorded in advance

Somebody who cannot come solves the same puzzle before the event, with the clock and the camera of the compete page. A
host checks the recording. Accepted, it is an **official** result. Nobody but the hosts learns of it before the round is
over.

### Who sees what

- **Hosts** switch it on per round ("Can be solved offline", with an earliest day) and choose **who may** (Jan,
  2026-12-17):

  | Who may | What it means |
  |---|---|
  | People I choose (preset) | ticked at the personal links on the Online timing page |
  | Everybody who has the link | a private address of this round, `/{locale}/solve-ahead/{token}`, to send to whom the host likes; it can be renewed, the old one stops |
  | Everybody in the event | each participant sees the card on their personal link |

  The private address asks for the name. Every typed name waits for a host's yes, whatever it is (the answer never tells who
  is on the list); only somebody signed in whose own row is in the round goes straight on. So a recording always belongs to
  one participant. Beside the last two choices stands what they cost: "You check every
  recording yourself", and an optional limit of how many may start. Narrowing the choice later never takes away a run that
  has started.
- **The person who may** sees the card "Solve … offline" on their personal link. Anybody else sees
  nothing, also not that it exists.
- **Hosts** find recordings at `online_advance_runs`, `/en/online-rounds/{roundId}/advance`: to check, accepted (held until
  the end), solving right now, not sent, official, not accepted, does not count; and an in-app notification when one is sent.

### Steps

1. **Prepare**: the camera checks of the get-ready page, the rules in four sentences, "You have one try".
2. **Show the box**: the page gives a code of 4 characters. Write it on a paper, put it beside the closed box, take the
   picture. The code is new for each run and proves the day.
3. **Start**: 10 s countdown, the box is opened on camera. The clock is the server's start, shown as in a round.
4. **Solve**: big camera, clock, Done. No live results, no talk, no other people.
5. **Done** with the 10 s undo → "Check and send": the time, the photo, a note. Sent = "The organiser will check it. It
   counts after the event. Please keep the puzzle secret until then."
6. **The host** sees the time-lapse with the clock in it, the box picture with the code, the finish still, the gaps and
   the flags of the review (late report, camera away, page hidden). Accept / Refuse with a reason / Accept with a
   corrected time.
7. **After the round has ended** accepted ones become official results by themselves, before the round is published.

### The secret

- **The page never shows the puzzle.** The person holds the box; the page says "the puzzle you received for round 1". So
  no exception is made in `RoundPuzzlesVisibleNow` or `OnlineRoundPuzzle`, and a secret puzzle stays secret also for this
  link. Events that send no box cannot use part J.
- **A recording is no result until the round is over.** It lives in its own table. The board, counts, the public pages,
  the API, feeds, the profile, standings, displays and notifications read official results and find nothing. Hosts see it
  on this one page, not on the results desk; the desk only says "2 results come in after the end". The stage page says the same to the hosts beside the scenes Results
  and Winner: places may still move, so no winner is announced before the round has ended and the held results are in.
- The check runs against the clock of the round (ended, not the plan). A round that never ran: the host releases them by
  hand.
- The time-lapse cannot be watched by others and the photo cannot be shared before the same moment. The person's own
  download is open as soon as it is made (§11) - it is their video, with the sentence about the secret.
- To the profile it goes as in part B, at the moment it becomes an official result - never earlier, and hidden as long as the
  puzzle is secret.

### Rules and edge cases

- **One try.** Closing the page does not stop the clock; the same link goes on with it, as in a round. A run left without
  Done ends at the round's time limit (no limit: 12 hours). Another try only when a host gives it; the host sees every
  run, also the broken ones.
- Start and Done need the network once each. A Done without it keeps its moment and is "late" by the rule of venue.md; a
  host looks at it anyway. Pictures wait on the device and are sent later. Sending waits until all are there, or says
  what is missing.
- Started before the round's start, finished after: fine, the moment of the start counts.
- Comes on the day as well: the round's page says "You have solved this round already." They can be in the lounge, not in
  the round. A host may drop the recording and let them solve live only if the run has no Done.
- Not finished at the limit: pieces left, as in a round.
- Two devices: as in part C. No camera = no recording, no simple timer variant.
- Pairs and teams: one run per entry, all members are told it counts for the team. So nobody gets into such a pair or team by
  names typed at the venue's check-in: a host says yes, having read that whoever joins counts as having solved it, and only then
  does the new member learn of it (§9 "A solve recorded in advance").
- The same for somebody with a recording of their own who names partners for a new pair or team: a host's word, like every other
  doubt. Accepted (2026-12-20): "the organiser will confirm" for a free and clear name can therefore mean that this person solved
  ahead. Who wants to find out has to name them as their own partner, the hosts see every attempt, and the door limits the tries (§9).
- Guests: the same; the personal link is their key. The consent is the event's (camera, time-lapse); with the
  time-lapse switched off it cannot be used, because it **is** the evidence. The page says so before the start.
- Retention: the general 7 days for pictures would delete the evidence before the event. For these runs the days count
  **from the end of the round**: 7 for the pictures of the solve, 30 for the video, 365 for the box and the finish. A round
  that never ran: everything stays at least 30 days after its planned end, so that a host can still judge it and release it
  by hand. A round put off by more than 30 days without its date being changed can therefore lose its recordings before it
  runs: change the date (the hosts' page says so once the planned day is over). The privacy text and the consent say so.

### Video down, platforms

Needs no live video. Web, iOS and Android the same; the phone must stay awake on the page for hours (wake lock, charger
row): one full solve in each app before it is called done.

### Data, messages, files

- `online_round.advance_access` (off / chosen / link / everybody), its day, token and limit, `online_advance_permission`
  (round, participant, given by), `online_advance_request` (a name typed at the private address), `online_advance_run` (online
  entry, code, start and end moment, pieces, `status` prepared / running / sent / accepted / refused / dropped, decided by,
  reason, released at), `online_advance_event` (the run's taps and moments - never `online_entry_event`). Media are `OnlineEntryMedia` of the person's online entry with the run's key - the same key part G gives
  its chunks, so a Reset or the live run never mixes with it. **Every reader of an entry's media and events filters by
  run**; the branch lists them in a coverage test.
- `AllowSolvingInAdvance`, `PrepareAdvanceRun`, `StartAdvanceRun`, `RecordAdvanceRunEvents` (Done, its undo, the pieces),
  `SendAdvanceRun`, `DecideAdvanceRun`, `ReleaseAdvanceRuns` (queued at the round's end and by an accept after it). The last one writes through
  `RecordRoundResults` with the host who accepted as the acting player, and runs before `PublishOnlineRoundWhenDone`.
  `OnlineResultConfirmation::decide()` is not used: it wants a moment inside the round's own run.
- Branch `venue-recorded` owns `assets/online/advance_*.js`, the two pages, the handlers. Needs G (chunks, rendering) and
  the panel seam.

### Tests

A canary of its own, `AdvanceRunSecrecyTest`: with one accepted run and the round not over, its time, its person's
"finished" and the code appear in none of: board, people, public pages, event page, API v1, control room counts,
displays, feed, profile, notifications, exports. Plus `SecretPuzzleRoutesTest`, release order, a second try, network loss
at Done, retention from the round's end.

**Built last:** correcting the time, the note, teams, the notification (hosts look at the page). **If the time-lapse is
late**, the single pictures every few seconds with the clock beside them are enough for a host; then only G's chunks are
needed, not its rendering.

### As built (2026-12-20, branch `venue-recorded`)

Everything above, with the time-lapse switch of part G (`ONLINE_TIMELAPSE` + the own bucket) as its one condition: without
it the settings card, the person's page and the hosts' page say that the round cannot be solved in advance.

**The person.** Panel `advance_panel.js` on the personal link: a card while the round may be solved in advance, and from the
start on "You have solved this round already." The solve has a **page of its own** (`compete_advance`,
`/en/compete/{token}/advance/{roundId}`; `advance_run_controller.js`, pure steps in `assets/online/advance_flow.js`): the compete
page's controller knows one round and its clock, and an advance run has neither. Its API is
`/api/compete/{token}/advance/{roundId}` (GET, the state) `/prepare|start|events|media|send|first-try`. The page shows "the puzzle you received", never
a name or a picture.
- The code (4 characters, 30 min, a new one on the page) comes first, then the box picture has to have **arrived** before Start
  is taken. Start only while the round's clock waits; the start moment is the server's plus the 10 s countdown. The end is the
  round's limit, 12 h without one, fixed at the start.
- Done goes through the same rules as a live one (`OnlineFinishRule`, `OnlineLateReport`): a Done reported more than 15 s late
  keeps its moment and is flagged. The result is what the server reads from the events (`OnlineAdvanceOutcome`); Send carries
  no time. The cap of 5,000 events per run is doubled for what the result is made of (Done, its undo, the pieces, the box
  picture's arrival): noise can never shut them out.
- The wake lock is asked for once by the ticking clock and once more after the browser let it go (`ScreenWakeLock.keep()`);
  one the browser denied waits for a tap or for the page to come back.
- The cards are read again when the compete page opens, comes back or leaves the back/forward cache (GET
  `/api/compete/{token}/advance-cards/{_locale}`, its links in the page's language; whoever has no card gets the 404 of an unknown round).
- A run past its end without being sent is listed as "Not sent" when the page is read - no cron, nothing is stored.
- A second device with the same link sees the clock and Done and "Film with this device"; no pairing code, no partner rules.
- Pairs and teams: the run hangs on the captain's entry (`ClaimOnlineTeamCaptain` before the first one), every member sees it.

**The hosts.** `templates/online_advance/`: a settings card of its own on the round's Online timing settings (its own form,
so an open settings form never overwrites it), ticks at the personal links, the list, and one page per recording
(`online_advance_run`). The check works **without a video**: `advance_check_controller.js` fetches whole chunks, cuts the
pictures by the manifest and shows them with the time of the solve beside them, stretches without pictures marked; the video
stands above only when it was made. A decision carries the status the host saw (409 otherwise).
- **What the host must have looked at** is the server's list (`AdvanceRunEvidence`), not the phone's: no checked box picture
  (still being checked and failed are told apart; only a picture taken for the code on the page counts), a hole of 30 s or
  more (every hole over 15 s is on the timeline), fewer than 90 % of the pictures the length and the interval call for, a
  late Done, no finish picture. The page posts the looks it showed; `DecideAdvanceRun` refuses when there is one more by then.
- **Consent withdrawn** before the decision: the recording cannot be accepted and the host reads why; refusing stays possible.
  After an accept the result stands, as one of a live round does - only the pictures go.
- Refusing after the round has started leaves the person with nothing (no live solve, no other try): the page says so above
  the refuse form.
- Accept with another time or pieces; another try (also after a refusal); "let them solve it live" only without a Done.
- **Told by the bell**: `AdvanceRecordingSent` (a recording was sent) and `AdvanceSolveAsked` (a name waits) to every organiser of the
  event, one of each while unread per round, no name in it, never a push.
- Release: `OnlineRoundEndSafetyNet` queues `ReleaseAdvanceRuns` 2 minutes after the end of the running clock
  (an "End now" by mistake can still be reset; publishing by itself comes at 5), `PublishRoundResults` releases first when a
  host publishes earlier, an accept after the end asks for it at once. An official result already standing is never overwritten:
  the recording says "There is already another result" and can be tried again. By hand only for a round whose planned end
  has passed and whose clock never ran. A pair's or team's result is released as long as one member is left, also when the
  captain's account is gone. Every way of releasing hands the changed entries to `OfficialResultsLiveUpdates`, so the push
  goes out. The photo is the one of the Done that counts. To the profile at once, also before the publishing
  (`AdvanceSolving::isOwnReleasedResult()`): it is the player's own confirmed result. One the host **corrected** (kept on the
  run when it is decided, `accepted_corrected`; typing what was sent is no correction) waits for the publishing, as every
  value a host types.
- **Locks**: the phone's events and pictures take the run's own key (`OnlineAdvanceRunLock`); start, send, decide, another try
  and drop take the event's key (`CompetitionParticipantsLock`) first and the run's second, always in this order, and read the
  run again once they hold it. The release holds the event's key and refreshes each run. So a late event is either in before
  the decision or refused after it, and a phone filming for hours never holds up the event.
- `online_round.advance_ever_allowed`: the live page asks for runs only in a round that allowed it once - also after a host
  switched it off, because a run that exists still counts.

**Secrecy** has three guards. `AdvanceRunSecrecyTest` walks every GET route of the event, its rounds and people (taken from the
router, so a new page is in by itself) as a host, a guest and another player, with the recording and once more without it at
the same moment of the same clock: **the answers have to be equal**. `OnlineEntryMediaReadersTest` lists every class and statement
that reads an entry's pictures, entries or runs with what it does about advance runs, every caller of `OnlineEntryRepository`,
and every file of `src/` that names an entry's table, entity, repository or a relation to it; a new reader anywhere fails it. The canary walks with permissions and requests alone too, and compares the private address's answers
for a name of the event, one allowed already and one nobody has. The check-in (`GetVenueNameCandidates`) does not count a
recording as "this name was used": asking a host for that name alone would tell. And the live
write side refuses an entry that solved in advance (`OnlineEntryResolver`), so nothing of a live run can join it. `advance_run_id`
on `online_entry_media` and `online_timelapse_video` is the filter everywhere; the internal API's media summary leaves
unreleased ones out, while a withdrawn consent or a deleted account takes them too.

**Privacy.** A deleted account: its unreleased recording counts for nothing, note, reason and typed names go, its chunks too.
Typed names are pruned after a year. The private address is redacted from logs like the personal links; its pages and the
recording page send nothing to the analytics and stay out of the feedback link (`no_analytics`).

**In the apps**: no pull to refresh on the recording page, the typed name and the host's check
(`NativePathConfiguration`); the recording page is never kept as a snapshot (`NativeSnapshotPolicy`).

**Walked** in a desktop Chrome with a made-up camera (2026-12-20): personal link → box → start → 1:45 on the clock → a reload →
Done, taken back, Done → Send → the host's bell → the check with its player → Accept. After the reviews once more, in Czech: Back
while the clock runs and after Send (the card says each, its link stays Czech), and a browser that always denies the wake lock
(no asking while the clock ticks, one more per tap). Not walked: a real camera, iPhone, Android,
a solve of an hour, the network lost at Done, the time-lapse video (no ffmpeg there).

**A round without the box picture** (Unboxed, the round or one of its puzzles; 2026-12-29). The table of whoever puzzles, and a
finished puzzle even more, is the picture nobody has, and a Done can be taken back until the clock ends. So until such a round
is over for everybody - its clock runs, the extra time too, or its start is less than a minute away
(`LoungeAccess::roundsKeepingCameras()`) - **nobody but the hosts gets the camera of anybody entered in it**
(`tablesKeptBackAmong()`), whoever looks, people of other rounds too. Decided on the server:
- the strip and every name of `/people`: no video id, or while they are heard the id with `cameraConnection: null`; the own
  pair or team stays (it is their table). `camerasAfterRound: true` makes the page of whoever has finished say why;
- the lounge: no camera of theirs in `cameras`, "Camera" is refused (`camera_waits`) and the venue says `me.cameraWaits`, a
  camera that was on comes back with the end of the round; no Puzzle wall (`LoungeWall::forViewer()`), also not in the Live
  scene or the hosts' preview of the Stage;
- the Stage and "Watch the stage": a guest is heard, with `cameraOff` and no tile. The phones and the hosts' "What everybody
  sees" name them in a small pill under the picture (`stageLayout()` `heard`, `stage_heard.js`): the microphone, the name, a
  green ring while they speak, a crossed microphone while muted. Never a big tile with initials: it would take half of the
  picture for two letters (decided 2026-12-29). One's own name is not among them, nor somebody the page has no name for;
- the lounge names whoever talks there in one quiet line, "Speaking: Nora" (every voice of the lounge, seen or not; names
  that do not fit are counted, "+1", never cut away unsaid): its place is kept while somebody else's microphone is open. Both follow `onVoices()` (`compete_video_runtime.js`), which redraws nothing
  else; the lounge's voices are measured only while its panel is there, never during a solve.
The control room keeps every camera, voices stay everywhere. The Broadcast keeps what its director shows (`forProgram()`, its
own consent) - whoever streams such a round live shows the puzzle.

**The camera** (decided by Jan, 2026-12-20, after the first live walk). Whoever has an advance run for a round that has not
ended - prepared, running, sent, accepted, refused, left behind - **shows no camera in the venue** until that round has ended by
its clock: not in the lounge, on the strip, the Puzzle wall, in the studio or on the stage. The lounge's answer is shared, so the
hosts do not see it there either; what they see is the camera of a live round, in the control room. The rule hangs on that
person alone, never on who looks, so nobody can compare two screens. One service answers it for every place
(`AdvanceCamera`, from the `ahead` of the event's people directory, `GetOnlinePeople`):
- A code nobody used counts for the 30 minutes it can be used, then nothing is on their table. Dropped or released by hand:
  nothing to wait for. Runs of the same account in other events count too, there only until a week after the plan of a round
  that never ran.
- **They never believe they are seen**: the camera button is refused with "You have solved <round> in advance. Your camera stays
  off in the lounge until that round is over." (`solved_ahead`), and the pages of a round with video say the same.
- **A camera that is on goes off for good** and comes back only by their own tap (`SignalAdvanceRunMoved` with `cameraGoes`, an open
  studio invitation too): when the run is prepared, and through `AdvanceCameraOff::inEvent()` whenever somebody comes under the rule
  later - they join a pair or team that has a run, their name is linked to an account that has one, the round is Reset after its
  end or gets a longer limit. Every way into a line-up sends `SignalOnlineEventPeopleChanged`, whose handler calls it, so a new
  way needs that signal and nothing else (`OnlineRoundEntrantsSignalTest`). A switch-off that fails is tried again on the queue and
  ends among the failed messages.
- **Others see somebody whose camera is off**, the same for every viewer: they stay on the strip's list and on the Puzzle wall, and
  the answer has no video id for them. One exception: while their voice is open in the lounge the page needs the id to play and name
  it, so it is there with `cameraConnection: null` - no connection of theirs is a camera.
- **What holds it on RealtimeKit**: any key may subscribe to any camera of its meeting (venue.md §2.1), and a page cannot say who may
  receive what it sends. So the rule holds by, in this order: their camera goes out only where hosts need it (the hall of a live
  round; the lounge shows none of theirs, the studio refuses them and deletes their participant there); no answer gives anybody
  else their video id, or it says that no connection is a camera; and the page receives only what the answers name - in the lounge
  and on the Puzzle wall too (`compete_video_runtime.js` `connectionOf()`). Somebody with a changed page could still take the
  camera of a live round, as anybody's there (`docs/TODO.md` "Provider-level camera permissions on RealtimeKit").
- **When the round is over, nothing turns their camera on by itself**: "Camera as it was" (§4) never applies to who recorded a
  round of the lounge's day, at its end, after the release or on the next visit that day (the directory's
  `recordedRoundStartedAt`, `LoungeAccess::recordedRoundOfToday()`; 12 h before the lounge opens still count). The page says "The
  round you solved offline is over. Your camera can be turned on again" (`me.cameraAgain`) until they used the camera button
  once that day: the row of their camera keeps the device of a tap, on or off; switched off by this rule (`takenOff()`) it has none.
  For everybody else the line "Your camera stays on in the lounge as it was" is also a notice over the page, above the open
  result window, which covers the lounge right then.
- The hosts' evidence camera of a live round is no part of it: hosts see it as ever.
- A host who shares the control room on screen shows who solved ahead: it says "Solved offline" beside the name.

**What stays on the device.** Pictures and events wait there until the server has them. Then, and as soon as a run no longer
counts (dropped, or another one was begun - the state's `goneRuns`), everything of that run leaves the device, also when the page is
opened only later (`advance_store.js`, `forget()` of both outboxes). Another try only given erases nothing.

**The lounge** (§4). The directory carries, on the server only, the rounds somebody solved in advance and until when they are
filming:
- **Filming now = solving**: no camera, voice or message of theirs in any lounge, also not in another event's of the same
  account, and the whole pair or team with them (`LoungeAccess::isFilmingInAdvance()`). A run left behind ends with its own clock.
- **Who solved the round in advance is not solving it** on the day: the lounge is open to them while the others solve, as to
  anybody of the event who is not in that round. Their link has no entry of it, so they have the chat but no microphone and
  no hall (`not_in_room`) as long as the link is about that round; the page says so ("chat only here").
- **Nobody is told why.** `SignalAdvanceRunMoved` (prepare, start, send, drop, a deleted account) has the directory of every event of
  theirs read again; open pages of others hear of it only when a lounge camera of theirs goes off, as with any other.
- A yes that enters somebody into the round tells board, people and lounge (`SignalOnlineEventPeopleChanged`); a release reaches
  the board through `OfficialResultsLiveUpdates`, as every other result.

**After the live walk** (2026-12-20; its findings 1 - 11):
- **Nobody is taken out of a solve that is going on.** "Give another try" and "Let them solve it live" are refused while the run
  is Running, on the server under the run's lock and on the page ("They are solving right now"). Such a run is the host's again
  15 minutes after its limit, or when nothing has come from it for 30 minutes (`AdvanceRunGoing`), with a question that says
  what is lost. Both carry the status the host saw.
- **One result text** for the person's page, the hosts' list and the check (`AdvanceRunResult`): a correction to pieces replaces the
  time everywhere. Words are set in the size of words, only a clock in the size of a clock.
- **Pictures over a reload**: a bundle has 10 pictures, and the unfinished one is kept in the device's store after every picture
  (`timelapse.js` `growing`, `media_outbox.js`); it is closed when the page goes (hidden, `pagehide`). The next page sends what is left.
  Measured with a reload, a closed page and Back 45 s into the solve: before, 9 of about 23 pictures arrived and the first 45 s
  were one hole; now all of them, with no gap longer than the usual 3 s. The quota is 1,000 bundles and 400 retries a run.
- **The cards** say one thing about a round: the box "You have solved this round already" stands only beside a card that says
  sent or accepted. Another try is "open" only while the round waits. While something may still move the page reads the cards
  again every 30 s.
- **A start after the round has begun** says so (409 `round_started`, and on the page), instead of "that did not work":
  `AdvanceSolving::isKnownTo()` - whoever the hosts let solve it. No card leads there any more.
- **The consent box** is empty before every try, also when the browser would restore it. The server holds it too: no clock starts
  without `consent.given` of this very run (409 `no_consent`). The state says whether it has one (`run.consent`); one lost on its
  way is sent again by the device that knows of it, and where no device does the box stands once more beside Start. A Start
  refused for want of it shows the box at once, with the refusal, whatever the device remembers.
- **The hosts**: the list "to check" goes by the moment of sending. A solve still going on is compared with the time that has
  passed (left for pictures on their way: the time one bundle takes to fill at the run's own pace and a minute for its upload, so
  longer in a round without a limit), and pictures of two devices count once per moment, so "74 of about 47"
  cannot happen. The control room shows "Solved offline" or "Still solving offline" instead of "Offline" (= no connection), counted apart
  (`GetOnlineLiveParticipants` `ahead`). The question before publishing says "N results come in after the round has ended" and does not
  call them missing (`official_results_desk_publish.js`); a recording that waits for a decision is named there as "not checked yet"
  with the way to the list, never as "no time yet". It counts as without a result for the button and for no-shows.
- Not a fault: the person's page never shows the puzzle (see "The secret").

**First try.** The window after a live Done never opens for a recorded solve, so "Was this your first try of this puzzle?" stands on
its own page: on "Check and send" (kept on the device, it goes with Send) and from then on on the same page while the recording
waits, is accepted and is official but not on the profile yet, where it can be changed (`AnswerAdvanceFirstTry`). Asked only of somebody whose result goes to
a profile (`AdvanceRunState::asksFirstTry()`), never preselected, never in the way of Send. Until the release the answer is on the
**run** (`online_advance_run.first_try`): nothing of it stands on the round's entry, and the hosts are not told. The release takes
it to the entry (`result_first_try`) before the result goes to the profile. Once the result is there the question is gone and an
answer changes nothing: the page says what the result says now - first try, not one, not one because a first try of this puzzle was
recorded before, deleted, or never added - with the way to it, where it is changed (`AdvanceRunOnProfile`, `run.onProfile`).
A pair's or team's result is on one profile: everybody else of them reads one neutral sentence without a link, the same whatever
became of it there (deleted, hidden, refused, a first try recorded before are that player's own matters). The page waits about five
minutes for the result to get there, then asks again only when it is shown again (a draft event's result goes with the publishing).

**Another try while the phone was offline.** A solve that was finished honestly never vanishes without a word:
- Another try is *begun* when its code is shown ("Show my code"), not when the host gives it. Until then the earlier run may be
  finished and sent; the page keeps its clock and says that it can still count, and offers "Start again instead" ("Back to the
  earlier solve" takes that back until the code is shown). Only where the time ran out without a Done and the page was opened anew
  is the new try offered at once: the pieces of the earlier solve cannot be reported there any more.
- Sent that way, it waits for the host: "Sent after another try was given". Accepting closes the other try, refusing leaves it
  open. Meanwhile no new run can be prepared, so there are never two to decide about. The host's question before giving the try
  says the same.
- Once the new try has begun, the earlier run counts no more. The page says so in a line that stays (`earlierGone`), also when
  the new try was begun on another device; a late Send answers 409 `replaced`. Before the tap the page warns of it.
- Whoever comes back to the earlier solve is "solving right now" again for the hosts (`AdvanceRunGoing`). After a reload of such a
  page its camera waits for a tap.

**For the hosts, when something is different from what was sent:** a corrected result shows "They sent: 0:30:00" beside the
one that counts (list and check). An accepted result that could not become official is no longer announced at the results desk
as one that "comes in after the end": a line of its own says the name, what stands in the way and where to solve it
(`AdvanceHosts::couldNotComeIn()`).

**The scripts run in the tests**: the results desk (`AdvanceDeskScriptTest`) and the person's page (`AdvancePageScriptTest`), each
as the server renders it, in jsdom with its real controller.

**Not shared caches**: everything of part J itself is read fresh. `AdvanceCards` (the card on the personal link) would be the
place for `SharedAnswers`, if its reads ever show up.

### "Solved offline" (2026-12-29, branch `online-solved-offline`)

A released result looked exactly like one solved in the round. Now it says "Solved offline" wherever the official result is
read, and the sentence "Recorded with a camera and checked by the organiser." stands once below the public list. Place and
order do not change: whether such results take a place is the organiser's open question, not built.

- **The mark** is `result_solved_offline_at` on the entry, or on the team of a pair or team (`HasOfficialResult`): when that
  solve began, null = solved in the round. Only `AdvanceRunRelease` sets it (`markSolvedOffline()`), in the same step as the
  result - so before the round is over nothing about it can be read. It is no part of `RoundEntryResult` and never ranks.
- **A corrected result keeps it, a cleared one loses it** (`recordResult()`). That is the hosts' way out of a wrong mark:
  clear the result and type it again.
- **Who checked it** is the entry's `result_entered_by`: the release writes with the host who accepted.
- **Shown on**: the public results, the results preview, the live board once released, a ranking's line, the competitor's page,
  the player's result page (once the round is published), the results desk, its spreadsheet (a last column, only when some
  result has the mark) and the internal API (`solvedOffline`).
- **Not on purpose**: displays and the projector, the Stage's results, the broadcast strip, the participants sheet, season
  tables and standings. They show places and names at a distance; the public results say it.
- **Results desk**: the label beside the name; "Entered" says the day of the solve and who checked it, not the moment the
  release wrote it. Where that column has no room the same stands under the name. On a phone the desk's list runs from edge to
  edge, as the public results do.
- **Results released before this** carry no mark: the migration adds the columns only.
- The person is told before they start (consent, privacy text) that the mark is public.

Tests: `SolvedOfflineMarkTest`, `AdvanceDeskScriptTest`, `AdvanceRunSecrecyTest`.

### "Also after the round" (2026-12-29, branch `online-offline-after-round`)

The same way - own page, code, camera, a host's check, the release, the mark - is open again once the round is over, for as many
days as its hosts give: "Also after the round, for how many days" on the round's card "Can be solved offline"
(`online_round.advance_after_days`, 0 = no = every round's default; a duplicated round takes it along). It was called "in
advance" everywhere; what a person or a host reads is now "offline", because it is no longer only before.

- **When** is one rule, `AdvanceWindow`: while the round waits, and from its end **for everybody** (the extra time too) to the end
  of the last day, by the event's days. Never while it counts down or runs. It shuts by itself. A solve begun on the last day may
  be finished and sent.
- **Who**: whom the hosts let before the round, by the same choice, limit and permissions. Not whoever was in it while it ran
  (`LiveOnlineEntry::tookPartCondition()`: ready, the start seen, Done, the pieces - for a pair or team anybody of them) and not
  whoever has a result (`AdvanceSolving::whatTheyHaveOf()`). A link that was only opened, or a round missed, is no taking part.
  Still one try; before and after count together.
- **The join link** (`OnlineJoinController`, `JoinOnlineRoundHandler`; only with "Everybody in this round" and as long as somebody
  may still start): before the round one quiet line under the button; after it the form with "This round is over. You can still
  solve it offline … until …" in the place of "Joining has closed". Who joins then is entered in the round like anybody, so an
  entry without a result stays on the desk when they never solve it. A managed registration that has closed stays closed: the
  page offers nothing, the handler refuses a form sent past it (`registration_closed`) - without a closing time it closes at the
  end of the event's last day. After the last day the link says "This round is over" (`round_over`; "The round has started"
  only while it runs). The round's row of the join link in the settings says until when it still takes offline solvers.
- **The last day is named** wherever a person comes back to: the card of the personal page, "You're in!" of a late joiner, the
  hosts' setting. The day after, whoever never began reads "This round is over" there (`AdvanceCards`: `over`,
  `AdvanceSolving::hasMissedTheDaysAfter()`), not "Thank you!".
- **Nothing is secret any more**, so the page does not ask for it, and an accepted result is official at once. The puzzle and the
  results may be public when somebody starts: that is what the hosts choose with the days, the card says so.
- **The hosts** see "After the round" on such a recording in the same lists. "Let them solve it live" is not offered
  (`DropAdvanceRunHandler` refuses it), nor the warning that they cannot be in the live round.
- **The pictures' days count from the end of the solve** (the sending, or its time limit when it was never sent), not from the round's
  end (`GetAdvanceMediaPastRetention`): one sent on the last day would lose them before a host has looked. Consent and privacy
  text say so.

Tests: `SolveAfterTheRoundTest`, `online-advance-harness.mjs`.

## 8. Part K - an organisation's ranking

People are ranked over the organisation's own events, for a rolling period. The organiser's formula is not known yet. So
the ranking is built on a **list of points** - one line per person and event - and it does not care whether MySpeedPuzzling
worked a line out or the organiser did.

### A second kind of league

Jan, 2026-12-17: on top of our leagues, as part of their configurable system. So the organiser meets **one** feature: in
"Leagues" they create "A season" (today's league) or "A ranking over time" (this).

- **The same:** the `League` object with its home, name, address `/leagues/{slug}`, team rights (`LeagueEditVoter`), lock
  (`LeagueLock`), publishing and preview, the settings page with the rule families (`LeagueRuleFamilies`, `league.rules`
  jsonb, validator, resolver, forms, "How scoring works" in 6 languages), JSON and embed.
- **Different:** a season has weeks in a fixed order (at most 60), entrants made by the organiser and a column per week. A
  ranking has no end, its people come by themselves and its old events drop out daily. So `league.kind` = `season` / `rolling`
  (default `season`, every league of today), and a rolling one keeps **lines of points** instead of weeks, with a
  calculator and a page of its own.
- **Rules:** scoring, count and tie-breaks are the leagues' own strategies, unchanged. The rolling calculator first drops the
  lines outside the period and hands the rest to the count policy as if each were a week - so the policy needs no dates. Two
  things are new and only offered for a ranking: the family `period` and the scoring strategy "We give the points". Families
  that make no sense here (missed weeks, sides, awards) are not shown.
- **Not touched:** `LeagueReader`, `LeagueCalculator`, the weeks and team pages. The leagues' tests stay as they are and have to
  pass unchanged: organisers use seasons today.

### Who sees what

- **Everybody**: `league_detail` of a rolling league, linked from the organisation's page. Place, name, points, number of
  counted events. On top "How it works" in words: which events, the period, the minimum, how a point is made, the date of
  the last change.
- **A tap on a person opens every line**: event, day, place and field, the points and **one sentence why** ("12th of 80:
  69 points"). Lines that do not count stay, grey, with the reason: "older than the period", "not among the best 10".
- **Under the table** "Not ranked yet": who lacks events, "2 of 4, 2 more to go". On top for a signed-in person: their
  own place and what is missing.
- **The organisation's team**: the league's settings page: rules, people, import, publish (not public until then).

### The rules the organiser sets

| Setting | Choices |
|---|---|
| Which rounds | individual rounds of the organisation's public events with published official results; single rounds can be left out |
| Points of a round | one of the scoring strategies with its numbers, or **"We give the points"** (only the import) |
| Period | the last N months, or everything |
| How many count | all in the period, or the best N |
| Together | sum, or average |
| Minimum | events needed in the period to be ranked |

A preview shows the table the rules would give, before saving. A new formula that does not fit is one more strategy class
with its texts and a test, as for leagues - no new table.

### Points from outside

Upload of CSV or Excel with the reader the participant import uses: name, event, day, points, and if they have them
place, field, note, MySpeedPuzzling code. Preview with problems per line, then apply; the same file again replaces its own
lines, never others. This does two jobs:

- **the past**: what happened before the organisation came here, so the ranking is not empty on the first day;
- **"We give the points"**: the organiser goes on calculating, we show it. A line then says "Points given by the
  organiser" and their note. Where only a total is known, one line may stand for several events ("counts as 6 events").

### People

- The same MySpeedPuzzling account = the same person, always.
- **Two people must not melt into one because of a name** (Jan, 2026-12-17: prevent name collisions). Two accounts are
  never one person. The same name twice in one event is proof of two people: both become persons of their own and from then on
  nothing is added to that name by itself. Another account, country, e-mail or ticket in the organiser's own data = not
  joined; the same e-mail, ticket or code = joined.
- Only a name and nothing against it: a full name (first name and surname or its initial) is joined, marked "by name" and
  can be split again; a first name alone never is.
- What is left waits in **"Who is who?"** on the settings page: the likely person, the reason, "Same person" / "Somebody
  else", several rows at once; the answer is remembered. A waiting line counts for nobody, and the organiser sees how many wait.
- Two people of one name are told apart in public by the flag when it differs, else "Anna K. (2)"; the organiser can set the
  shown name. E-mails and tickets are compared only, never shown.
- **It starts at the door:** when a host lets somebody in as a new person whose name is on the event's list already, the host
  adds something more ("Anna K. is here already. Add a surname or a city"), also for a partner named at check-in. The guest is
  never asked: it would tell them that the name is on the list (§9).
- An account linked later moves the lines to that person.

### Rules and edge cases

- A round's lines are made when its results are published, and again at each change; unpublished = its lines go. Nobody
  does anything by hand.
- The period is checked when the page is read (from the day of the round), so an event drops out at midnight without a
  job. Same points = same place, next place left out.
- Only the results of part H never count; an accepted solve in advance (J) is an official result and does.
- Pair and team rounds are out in this version ("individual events").
- Did not finish: what the scoring strategy says, as in leagues. Did not start: no line.
- No connection to the MSP Rating, and the page says so.
- Drafts and events not public never count. An event moved to another organisation takes its lines along.

### Privacy

As the official results: a private player is masked with no link and no id, also in the opened lines; a blocked one is
left out, places keep their numbers; somebody whose participant row was removed or erased disappears. Imported names are
public only after the organiser confirmed once that they may be shown.

### Data, messages, files

- `league.kind`, `league_ranking_person` (league, name, name key, player?), `league_ranking_point` (person, round? or
  import, event name, day, points, what the sentence needs, counts as N, source). Unique: person + round.
- The leagues' messages for creating, rules, publishing and deleting; new: `RecalculateRankingRound` (async, from
  `OfficialRoundResultsPublished` and the unpublish), `ImportRankingPoints`, `MergeRankingPeople`, `SplitRankingPerson`,
  `ConnectRankingPerson`. Under `LeagueLock`, never `CompetitionParticipantsLock`. A nightly check compares and repairs.
- Every reader and write of a season refuses a rolling league (weeks, teams, roster import, puzzle plan), and the other way
  round - one place decides, a coverage test lists them.
- Branch `venue-ranking` owns `src/Services/Leagues/Ranking/`, its pages and tables. Nothing of the venue is needed, so it may
  start at any time.

Web, iOS, Android: a normal page. Phone: rows instead of a table, as the league page does. Cached per viewer rule like
other public tables.

**Tests:** the two privacy canaries, `DraftCanaryTest`, `HtmlEscapingCanaryTest`, `ParticipantNamesCanaryTest`; the
period's edges (the day itself, leap day, the event's zone), best N with equal points, minimum, import twice, unpublish,
merge and split, one statement budget for 2,000 people with 100 events.
**Built last:** the preview of rules, percent strategies, "counts as N", the personal line. **The smallest useful version
is the import with the period, the minimum and the explanation.** It does not need the formula.

### As built (2026-12-17, branch `venue-ranking`)

The record is `docs/features/leagues/ranking.md`. Built as designed: the second kind of league (`league.kind`), lines of
points, the rolling calculator, the period family and "We give the points", the minimum, the import with its preview, the
public page with every line and its reason, "Not ranked yet", the own place, "How it works", settings with the preview of
the table, people (merge, split, connect, shown name), "Who is who?", lines made by themselves from published results with
the nightly check, and what was to be built last (preview of the rules, percent strategies, "counts as N", the personal
line). Where it departs:

- **What counts as one event** (Jan, 2026-12-17): a setting; preset = an event counts once, with the person's best result
  of it (most points by the ranking's scoring), the other choice = every round counts. The minimum, the best N and the
  words follow it; the round that does not count stays in the person's lines with "only your best round with this
  puzzle at this event counts". **Since 2026-12-20 each solo round with a puzzle of its own counts** as one competition
  toward the minimum; a qualifier and its final with the same puzzle still count once (ranking.md "What counts as one
  event").
- **After review (#1013):** the organiser's repairs hold over the same list again, a corrected one, a round taken back and
  the nightly check (lines compared, never deleted and rebuilt; people keep their ids); the account wins over an earlier
  answer and a conflict is a question; one event from two sources (a list and published results, or two lists, in either
  order) counts once and is asked about; the same list under another file name is found and preselected to replace;
  "Surname, First" is turned around and names in another order are asked; names are public list by list; "1,234" is
  asked once per file; "Who is who?" tells two people of one name apart; opening a person uses the cached table.
- **No tie-breaks** for a ranking: same points = same place, the next one left out, as written above. The leagues'
  tie-break family is not offered.
- **The ticket** is agreeing evidence only, **an e-mail** joins only with the same name; another e-mail or ticket makes the
  line wait (never decides alone that two people are different, beyond "wait").
- **"The same list"** = the list most of whose lines are in the new file (≥ 80 %, ≥ 50 % with the same file name),
  preselected on top of the preview; the organiser can pick any earlier list to replace, or none.
- The organiser's answers are a table of their own (`league_ranking_decision`), and so are the shared names and the left
  out rounds - the rules jsonb stays rules only.
- A ranking is left out of API v1 and the internal API's league list for now (their DTOs are a season's); its JSON is
  `/api/leagues/{id}` as for every league.
- Settings and creating are the ranking's own pages (`ranking_settings`, the kind chosen on `league_new`), not the season
  settings with families hidden: the season's form stays untouched.

## 9. Pairs and teams at check-in

### What changes

Today (part A) a typed name joins only an individual round; a pair or team needs a host or the join link. Now the one who
checks in names the partners in the same form and the whole pair or team is in. ("As built" at the end of this section says
what came out differently.)

**On `/play/{slug}`:** after the event is known, for each pair or team round of the event that has not started, a folded line
"Round 2 is for pairs. Who is your partner?" with the join link's fields (`OnlineJoinPartnerSlots`: one for a pair, team
size minus one for a team, "Add teammate" without a set size) and an optional team name. A signed-in player also picks
from their own co-puzzlers (`OnlineJoinCoPuzzlers`, blocked people never offered). If the event has **only** pair or team
rounds the fields are open and needed. Never a list of names to a guest, also not "Your partner is …" before the check-in
is through.

### What happens

The own name is decided first, by the rules of part A. Only an unclear **own** name (or nobody of that name at an event
that has no place without a partner) keeps a person at the door, with all names. Whoever is in by their own name is in at
once; an unclear **partner** is a question to the host meanwhile (review of #1100, 2026-12-20). Then per round, under the
event's lock:

| Case | Result |
|---|---|
| I am in a full pair or team of this round that the **organiser** made | it stays; my page says "the organiser put you together with Ben" when I typed somebody else |
| I am in a pair or team that **another guest's form** made, and I name somebody else | my own word is a question to the host; until the answer the pair stays |
| I am **alone** in a pair or team of the list | whom I name is a question to the host |
| My partner, exactly one match, has not come yet and is in one with a free place where nobody has come yet | I join it |
| My partner is on the list, one exact match, not come yet, no pair yet, no account | the pair is made of the two entries |
| My partner **has come** (checked in, opened their link, an online entry, not let in before) or has an account | a host confirms - unless they named me for this round themselves: then we both said it, and the pair is made |
| Picked from my co-puzzlers | the existing question (`CompetitionJoinInvite`); they play meanwhile as a name |
| Nobody of that name, the round takes people by link | a new person, as the join link does (at most 10 by one form) |
| Similar name, several, already in another pair, round full, joining closed | I am in, a host confirms the pair |
| "I don't know yet" | I am in; the attendance view lists me under "Without a partner" |
| Nothing typed | I am in as before; under "Without a partner" only when the list enters me in that round |

- **The partner may come on their own device.** The check-in of one does **not** mark the other as used, or the partner's
  own check-in would become a request. The attendance view says "came with Anna" until they come themselves. Then the
  normal rule lets them in and their device becomes one of the entry (part C).
- Both name each other at the same time: the lock takes one after the other; the second finds the pair made.
- The captain is whoever's phone starts first (`ClaimOnlineTeamCaptain`); who joins a pair or team that is there never takes the
  seat. Only the people who checked in have a personal link, as with the join link.
- **A name that is there already** is the host's question, never the guest's: asking at the door would say that the name is
  on the list. A host who lets somebody in as a new person adds what tells the two apart (§8 "People").
- "I'm playing instead of…" for a pair: the host's answer moves the place in the pair (part A does that already).
- The host's answer is one for the whole team: Let in all / let in only Anna / Don't let in. "Take back" frees the person;
  a pair made by this check-in is dissolved while the round has not started.
- Nothing of a running round changes by what a guest types. **A host's yes still makes the pair while the round runs** (review
  of #1100): with 150 people not every pair is confirmed at GO. Only a round that is over never changes.

### Data, messages, files

- `CheckInToVenue` gets `list<VenueTeam {roundId, members, teamName}>` (empty = as today);
  `OnlineCheckInRequest` gets `teams` (jsonb) and `came_with`. Today the handler passes no members to
  `JoinOnlineRoundHandler` and looks at individual rounds only (`joinAsNew()`); it passes them on, and
  `OnlineJoinMember` learns "this participant of the list".
- `AnswerVenueCheckInRequest` answers for the team. No new page.
- Branch `venue-teams-check-in`, after part A is merged; owns the check-in form and these handlers.

**Names of accounts, private players, blocks:** the page never tells why something waits. A host sees names as on the
attendance view. **Offline / video:** nothing. **Platforms:** one form, the same everywhere.

**Tests:** each row of the table, two at once, partner later on their own phone, team of 4 with 2 typed, take back,
`SerializedByLockMessagesTest`, the canaries of the check-in page. **Built last:** joining a pair with a free place,
picking co-puzzlers, the answer for a part of the team. Without this part a host enters pairs in the participants sheet
before the event, which works today.

### As built (2026-12-20, branch `venue-teams-check-in`)

> Since A1 (venue.md "As built: A1, the venue door", 2026-12-22) the questions are the check-in's own partner step - no
> folds, and one big "I'll tell the organiser later" (`teams_later`, every round later) instead of the per-round "I don't
> know yet" box (the server still reads `teams[x][later]`). The rest below holds.

> **The partner step asks only who plays in a pair** (2026-12-23, branch `venue-partner-step-only-for-pairs`; a guest walk
> on the sandbox: somebody on the list for Solo only was asked "Who is your partner?" for the Pairs round). The step is
> no longer the page's own: the check-in step's button ("Check in" - "Next" is gone) sends the form, and the server
> answers with the step only when it has something to ask. `CheckInToVenue::$askPartnersIn` = the event's pair/team rounds
> still to come; the handler decides the own name as ever and, before any write, throws `VenuePartnersAsked` with the
> rounds to ask (`askPartnersFirst()`): whoever is in by their own place (the one free exact name, a signed-in player on the
> list, "Yes, I'm …") only for the rounds they are entered in **without a full pair or team** (`VenueTeamPlanner::
> roundsToAsk()`: alone, or a team with a free place; an open-size team: alone; or a pair only another guest's form made -
> their own word stands above a form) - Solo only, or in the organiser's full pair = straight in; everybody else (a new name, a name a host decides about, "I'm playing instead of …") for every round, as before, so
> the question tells them nothing. A name the door turns away (list only) is refused at once, nobody asks it a partner.
> The page (422) shows only those rounds, the check-in step's fields hidden and kept; its POST (`partner_step=1`, `match`
> along after "Is this you?") is the whole check-in. Turnstile's token is used up by then: `VenuePartnerStepPass` (cache,
> 10 min, the form's secret + event + person + "instead of") spares that answer the second robot check and the door's
> count **once** - taken by the POST that gets past the cheap checks (CSRF, name, an unanswered round), gone whatever it
> comes to, never renewed; another name, another "instead of", too late, used or the cache down = checked in full like the
> first step. **The robot check's widget stays with the form** (under the partner step, outside both steps), so nobody
> honest is stuck without a pass; the step's buttons wait for it only when no pass was just left (`data-venue-pass-held`,
> forgotten once a tap went out). A refusal keeps the typed partners: the partner step again (`form` errors on it), or -
> for a refusal about the check-in step's own fields (name, passcode, event, match) - that step first with the partner
> step's answers along out of sight, its POST the whole check-in. The handler checks the passcode again either way. "I'll
> tell the organiser later" answers only the asked rounds; a pairs-only event wants one answer among them. Back (the
> event's name) shows the check-in step; its next POST is a check-in step's own again (`partner_step` left out), the typed
> partners along with `partners_back` only to be filled in again on the partner step the server may answer with - never
> taken as an answer. A page from before (with `teams` fields, no `partners_back`) is taken as answered. Accepted: a listed Solo-only person can no longer add themselves to an open Pairs
> round at the door (a host can). Tests: `OnlineVenueTeamsPagesTest::testOnlyWhoPlaysInAPairRoundIsAskedAndOnlyAboutThatRound`,
> `testThePartnerStepsPassIsForOneAnswerOfExactlyWhatWasAsked`, `testARefusedPasscodeOnThePartnerStepKeepsThePartners`,
> `testASignedInPlayerIsAskedOnlyAboutTheirOwnPairRound`, `VenueDoorScriptTest` (the step as the server's answer, its
> Back, the widget under it), the Draft / Blocklist / HtmlEscaping canaries.

**The form.** `online_venue/_teams_question.html.twig`: one folded `<details>` for each pair and team round that has not
started ("Who is your partner?" + the round's name), open after an error. The fields are the join page's own, taken out of
it into `online_join/_partners.html.twig` and `_team_name.html.twig`. "I don't know yet" is in every question; it goes while
a name stands there (a name typed beside the tick wins). An event with pair and team rounds only opens the questions and
wants an answer (422 otherwise, before anybody is looked up). **"Same partner as in Round 2"** stands under a later question
of the same size once an earlier one has a name and this one none; a tap fills it, nothing is filled by itself
(`online_venue_form_controller.js`; without the script there is no button). The questions are the same for everybody and
come with the events' one statement (`GetVenueEvents` -> `VenueEvent::$teamRounds`), so an event with individual rounds only
has no field, no query and no cookie more. Posted as `teams[<round>][members][i][name|pick]`, `[name]`, `[later]`.

**The decision** (`CheckInToVenueHandler`, under the event's lock): the own name first, then `VenueTeamPlanner::forGuest()`
for every round - reads only, each round's row locked and read again - and only then the writes (`VenueTeamWriter`). Each
round stands for itself: a clear one becomes a plan, an unclear one goes to `online_check_in_request.partners_to_confirm`.
The writer reads the online entries once more and makes no team with two of them: that round goes to the host as well.

| Case | Test (`OnlineVenueTeamsCheckInTest`) |
|---|---|
| in the organiser's full pair or team | `testWhoIsInAPairAlreadyIsInWithItWhateverTheyType`, `OnlineVenueTeamsPagesTest::testAnOrganisersPairStaysAndNobodyIsOfferedWhoHasNoPlace` |
| put together by a guest's form, and they name somebody else; a name typed twice, spelled in another way | `OnlineVenueOwnWordTest`, `OnlineVenueTeamsPagesTest::testWhomSomebodyNamesThemselvesStandsAboveAFormOnEveryPage` |
| alone in a pair of the list | `OnlineVenueOwnWordTest` |
| entered without a partner, nothing typed, taken back | `OnlineVenueTeamsPagesTest::testEnteredWithoutAPartnerIsSaidSo` |
| the partner's pair or team has a free place | `testAPartnerWithAFreePlaceIsJoined`, `testATeamOfFourStartsWithTwoNamesAndTheFourthTakesTheFreePlace` |
| somebody of that team has come already | `testATeamSomebodyPlaysInAlreadyIsNotJoinedByNamingAnotherMember` |
| two people of the list; the partner later on their own device | `testTwoPeopleOfTheListBecomeAPairAndThePartnerComesOnTheirOwnDevice` |
| the partner has come: each reason | `testAPartnerWhoHasComeIsNeverTakenByAName` |
| both have come and name each other | `testTwoWhoHaveComeAndNameEachOtherAreAPairWithoutAHost` |
| the partner's phone plays in the round | `testAPartnerWhosePhonePlaysInTheRoundAlreadyIsRefusedToTheHostToo` |
| the partner has an account | `testAPartnerWithAnAccountNeedsAHost`, `testAHostTakesAnAccountHolderOnlyWhenTheySaySo` |
| picked from the co-puzzlers | `testAPartnerPickedFromTheCoPuzzlersIsAskedAndPlaysMeanwhileAsAName` |
| nobody of that name | `testNobodyOfThatNameIsANewPersonForEveryRoundTheyAreNamedFor`, `testAnEventOfPairsOnlyTakesANewPersonTogetherWithAPartner`, `testOneFormMakesOnlySoManyNewPeople` |
| similar, several, waitlisted, taken back, replaced, in another pair, a team with an account in it, full, begun, closed | `testEveryDoubtIsOneQuestionToTheHostWithAllNames`, `testAPartnersUnclearNameDoesNotKeepThePersonAtTheDoor` |
| "I don't know yet" / empty | `testWithoutAPartnerTheyAreInAsBefore` |
| who joins a team is not its captain | `testWhoJoinsATeamIsNotItsCaptainAndTheTeamStillGetsOne` |
| the round began and nobody confirmed the pair | `testAHostConfirmsAPairOfARunningRoundAndTheLaterOneWaitsOn`, `testARunningRoundTakesThoseTheHostLetsInAndOneThatIsOverDoesNot` |
| the account says yes after somebody else came under that place | `testAnAccountsYesDoesNotLinkAPlaceSomebodyElseCameTo`, `testAnAccountsYesLinksAPlaceNobodyIsIn` |
| a solve recorded in advance | `testAPairWithASolveInAdvanceTakesANewMemberOnlyByAHost`, `testNamingEachOtherDoesNotShareASolveInAdvanceEither`, `testADroppedSolveInAdvanceAsksNobody`, `testASolveRecordedInAdvanceChangesNothingElse`, `OnlineVenueTeamsPagesTest::testTheHostReadsWhyAPairWithASolveInAdvanceWaits`, `testATakeBackKeepsASolveRecordedInAdvance`, `AdvanceRunInLoungeTest::testWhoComesIntoALineUpWithARecordingIsSwitchedOff` (camera) |
| a host adds somebody to a pair that plays or has finished | `testAPairThatPlaysOrHasFinishedGetsAMemberOnlyByAHostWhoReadIt`, `testAHostIsNotAskedTwiceWhereNobodyPlays`, `OnlineVenueTeamsPagesTest::testAHostReadsWhatItMeansBeforeSomebodyJoinsAPairThatHasFinished` |
| the account says no after its yes | `testAnAccountsNoAfterItsYesTakesTheClaimBack` |
| the round is over and nobody confirmed the pair | `OnlineVenueTeamsPagesTest::testARoundThatEndedWithoutAnAnswerSaysSo` |
| no room for new people left | `OnlineVenueTeamsPagesTest::testPeopleAFormMakesAreCountedForTheAddress`, `testTheLastRoomOfAnAddressIsUsed` |

- **Never by a name alone.** Somebody who came is in a pair only by their own word, by a host's or by their own invitation.
  "Their own word" = their own check-in, or their own signed-in one, named this person for this round and no host closed it
  since. Whom they picked from their co-puzzlers is that account only, never somebody who types the same name: neither to make the pair, nor to
  take the place kept for the account until it answered (`VenueNameCandidate::$invited`, `testThePlaceKeptForAPickedAccountIsNotOpenedByItsName`). An account holder counts the same way: they signed in and said it themselves.
- **Their own word stands above a form.** Whoever checks in first must not decide for the others. `came_with` says for every
  place who put it there (`by`: `form` or `host`; `VenueFormPlacements`, `GetVenueFormPlacements`). Somebody whom a form put into a
  pair and who names another partner, at the door or signed in, is a question to the host (`VenuePartnerQuestion::MOVE`): the pair
  stays meanwhile and their line says "with Jana - the organiser will confirm" - on the round's own page, where the team box
  names Hilda, "you asked to play with Jana. Your team stays as it is until the organiser answers". The host reads both words: "Hilda named Gus. Gus
  wants to play with Jana. With your yes, Gus no longer plays with Hilda". A yes takes them out (`VenueTeamPlan::$leaving`),
  and who stays there alone is told: on their page, under "Without a partner" and in the host's answer. Refused once the round has
  begun or anybody of the pair has recorded something or has a result (`OnlineEntryRepository::hasRecorded()`; a phone that only
  waits in the lobby is none), asked once more right before the write (`VenueTeamWriter`): it stays a question then. The question closes when the round begins. A no says "Gus stays with Hilda". An **organiser's**
  full pair is never taken apart here: the person reads that the organiser put them together, the host at the door reads it on
  the card, with nobody else preselected, and changes it on the participants sheet.
- **Who was made by a form is a new person like any other.** When they check in themselves they get the open individual rounds
  too, and their own spelling of the name replaces the one the partner typed; a name on the organiser's list never changes. The
  team's name is the first one typed, whoever completes the team - also the one the second of them types when nobody had
  named the team yet (before the round begins or by a host's yes, never over a name). Only a name typed for these people
  counts: whoever named nobody of them meant another team (`VenueTeamWriter::nameFor()`). Who typed another name reads on their page what the team is called (`PartnersAtEvent::$teamName`).
- **What the card shows is what "Let in all" does.** Somebody who is in a full pair already stands there disabled with the
  reason. A round for which they said nothing, but in which a form put them into a pair, is said in the facts ("named by Hilda")
  and in the answer, which names everybody they are in with now.
- **The captain.** Joining never takes the captain's seat. `ClaimOnlineTeamCaptain` gives it to whoever's phone starts first.
- **Accepted: "will confirm" can hint at a solve in advance.** For a name that is clear and free it can mean that this person
  recorded a solve ahead. The guest has to name them as their own partner for it, the host sees every attempt, and the limits of
  the door hold (§7).
- **What the door gives away.** An unclear own name waits, a clear one is in: as in part A. With a partner there is one
  difference more, and it is accepted: "you are in with Ben" at once or "with Ben - the organiser will confirm". It tells
  that the list has one free Ben (or none) or that something about the name needs a host. It never tells what: every reason
  has the same redirect, the same cookies and the same words, which repeat only what was typed
  (`OnlineVenueTeamsPagesTest::testEveryReasonToConfirmLooksTheSame`). What stands against trying names: the passcode, the
  robot check, a host who sees every check-in, and the limits below. Errors are about the typed text alone. A pick that is no
  longer offered (a block) is treated as a typed name, not as an error. A solve recorded in advance is one reason more for
  "the organiser will confirm", and looks like all the others.
- **Limits** for check-ins that name partners, all per 10 minutes (`OnlineVenueAttempts::namesPartners()`, `partnersCame()`):

  | who | how many | limiter |
  |---|---|---|
  | a device (signed cookie `msp_venue_device`) or an account | 10 forms | `online_venue_partners` |
  | all browsers of one address without such a cookie, together | 60 forms | `online_venue_partners_unknown` |
  | an address | 200 forms | `online_venue_partners_ip` |
  | an address | 400 **people** its forms brought (the person + every new one) - **refuses nobody** | `online_venue_partners_people` |

  The cookie is set only by a form with such a question. It is our number with our signature: another value is no device, the
  next form gives a new one. A form can be opened as often as one likes, so the signature alone holds nobody; the 400 people
  do: one address makes at most about 400 new people and 200 tries in 10 minutes (before: 2,000), each try with the passcode and a
  robot check of its own. **When the 400 are used up no form is refused**: it makes nobody new (`roomForNewPeople()`), the person is let in
  alone and a name nobody has goes to a host; names of the list make pairs as ever. A round that would need more new people than are
  left waits as a whole. So one prankster with forty forms stops nobody from coming in; with 200 forms of an address he still stops the
  naming there for 10 minutes. In that time "in with" tells apart a name of the list from one nobody has, which is accepted as above. A hall has room: 150 people in teams of four within one window are 150 forms and at most 262 people,
  with a prankster's ten forms of eleven people next to them 372 (`OnlineVenueAttemptsTest`). A repeat of the same form and a
  check-in without a name never count. The cookies of people who are in (`msp_venue`, `msp_venue_wait`) are untouched.
- **The puzzler's page** says it above the screen, a line for each pair or team round to come: "Round 2: you are in with Ben",
  "Round 2: with Sam Double - the organiser will confirm", "Round 2: no partner yet". Panel `partners` (§0's seam,
  `partners_panel.js`): drawn from the page at once, read again from `GET /api/compete/{token}/partners` on `online.people` and
  every 20 s without a stream, so a host's answer changes it by itself. The round the page is about has its own team box and
  is left out of "in with". No element for an event without such rounds. Another answer than the one held makes the page ask for
  its state too.
  At the start itself "in with" and "no partner yet" go, known from the round's clock on the stream (no read); "the organiser will
  confirm" stays until the round is over and then says "was not confirmed"; a reset asks again.
  One more line: "the organiser put you together with Ben", for who typed somebody else.
- **The page opens at their round.** `OnlineAccess`: live round of theirs, an end they still owe, their next one, then **the
  first round to come whose partner a host still confirms**, their last one, the first round they have nobody for, and only then
  a round of others. State `round.awaits` = `to_confirm` / `nobody`, only then; `entry` stays null. The screen is still
  `not_entered`, with "You are checked in", the round with its time and what comes next. Whoever is entered in a pair or team round without a
  partner - whoever entered them, also after a take-back - reads "You have no partner for this round yet", while the round runs too
  (with its clock), and after it "You had no partner in this round". Who is in no round and waits for
  nothing reads "You are not entered in this round" as before. Somebody with an individual round still to come opens at that one,
  the pair stands in the line above.
- **The round begins and no host has confirmed the pair.** The page goes to that round, before any later one of theirs, and
  says it: "The round has started. The organiser has not confirmed who you play with yet", with the running clock and "Message the
  hosts" (messages_panel.js; without "I'm done", there is no entry yet). After the yes it turns into the round by itself and
  they start at once; their time counts from the round's start, like everybody's who comes late
  (`testThePageOpensAtTheRoundThatWaitsForAHostAndMovesOnByItself`, `testAPairConfirmedWhileItsRoundRunsPlaysAtOnce`).
- **A solve recorded in advance (§7) is shared only by a host's word** (decided 2026-12-20). A pair or team with a recording that
  was not dropped takes no new member by a name typed at the door, and somebody with a recording gets into no pair without it: the
  round goes to the host, also when both named each other (`VenueTeamRecordings`, asked by `VenueTeamPlanner::forGuest()` and once
  more by `VenueTeamWriter`, because a phone may record in between). Whoever typed the name reads "the organiser will confirm" and
  nothing else. The host reads the reason on its own line: "Nora solved this round offline. Whoever joins counts as having solved
  it too", or "… alone. Together with Gus, that solve does not count" (`GetVenueSolvedAhead`, hosts with ONLINE_ROUNDS_MANAGE only).
  Which of the two depends on who names whom: a new pair stands on the place of the person who typed the names, so a solve of their own
  becomes the pair's; somebody who is only named joins the other one's place, and what they solved alone counts for nothing there.
  In everything else it changes nothing: an entry that exists only for a recording does not make its person "used" (`HasOnlineEntry`).
  Not covered, because there is no new member or a host decides anyway: the join link (always makes a new pair), an account put into the place it was
  invited to or claims (the team stays the same people), somebody who is in the pair already, and the sheet, the import and the advance
  pages. Somebody with a recording of their own who makes a **new** pair or
  team by names needs the host's word as well (`VenueTeamRecordings::needAHost()` looks at their own entry too): else they would take
  free people of the list out of the live round.
  A recording hangs on the pair's one row, so whoever joins such a pair has the round behind them too: their page says "You have solved this
  round already", their camera goes off (a page opened before has no word of it and loads itself again, once - `advance_panel.js`; `SignalOnlineEventPeopleChanged`, sent by the check-in, the confirmation - also the late one - and
  the take-back). A take-back never deletes a round entry with a recording, and such an entry is not handed to a substitute.
- **A host's yes into a pair that plays or has finished** is allowed - the fourth of a team may have solved with them from the
  start - but never by one tap nobody read. While the round runs `VenueTeamsInPlay` looks at the entry the new member would share
  (the team's, or the own one of somebody who plays alone and whose entry becomes the pair's): nothing is written, and the host reads
  "Round 2, Nora: finished already, in 48:12. Add Sam only if they solved it together" or "… playing since 14:02 …"
  (`VenueTogetherNotConfirmed`). "Yes, together" sends the same answer again with `together[]` = what was read (the entry, whether it
  plays or has finished, since when or in what time, and who joins), so whatever changed meanwhile is asked about anew. In the page's dialog; without JavaScript on a page of its own.
  An official result, or a joiner whose own phone plays, is refused as before.
- **The round is over and no host answered.** The page says "Your pair or team was not confirmed" and to write to the organiser (state
  `round.notConfirmed`, a field of its own: a page opened before the deploy reads what it read then; worked out when asked, so a Reset brings the question
  back). Another round of theirs to come, or one of theirs that ended later, goes first. At the time limit the page knows it by the clock
  (`waitsFor()` in compete_flow.js).
- **One read for a hall.** Every check-in tells every page of the event (`online.people`); each reads its lines at most every
  3 s, spread over 2 s (`paced_reader.js`). `PartnersOfEvent` works the answer out once for the event (`SharedAnswers`, 3 s, anew
  after every change of its people and every check-in that said something about partners). 150 check-ins in 15 minutes = 10 a
  minute: at the end 150 open pages make up to 1,500 reads a minute. Each on its own would be 3,000 statements a minute; shared
  it is two for each answer worked out (the state of somebody who is not in the round reads the same shared answer), so about 20 to 60 a minute (worst case 100: one every 3 s plus three changes for each
  check-in). `testAHallSharesOneReadOfThePartners`, `SharedAnswersOfAnEventTest`, `online-partners-panel-harness.mjs`.
- **Who may enter a round by a name.** Somebody without an entry in the round needs it to take people by link
  (`OnlineJoinWindow`, not with managed registration), the partner of the list as much as a new person. Two people the
  organiser entered need nothing.
- **One person per name**: "Wren" named for two rounds is one new participant.

**The hosts' page** (`online_venue_attendance`):

- **At the door** first: who can not get in without an answer. Who the person is and who each partner is
  (`_who_question.html.twig`): where it is clear (one free person of that name, or nobody of it) one line says what happens, with
  "Change"; only the rest is open. "Let in all", "Let in only ...", "Don't let in" in one row.
- **One word for what a host has to answer**: "Waiting for your answer" - at the door, for pairs and teams, in the hint above.
  While anything waits in another box the door never says "Nobody is waiting".
- **An ignored tap speaks.** A tap on a button the list moved less than 700 ms ago does nothing; "The list has just changed -
  tap again" stands over the page for four seconds (`ignoreFresh()`), so nothing moves again.
- **Pairs and teams to confirm** below (`_partners_to_confirm.html.twig`, `ConfirmVenuePartners`, POST `online_venue_partners`):
  these people are in. One name in one round = one tap on the right person; several = the same questions and "Confirm".
  "No partner for now" closes it and the round counts as "no partner yet". A question closes by itself when the pair comes about
  another way (`VenuePartnerQuestion::of()`).
- **A round that runs comes first** ("Pairs has started"), above the door, in a marked box of its own. Each running round is a
  question of its own (`ConfirmVenuePartners::$roundIds`), the later rounds of the same check-in wait on below. The same yes as before
  the start, with the same guards: nobody whose phone plays in the round, no second entry, no official result, no place in a full team
  (`VenueTeamPlanner::hostMayChange()`). It goes by itself when the round is over. At the door "let in all" makes the pairs of a running
  round too, and who waits there for a running round stands first. A wrong tap in a running round is put right on the participants
  sheet; "Take back" leaves such a round alone.
- **Said before the start**, never in the way of it: "3 pairs or teams to confirm" on this page, on the control room and on the Round
  Stopwatch (`_pairs_to_confirm.html.twig`, `pairs_to_confirm.js`, the live answer's `partnersToConfirm`; for an event with pair or team
  rounds only).
- **The list turns by the clock itself.** Every stopwatch write of a pair or team round tells the page; the moment it begins or its
  time runs out is no write, so the list says when that is (`data-venue-changes-at`, by the server's clock) and the page reads
  again right then.
- **Two people, one place.** A host let somebody in as the place kept for a picked account, and later the account says yes to its
  invitation. That links nobody (`AnswerCompetitionJoinInviteHandler`): a guest's result must not become the account's. The yes becomes
  a claim on the participants sheet, the account reads "Somebody has come under this name - the organiser will sort it out", and the
  person's row here says "... this place is theirs, but somebody else came under this name" with the way to the sheet. Approved = the
  account is linked **to the row the guest's link plays on**, so a host who learns that it is somebody else declines, or takes the guest
  back first; declined = the invitation is not available any more, and is never asked again. The guest's link goes on working either
  way. After a take-back a yes links as always. The other way round - the account said yes first - a guest cannot be let in as that row
  (`linked_to_account`).
- **Nothing is taken by default but what is clear**: an answer without a choice for an account holder, somebody who came or
  one of several is refused (`partner_not_chosen`). A host never moves somebody out of another pair (`partner_in_a_team`) and
  never pairs a phone that has its own online entry in the round (`partner_is_playing`; rare, as a person without teammates has no
  online entry in a pair round - `OnlineEntryHolder::rowOf()`). "Has an online entry" is one rule, `HasOnlineEntry::condition()` in
  SQL and `OnlineEntryRepository::hasOnlineEntry()` over it. A page from before somebody took the named person off the list gets
  "no longer on the list", nothing changed (`person_gone`).
- **"Already checked in" means checked in.** Somebody who only opened their personal link stands under "Missing" and is said to
  have "opened their link already"; somebody refused before "not let in before".
- **"Without a partner"** lists who is here and is entered in that round without a partner, or said "I don't know yet" for it
  (or got a host's "no partner for now"). Nobody else.
- **Attendance**: who was brought along stands under Arrived or Not on your list with "Came with ..." and no Take back until
  they check in themselves.
- **Take back** undoes exactly what `came_with` says: the pair it made goes, entries it made go (not one whose person came
  since or whose phone joined the round), new people who never came go. A pair somebody else joined since stays without this
  person. A running round and one with results never change. An open question goes with it.
- **Boards, people, lounge** learn of it by `SignalOnlineEventPeopleChanged`, cached lookups of the links touched go after
  the commit (`VenueCheckInOutcome::$changedTokens`).
- **Data**: `online_check_in_request.teams`, `came_with` and `partners_to_confirm` (jsonb, default `[]`, so an old container's rows
  and messages stay readable). An old container that answers such a request during the deploy lets in the person alone.
  Account deletion empties names picked from the account. Names never reach Sentry (`GenericObjectSerializer`).
- **Canaries**: Blocklist (co-puzzlers at the door), PrivateProfile (the line, its read and the pairs to confirm), Draft (the
  question on the form), HtmlEscaping. The line and its read need no case in Blocklist and Draft: they show a person's own pair
  by the organiser's names, as the round's team box does, behind the personal link (the right to see a draft's round).

## 10. Files and order

### Who owns what

| Branch | Parts | Owns | Needs |
|---|---|---|---|
| `venue-round` | D, §8 | `compete_controller.js`, `compete_flow.js`, `panels.js`, `templates/compete/*`, `OnlineBoard`, the four reads, `online_message`, publishing | A, C, V merged |
| `venue-profile` | B | `OnlinePeople`, player card, the profile's handlers | the seam |
| `venue-lounge` | F | `assets/online/lounge_*.js`, `src/Services/Lounge/`, moderation page | the seam, V |
| `venue-studio` | E | `online_stage*`, `stage_panel.js`, `host_publisher.js` | the seam, V |
| `venue-extras` | H, I | their tables and pages, the desk's section, the export | A |
| `venue-teams-check-in` | check-in | the form on `/play`, `CheckInToVenue*` | A |
| `venue-ranking` | K | `src/Services/Leagues/Ranking/`, its pages, `league.kind` | nothing |
| `venue-recorded` | J | `advance_*.js`, its pages and handlers | G, the seam |

**Pages several branches add to.** One branch owns the file; every other one brings its own partial and adds one include
line, nothing else:

| Shared | Owner | Who adds a line |
|---|---|---|
| `templates/compete/_panels.html.twig` | `venue-round` (all mount points come with the seam) | E, F, I (winner's card), J |
| Public results page of a round (`event_round_results`, `edition_round_results`) | `venue-extras` (H) | G (time-lapses), I (winners) |
| The venue's page `/play/{slug}` | A, then `venue-teams-check-in` (the form) | H ("Send your time"), I (winner's card) |
| Online timing: round settings and links page | `venue-round` ("publishes itself") | H (days for sending in), J (people who may), the season piece below |
| Results desk and its export | `venue-extras` (H) | J ("N results come in after the end") |
| Moderation page | `venue-lounge` | D's messages (a partial of `venue-round`), I (link) |
| `OnlineResultConfirmation` | `venue-round` | B (one line: queue the profile result) |
| `OfficialRoundResultsPublished` | unchanged | B and K each add **their own** handler; neither edits `NotifyWhenOfficialRoundResultsPublished` but B, for its text |
| `LiveVideoScope`, `LiveVideoVoices` | `venue-lounge` | nobody else |

### Does section 9's order keep section 1's dates?

Not as it is. Wave 3 holds five branches, the rule allows three at once; E and F wait for a whole `venue-round` although
they need only its seam; and four parts that need nothing of the video stand at the end. Proposed:

| When | Branches (at most three) |
|---|---|
| now - 8 January | A and C into main; `venue-privacy`; `venue-ranking`; the **seam** of `venue-round` as its first pull request; the 300-connection test |
| 8 - 20 January | `venue-round`, `venue-timelapse`, `venue-lounge` F1 |
| 20 January - 1 February | `venue-profile`, `venue-lounge` F2, `venue-extras` (H, then I) |
| 1 - 10 February | `venue-studio`, `venue-recorded`, `venue-teams-check-in` |
| next | `venue-lounge` F3 (tables), and whatever moved |
| from 10 February | no new parts: the walks and reviews of venue.md §11, repairs |

| Part | Date in §1 | Judgement |
|---|---|---|
| A, C | 15 Jan / 1 Feb | holds, both are in review |
| D, B | 1 Feb | D holds if the seam is in by 8 January. B is tight: it cannot be finished before D's window |
| G | 1 Feb | open until the seconds of rendering per video are measured |
| E | 10 Feb | holds for host, slides and screen sharing; not for all scenes |
| F | 10 Feb | voices, chat, moderation, cameras hold. **Tables are at risk** |
| H, I | 10 Feb | holds, can be earlier |
| Pairs at check-in | none in §1 | 10 Feb; not needed for events with individual rounds only |
| K | 14 Feb | holds with the import; the calculated points need the formula by mid January |
| J | 14 Feb | **at risk**: it waits for G, and ready on 14 February it misses the full walk-through before the first event, which has to happen about then. Wanted by 10 February, or walked through on its own |

**The order is by priority, and nothing leaves the list** (Jan, 2026-12-17). The branches above run one after another, at most
three at once, and the next one starts as soon as a place is free - earlier than the table where possible. With the
first event on the 24th, the two weeks from 10 February belong to the walks, the reviews and repairs of venue.md §11. A piece
still in work on that day is finished after the event and stays switched off for it. The same goes for what **Built last**
names. On **1 February** we look at the table once more and tell the organiser what the first event will and will not have.

After the last part the open items of `docs/TODO.md` about online events follow, by the same rule.

### Found while designing: setting up a season

An organisation plans a dozen dates at once, but online timing was switched on **round by round**: "Duplicate" and the
series' dates left it out. For a season in the venue that is the same form a dozen times, and one forgotten date has no
cameras. Built as described here.

### As built: season (2026-12-20, branch `venue-season-setup`)

**"Duplicate" takes the settings along** (`OnlineRound::copyTo()`, called by `DuplicateCompetitionHandler` for every round
that uses online timing; the duplicate page says it in two lines, only for such an event). Every column of `online_round`
is decided; `DuplicatedOnlineRoundTest` fails for a new column until it is in `copyTo()`, in its list and in this table:

| Column | The copy | Why |
|---|---|---|
| `camera_mode`, `confirmation` | same | how people take part, how results are confirmed |
| `publishes_itself`, `unofficial_days` | same | settings of the round |
| `asks_ready` | same | the "I'm ready" step on or off (`ready-step.md`) |
| `extra_minutes` | same | extra time after the limit (`extra-time.md`) |
| `calls_while_puzzling` | same | the others' cameras while people puzzle (`call-while-puzzling.md`) |
| `calls_while_puzzling_since` | its own | the moment of the copy: everybody is asked anew |
| `detection_mode`, `unfinished_measure`, `missing_piece_rule` | same | settings of the round |
| `video_enabled`, `participants_see_each_other`, `studio_enabled`, `recording_enabled` | same | who sees whom |
| `join_closes` | same | a preference; it counts once the copy has a join link |
| `advance_access`, `advance_limit`, `advance_after_days` | same | who may solve offline and for how many days after the round, as a way - the chosen people are not copied |
| `advance_ever_allowed` | worked out: `true` while the copied way allows it | that the first event allowed it once and took it back means nothing where nobody has solved yet |
| `advance_from` | moved with the date | a day of the first event means nothing in the copy. Moving an event's date with its rounds moves it too (`OnlineRound::moveAdvanceFromBy()`), unless the day has come |
| `advance_token` | a new one (only for the private link) | the old address stays the first event's |
| `id`, `round_id`, `enabled_at`, `enabled_by_id` | its own | |
| `join_open` | `false` | the copy has no join link; turning it on opens its rounds (`EnableOnlineJoin`) |
| `youtube_url` | empty | one broadcast |
| `reference_image` | empty | the picture of one puzzle, and puzzles are not copied |

Never copied: personal links, entries, media, stage, chat, giveaways, check-ins, people chosen to solve in advance, and the
event's join link - they hang on people or on the event, not on the settings.

**The event's other online settings** (2026-12-28): its own door (`competition.online_door`) and the lounge's switches
(`online_lounge`, `DuplicateCompetitionHandler::copyLounges()`) come along too - the lounge had no row in the copy, so one that
was closed opened again. `closed_at` is copied only when no round of the day had started by then
(`LoungeDay::wasClosedBeforehand()`): closing it at the end of the evening says nothing about the next one. `kept_open` is
about the one evening. `DuplicatedEventDecisionsTest` guards everything that hangs on an event, not `online_round` alone.

**"Online timing for all dates"** (`series_online_timing`, `/en/online-series/{seriesId}/timing`): for whoever may edit the
online series. Reached from the series' ⋯ menu, its Dates page ("More"), the Online timing page of each of its events and
"All set" of the event wizard.

- The settings once: how people take part, results, live video (while it is configured and with the camera), the rest behind
  "More settings". Then the coming dates with a tick per round, all ticked at first, and "Tick all" / "Untick all".
- Proposed are the settings of the series' round that was set up last (`OnlineRoundRepository::lastSetUpOfSeries()`: the
  latest `enabled_at`, then the latest id - also a round turned on by itself, and as its settings are now), and one line
  says so: "Same as <round>, <day>". So the rounds left out, the dates after the 24th and next spring's dates get what the
  season has. A series without any starts from the defaults below.
- A number the browser refuses opens the closed part it stands in, here and on the single round's page
  (`online_round_settings_controller.js`) - else the button did nothing without a word.
- `OnlineSeasonRound` is the one rule for what happens with a round, for the page and the handler: `free`, or left alone as
  `in_use`, `started` (its clock was set or its planned start has passed; an unknown day = the last of its week, a day without a
  time = its end),
  `pick_format`, `no_time_limit`, `in_person_event`. A round left alone is shown with the reason and, where it helps, a link
  to its settings. Dates without a free round are folded below.
- `SetUpOnlineTimingForRounds` (event id => rounds, the settings) is all or nothing: every event must be one the player may
  edit and a date of this series, every round that event's, else nothing is written. A round that is not `free` any more is
  left as it is and counted, so the same message again changes nothing. It holds the participants lock of every event.
- The rules of turning on and of the settings live in one service, `OnlineRoundSetUp`, shared by `EnableOnlineRoundHandler`,
  `UpdateOnlineRoundSettingsHandler` and the season handler. Dispatching those two messages per round would have meant
  several reads for each of 144 rounds; the service reads nothing per round.
- At most 24 dates at once (`MAX_DATES`, like "Add several dates"), any number of rounds each. With more coming dates the
  page shows the nearest 24 and says how many come next. Statements: one for the page's list; for a set-up of 24 × 6 rounds
  see `SetUpOnlineTimingForRoundsHandlerTest`.
- There is no turning off for a season, as there is none for one round. "Who competes" of a round with online timing can
  still be changed while nobody is in it (`EditCompetitionRoundHandler`) - else a copied round would be stuck. Somebody is
  in it with an entry, a team, an unofficial result of the round, or - a solo round - a check-in waiting for a host at the
  event (a request names the event only; a yes enters the person in its solo rounds).

**What is proposed for an organisation with a venue**: camera + automatic results + live video (while the server has it)
+ "Participants see each other" ticked - **on by default since Jan's decision of 2026-12-20** (the lounge's puzzle wall);
the organiser can untick it, and existing rounds are not changed. Every puzzler of such a round reads on Get ready,
above "I'm ready", who can watch their camera (`compete.checklist.watched_*`,
`compete_flow.js` `cameraWatchers()` from the state of the round shown: live video, see each other, camera round - never
a new line during the round). On this page
(`OnlineRoundSettingsFormData::proposed()`) and in the wizard's Extras, behind its switch (off as for everybody:
creation-wizard.md "Extras"). "With a venue" = the organisation has one, open or
not - the rule `EnableOnlineRound` already had: a venue is opened on the day, a season is set up weeks before. Only a
proposal: visible, changeable, and nothing an existing round has is touched. Everybody else is proposed the simple timer.

## 11. Open

Decided by Jan, 2026-12-17:

- [x] A venue round publishes its results by itself at the end (§2), at the latest after 30 minutes; a switch per round
- [x] The result reaches the profile **right after Done**; a puzzle the organiser keeps secret keeps the result hidden until
      its reveal (§1)
- [x] The ranking is built on top of the leagues, as a second kind of league in their configurable system (§8)
- [x] Nothing is dropped when time runs short; we build on by priority (§10)

- [x] Who may solve in advance is the host's choice: people they choose, everybody with a private link, or everybody in the
      event (§7)
- [x] The first try is asked in the window and **never preselected** (§1)
- [x] The own video of a solve in advance may be downloaded as soon as it is ready (§7)
- [x] Name collisions are prevented, in the ranking and at check-in (§8, §9)

To try or measure, before the part starts:

- [ ] Microphone and camera for two hours in both apps on real phones, with sound from the room (D, F, J)
- [ ] Sharing a screen in Safari 27 on an iPhone and an iPad, and in our iOS app (E)
- [ ] 150 pages with chat, board and `venue` reads during the 300-connection test (D, F)
- [ ] Apple's guideline 5.3 for giveaways (I)
