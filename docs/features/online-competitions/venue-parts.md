# The online venue - design of the remaining parts

The plan, its decisions and the parts V, A, C and G are in [venue.md](venue.md). This file designs the rest: **B** player
cards and the result on the profile, **D** the round as the puzzler sees it, **E** stage, **F** lounge, **H** unofficial
results, **I** giveaways, **J** a solve recorded in advance, **K** the organisation's ranking, and **pairs and teams at
check-in**. Nothing here is built yet.

Where this file says "proposed", Jan has not decided yet; the open ones are listed in §11. Everything else follows from
venue.md or is a technical choice the branch may change with a reason.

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

**New reads for the participant**, beside `state` (which stays small) and the heartbeat (which stays exactly as it is; a
characterisation test pins its keys). All are stateless, behind the personal link, with the limits of the existing API:

| Read | What | Shared or personal |
|---|---|---|
| `GET /api/compete/{token}/people` | who takes part: participant id → what the viewer may know (part B) | personal |
| `GET /api/compete/{token}/board` | the round's live results: ids, places, times (part D) | the same for everybody, cached 2 s in Redis |
| `GET /api/compete/{token}/venue` | stage, voices, raised hands, tables (parts E, F) | the same for everybody, cached 1 s |
| `GET /api/compete/{token}/messages?after=` | messages the viewer may read (parts D, F) | personal |

The shared answers hold **participant ids only, never a name**. Names come from `people`. So one cached answer serves
150 pages and no name of a private or blocked player can slip into it. A row whose id is missing in `people` is not
drawn, and the places around it keep their numbers - the same rule as `OfficialEntrantsView`.

**Live updates** are data-free signals; the page then reads again. `online.board`, `online.message` and `online.venue`
go out on the round's public stopwatch topic, which every phone follows already (like `online.puzzle`). A page waits a
random 0-2 s before it reads and reads each thing at most once per 3 s. Without a live stream it asks every 20 s, only
for what is on the screen. The same JSON without names is served to the hosts' pages by `online_live`.

**For every part, not repeated below:** texts in 6 locales; no second Back in the apps (`web-back`); branches by
`is_native_app()` / `is_ios()` / `is_android()`; white cards with the soft shadow; plural texts in
`OnlinePluralMessagesTest`; `hidden` never together with a display utility; the personal link and every new token in
`OnlineTokenRedactor`; migrations generated and only additive; every write of participants, entries or official results
under `CompetitionParticipantsLock` (`SerializedByLockMessagesTest`); typed text set as `textContent`, in Twig escaped
(`HtmlEscapingCanaryTest`). A new table with somebody's data gets its line in the account deletion and in the prune.

**Microphone and camera in the apps.** Both shells grant them to our own site after the system's question, with the
permission texts in place. Nobody has tried the microphone on a real phone yet; the phone test in January does. The apps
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
  (`result_to_profile` of the privacy branch). A guest sees instead: "Sign in and your result goes to your profile."
- **The window after Done** says what will happen: "Goes to your profile when the results are published." with the same
  switch, so it can still be turned off.

### The card's data

`OnlinePeople` (service) is the one place that decides: one statement for the event's participants, then the viewer's
rules. Three cases:

| Person | In `people` |
|---|---|
| Shown | name, flag, avatar, `following`, `card: true` |
| Private, the viewer is not on the list | the masked name the official results show, nothing else, no card, **no player id, no code, no avatar address** |
| Blocked by the viewer | missing |

The viewer is the player linked to the personal link's participant, read from the link and never from the session. A
guest is nobody: sees what a signed-out visitor sees. Hosts get the organiser's view, as on the control room today.

`GET …/people/{participantId}/card` gives the rest when a card opens (rating from `GetPlayerRatingRanking`, level from
`GetXpProfile`, badges from `GetBadges`, all for that viewer). Hosts use `online_live_card`,
`/en/online-competitions/{competitionId}/people/{participantId}/card`. Both answer 404 for a person without a card.

