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
  is on air, "Go live" / "Off air", microphone and camera, Share my screen, the slides, the people asked to the stage,
  the hosts' message form, counts (ready, solving, finished). Tabs Lounge - Stage - Moderation like the mockups.
- **Puzzlers before the start**: the stage above the clock in the lobby; the round's clock and the countdown are always
  in front of it. At "10" it goes away by itself.
- **During the round**: no picture. Sound only with "Hear the talk".
- **After Done**: the stage is the big tile of the lounge (view "Speaker").
- A camera-only device never shows the stage; the Done device does, or the computer of the same person.

### Scenes

| Scene | What | When |
|---|---|---|
| Host | the host's camera, with people on the stage beside it | first |
| Presentation | the slide or the shared screen big, the host small | first |
| Results | the live results, drawn by the page itself from `board` | first |
| Puzzle wall | up to 16 puzzle cameras the host picks, or "closest to the end" by hand | second |
| Side by side, Winner | two cameras with their times; the winner's card and photo | cut first |

Showing a wall to people **still solving** is impossible by design: they get no pictures during the round.

### Showing something to everybody

Three ways, in this order on the page:

1. **Slides - work on every device, phones included, and without video.** The host uploads pictures (JPEG, PNG, WebP,
   up to 60, 10 MB each) on the stage page at any time before the event and sorts them. A PDF is turned into pictures in
   the host's browser (pdf.js, its own lazy chunk) and uploaded the same way; the page says how to save a PowerPoint or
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
  "We'll be right back" with the event's logo. Slides stay.
- Between two rounds of a day the stage stays on; it belongs to the event day, like the hall.
- "Off air" mutes the hosts for everybody at once (pages mute the element).
- Guests without an account: nothing is different.
- Blocked host: voice stays, no name and no picture (the rule of venue.md §2).

**Video down:** slides, results and messages go on. The stage page says "Video can't be reached. Slides and messages
still work."

### Data, messages, files

- `online_stage` (one per event day: scene, slide, screen host, spotlight ids, number, changed at/by), `online_slide`
  (event, position, file, size, `not_before_start`), files in the venue's store, deleted 30 days after the event.
- `SetOnlineStage`, `AddOnlineSlides`, `ArrangeOnlineSlides`, `RemoveOnlineSlide`. The existing `InviteToStudio`,
  `AnswerStudioInvite`, `EndStudioGuest` get the place.
- Branch `venue-studio` owns `online_stage*` (PHP, templates), `assets/controllers/online_stage_controller.js`,
  `assets/online/stage_panel.js`. Today's `online_studio_controller.js` is not rewritten: the publishing of camera and
  screen is moved out of it into `assets/online/host_publisher.js`, used by both.

### Tests

State: order of clicks, fall-back, refusal before the start. `SecretPuzzleRoutesTest`: the `venue` read never holds the
next slide or a held-back one. Draft events: hosts only. Browser walk with two hosts (computer + phone) and one puzzler.

**Cut first:** side by side, winner, "Next" preview, the puzzle wall, the PDF conversion (pictures only, the page tells
how to export). **Never:** slides, screen sharing from a computer, the host's camera and voice before the start.

## 4. Part F - lounge, chat, tables, moderation

### Who gets in

Everybody whose run is over: own standing Done, time-up, or the round ended; people of the event who are not in the
running round; hosts. Somebody **still solving cannot get in or write there**, the server refuses (`still_solving`). An
undo takes the person back to the round: microphone closed, table left. It opens with the first round's start and closes
2 hours after the last round (the host can close it sooner or keep it, at the latest when the venue's window ends).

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
  not forced → the voice is open; else the hand is raised and the page shows "You are 3rd in line".
- The voice is open only when the server says so. A page that unmutes without it is heard by nobody, because nobody
  subscribes to it. The button shows the truth: "Waiting for the host".
- Turning the microphone off frees the place. A page gone for 45 s (heartbeat) frees it too. The first hand in line is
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
"Moving to Table 2"). At a table everybody hears everybody; no hands.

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
   "Take out for the rest of the event" (`LiveVideoBan`). A ban is by person: all rows and devices of the same player,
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

**Cut first:** tables (F3), applause, "Knock first", the log's page. **Never:** voices with the limit, chat, report, take
out.

## 5. Part H - unofficial results

Somebody who did not take part live: a time for the record, beside the ranking and never in it.

### Who sees what

- **Everybody**, on the round's results page after the official ones: "Unofficial results", sorted by time, **no
  places**, a line what it means. Also on the board's full list once the round is published.
- **Hosts**: a section of the results desk (`results_desk`) - Add (name or somebody from the list, time or pieces, note),
  waiting ones with Accept / Refuse / Correct, take out.
- **The absent participant**: "Send your time" on their personal link and on the venue's page `/play/{slug}`, after the
  round's end. The second way is the usual one: passcode + name, as at check-in.

### Steps of the absent one

Which round (those that ended and that they have no result in) → time, or "not finished" with the pieces → optional photo
and a note to the hosts → "Sent. The organiser will check it." They can change it until it is accepted. The answer is
seen on the same page; a signed-in player also gets a notification.

### Rules

- Open from the round's end for 14 days (a number in the Online timing settings, 0 = off). Before the end nothing is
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
**Cut first:** sending it in (the host adds by hand), the photo. **Never:** the host's way.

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
drafts. **Cut first:** the rolling names on the stage, pictures, choosing on the results page (the personal link stays).
**Never:** draw, winners with the results, choice.