### The result goes to the profile

**When: the moment the round's results are published.** That is the moment "Add to my profile" exists today, and it
keeps three promises at once: the round is over, so no follower's feed shows a time or a picture of the puzzle to
somebody still solving; the host had a chance to correct; a secret puzzle is out. Publishing itself is §2 "Publishing".

1. `OfficialRoundResultsPublished` already runs once per publish and per later result. Beside the notification it now
   queues `AddOnlineResultToProfile {roundId, participantId or teamId}` for each entry of an online round whose person
   left the switch on.
2. The handler asks `OfficialEntryTimePrefill` - the same service the "Add to my profile" form uses - whether this entry
   is offered to this player now. It is the whole rule: public event, published, one revealed puzzle, linked, no time in
   the round yet, the team's people. Nothing is decided twice.
3. It dispatches the unchanged `AddPuzzleSolvingTime` (or `AddUnfinishedPuzzleSolvingTime`) with the round, a fixed
   `timeId` made from entry + player (a repeated message changes nothing) and `createdVia = online_round` (new case of
   `SolvingTimeSource`, so it is left out where other automatic sources are). Pattern to copy:
   `ReleaseHiddenResultHandler`, including its list of refusals that are final.
4. `OfficialResultPublished` then says "Your result is on your profile" instead of "Add it". When the add was refused
   (already too many people, a first try taken, too fast…) the old text with the prefilled form stays. Nothing is lost
   silently.

The message is `HandledOutsideTransaction`: it reads the photo from the store first.

- **Correction by the host after that:** while the player has not touched the result (same time, same people), the profile
  follows through the unchanged edit message. Touched: it stays, and the player is told that the official time is another
  one. The link between the two is `online_profile_result` (entry, player, time id, seconds written).
- **The official result taken away:** the profile's result stays. It is the player's.
- **First try:** the window after Done asks "Was it your first time with this puzzle?" It is preset to yes only when the
  puzzle was secret until the start and MySpeedPuzzling knows no earlier solve (proposed, §11). No answer = the preset.
  `FirstTryAssessor` has the last word; a conflict adds the result without the mark.
- **Pairs and teams:** one result for the whole team, added by the captain when linked and switched on, else by the first
  linked member who switched it on. The others are filled in exactly as the form does it today (a private or blocked
  member comes as a guest). A member who has the switch and turned it off comes as a guest too.
- **A guest who signs in or claims later** (`compete_connect`, the claim link) goes through the same message right after
  the link is made, when the round is published. The connect page shows the switch first.

### The photo

- The camera device takes the sharpest still 1-4 s after the tap (venue.md). It is a normal evidence medium of a new kind
  `finish_still`. The window after Done shows it with **Remove** and **Choose another**: the other stills of this finish,
  or a picture from the phone through the existing photo upload (signed in only; a guest chooses among the stills).
- "Show to others" sits beside it, set from the player's own default. The choice is stored on the online entry
  (`result_photo_media_id`, `result_photo_choice` = auto / none / chosen, `result_photo_public`) and may change until
  the result is added. Then the result's own page is the place.
- Adding copies the file into the result's own storage through `ImageOptimizer` like any photo, then
  `SetResultPhotosPublic`. So the 7 days of the evidence do not matter. A photo that cannot be read delays the add and is
  tried again for an hour; after that the result is added without it and the notification says so.
- No camera, simple timer, or photos declined: no photo, no empty place in the window.

### Offline, video down

Nothing here needs video. The switches are kept on the device and sent when it is back; the last one sent wins. Without
`people` the page shows places and times with "…" for the names, and asks again.

### Data, messages, files

- `competition_participant.online_result_to_profile` (null = never asked, **then nothing is added by itself** - also
  everybody of rounds before this feature), `online_profile_result`, the three columns on `online_entry`.
- `ChangeOnlineResultToProfile`, `ChooseOnlineResultPhoto`, `AddOnlineResultToProfile`, `FollowCorrectedOnlineResult`.
- Branch `venue-profile` owns `src/Services/OnlineRounds/OnlinePeople.php`, the profile handlers,
  `assets/online/player_card.js`, `templates/compete/_player_card.html.twig`. It does not touch the add form or its
  handlers. `participant-linking.md` §10.1 ("the result is never added automatically") and `official-results.md` change
  with it.

### Tests

`BlocklistCanaryTest`, `PrivateProfileCanaryTest` (grep the player id in `people`, `board` and the card),
`DraftCanaryTest`, `ParticipantNamesCanaryTest`; `NotifyWhenOfficialRoundResultsPublished` tests; the coverage tests that
list the sources of results (duplicates, suspicious times, tracker-less rows). Cases: published twice; own time exists;
secret puzzle not out; pair with a private partner; guest claims after a week; host corrects before and after an edit.

**Cut first:** following a correction, "Choose another", badges on the card. **Never:** the masking.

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
| Hear the talk | off | on the device |
| Beeps before the start | on | on the device |
| Add my result to my profile | on | server (part B) |
| Make my time-lapse | by part G | server |

- "Test my microphone" opens it, shows a level bar for 10 s and closes it. Nothing is sent. Its tap also asks the system
  for the permission now, so the question does not come in the lounge.
- A device that only holds the Done button sees the switches without the camera; a camera-only device sees the camera
  without the switches. The simple timer sees the switches, no camera.
- "I am ready, go to the lobby" is today's "I'm ready". The lobby is today's waiting screen plus "96 of 150 people are
  ready" (from `board`), the hosts' last message, the stage (part E) and "Change my settings".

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
- **Hear the talk**: on = the page plays the voices that may be heard (`voices`), off = it subscribes to none. Off takes
  effect at once (the element is muted). No pictures while solving, only sound. On two devices it plays on the one with
  the sound.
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
4. Live results, the full list.
5. "Join the talk": opens the lounge and asks for the microphone there. "Go to the lounge" without it. Until part F is in,
   this row is missing.

It can be closed and opened again ("My result") from the lounge and from the screen after the round. "Keep puzzling" and
the pieces question at time-up stay as they are.

### Live results: what counts

`OnlineBoard` (service, cached per round) joins official results with the finishes not official yet:

| State | Shown |
|---|---|
| Official result | place, time |
| Done tapped, undo running or not confirmed yet | place and time, marked "just now" |
| `waitsForHost`, or the round is in review mode | time, "waiting for the host", no place |
| Not finished at the end | pieces, after everybody with a time |
| Undone or taken out | the row goes |

Places follow `OfficialResultsRanking`, so nothing jumps when a time becomes official. One finish per entry by
`OnlineFinishRule`. Before the start the same answer holds `{ready, total}`. A new "just now" finish sends the signal
at once. Rounds with several puzzles show what their official results show; no puzzle names are in the answer.

Only people of the event with a personal link, and its hosts, see this before publishing.

### Publishing

The public results page shows a round only after `PublishRoundResults`, today a host's click. For the venue (proposed,
§11): a round with automatic results **publishes itself** once its clock has ended, the time-up questions had their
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
  room. §8 of venue.md (download, duplicate) stays in it.

### Tests

Characterisation tests stay untouched. New: board = official ranking for the same times (parity), one shared answer for
two viewers, a budget of 2 statements on a cold cache and 0 on a warm one, practice sends nothing, message kept offline
with its moment, publishing (waits, gives up after 30 minutes, never after an unpublish). `SecretPuzzleRoutesTest`,
`DraftCanaryTest` and the two privacy canaries get the new reads.

**Cut first:** practice steps 2 and 4, the microphone test, message history. **Never:** live results, the window, the
message to the hosts.
