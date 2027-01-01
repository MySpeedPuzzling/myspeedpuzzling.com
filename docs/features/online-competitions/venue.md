# The online venue - technical plan

An organisation runs a whole online competition inside MySpeedPuzzling: one lasting address, check-in, cameras, a
studio, a lounge after the round, time-lapses. Web, iOS and Android; guests and players with an account. First real use:
end of February 2027, 150 puzzlers.

**Status:** plan, reviewed 2026-12-17. Part V is on main (the only live video since 2026-12-20, on where `REALTIMEKIT_*` is set - [live-video-operations.md](live-video-operations.md)), A (address, passcode, check-in, attendance - §3 "As built: A") is built, C (two devices) is built - §4 "As built" -, the rest is not built. What exists already: [README.md](README.md), [STATUS.md](STATUS.md).

**Decisions (Jan, 2026-12-17)** - they replace the rule "open source and self-hosted only" for live video and for the
venue's files:

- Live video = **Cloudflare RealtimeKit**, one provider. LiveKit is gone (2026-12-20, §2.4).
- Photos and videos of online rounds = **Cloudflare R2**. The site's other photos stay where they are.
- One person may use **one or two devices**. Guests need no account.

**Product decisions (Jan, 2026-12-17):**

- A result goes to the player's profile by itself when they joined with their MSP account, **right after Done**. While the
  organiser keeps the puzzle secret (the round puzzle's own setting), the result stays hidden and comes out at the reveal.
  Each person has a switch on the get-ready page, on by default ([venue-parts.md](venue-parts.md) §1).
- A round publishes its results by itself at the end; a host's click stays possible (venue-parts.md §2).
- A Done becomes the official result after its undo, also in camera rounds. Organisers can still correct it or choose review.
- A guest who types the name of a participant linked to an account is let in by the host as a new person (§3) - never into
  the account holder's entry. Signing in on the waiting page is their way there.
- A substitute ("I'm playing instead of …") takes over the rounds the host ticks, the next one already ticked; the original
  keeps the others and, while one is left, their personal link (§3).
- The privacy texts naming Cloudflare are written now, in their own branch (§7).
- Retention: time-lapse pictures 7 days, videos 30 days, chat 30 days.
- Others watch a time-lapse while the owner allows it, for as long as the video exists. Downloading stays the owner's.
- Time-lapses are free for every participant, guests included.
- In the lounge people unmute freely until 12 microphones are open, then they raise a hand.
- **The finish photo becomes the result's photo** when the result goes to the profile and the camera was on. The
  window after Done shows it with "Remove" and "Choose another"; it is the sharpest full-size still 1-4 s after the tap
  (hands off the puzzle), taken by the camera device when it learns of the Done, so also for a Done on the other device.
  The get-ready switch covers result and photo; a guest's photo goes along when they claim the result later. **Who sees
  it follows the player's own "Show to others" setting**, like every result photo: others see it only if that is on for
  new photos, or is switched on in the window after Done, where the switch sits next to the photo.
- The venue's files are stored in the **EU** (R2's `eu` jurisdiction, §6).
- **A Done made offline keeps its original moment** (saved on the device first, the same event sent until acknowledged -
  built). No client clock can be proven, so the gain is limited instead: the most anybody can win by claiming an earlier
  moment is *arrival minus claimed moment*. Up to **15 s** the result becomes official by itself; more = "waiting,
  offline" and a host confirms it with the photos. The moment itself is never changed. Built with part C - §4 "As built",
  "A late Done".
- The 300-connection test runs on rented servers (§2.5).
- The solve recorded in advance (J) and the organisation ranking (K) are ready **before 24 February** too.
  The ranking is a second kind of **league**, inside the leagues' configurable rules (venue-parts.md §8).
- **Nothing is dropped when time runs short.** The parts are built one after another by priority, at most three at once; what
  is not ready for the first event stays switched off there and is finished after it. The open items of `docs/TODO.md`
  about online events follow.

## 1. Parts

| | Part | Built on | Ready in the sandbox |
|---|---|---|---|
| V | Live video on RealtimeKit | `assets/online/realtimekit_session.js`, `src/Services/LiveVideo/` | 15 January |
| A | Lasting address, passcode, check-in, attendance | join link ([join-link.md](join-link.md)) | 15 January |
| C | Two devices of one person | personal links, `RecordOnlineEntryEventsHandler` | 15 January (pairing), 1 February |
| B | Player cards, result to the profile | `PrivateProfileAccess`, `HiddenPlayers`, "Add to my profile" | 1 February |
| D | Get ready, practice, Done with undo, live results, hear the talk | `compete_controller.js` | 1 February |
| G | Time-lapse | `media_outbox.js`, `OnlineEntryMedia` | 1 February |
| E | Studio and stage | `online_studio_controller.js` | 10 February |
| F | Lounge with moderation | new | 10 February |
| H | Unofficial results | official results | 10 February |
| I | Giveaways | new | 10 February |
| J | Solve recorded in advance, checked by a host | personal links, time-lapse pictures | 14 February |
| K | Organisation ranking | leagues' rules (`LeagueRules`) | 14 February |

The design of B, D, E, F, H, I, J, K and of pairs and teams at check-in is in **[venue-parts.md](venue-parts.md)**.

## 2. Live video (V)

### 2.1 Measured on 2026-12-17

Headless Chromium against real meetings, `@cloudflare/realtimekit` 2.2.0, 4 people at most.

| Question | Answer |
|---|---|
| May the page publish its own camera track? | Yes: `init({defaults: {audio: false, video: false}})`, `join()`, `self.enableVideo(track)`. Our own frame grabbing ran on beside it |
| Who stops that track? | **RealtimeKit does**: `disableVideo()` and `leave()` ended the track we passed. With `track.clone()` our camera stayed live. Always publish a clone |
| Two devices of one person? | Two keys of one participant join together: two peers with the same `userId` and `customParticipantId` |
| Can the server stop one puzzler from watching another's camera? | **No.** Any participant can subscribe to any peer. Hiding cameras is only a matter of our page |
| Can the host open one microphone while people are connected? | `updatePermissions()` had no effect in our tries. The stage works, but taking somebody off it also takes their **camera**. A role change by REST works after a new key and a new join (about 2.4 s) |
| Can the host mute a speaker, or stop a camera? | Yes, one person or everybody, and muting leaves the camera on. **But the person can unmute at once**, also after "mute all, no unmuting" |
| Is a kicked person out? | No, the old key joins again. **Deleting the participant** by REST refuses it |
| Does a role change keep the key? | No, the old key dies. A key from the refresh endpoint is valid for 100 days unless told otherwise |
| Joining time | about 2 s, once 18 s on a busy computer |

| Does a page load only what it asks for? | Yes, with `init({defaults: {viewMode: 'MANUAL'}})`: nothing arrives until `participants.subscribe([peer], ['audio'])` or `['video']`. Switching to `MANUAL` **after** joining still let everything in |
| And stop loading? | `unsubscribe([peer], ['video', 'screenshareVideo'])` - both kinds, or nothing happens. The track goes 10-15 s later, so the page hides or mutes it at once itself |
| Does the page know who speaks or films? | Not for peers it has not subscribed to (`audioEnabled` stayed false). That state comes from our server |

Second round of tests the same day (branch `venue-video`, 4 people at most, about 35 connection minutes = wall time × connections):

| Question | Answer |
|---|---|
| Does a role's `max_video_streams` limit `MANUAL`? | **No.** With `max_video_streams` 1 (phone and desktop) a host subscribed to two cameras and got both in full size. The value only sizes the SDK's own grid modes |
| May a page ask for the small layer of one camera? | **No public option; we ask through the SDK's own request since 2026-12-19** - see "Layers" below. The SDK's hint (`participant.registerVideoElement(video)`) does not hold: it asks with `priorityOrdering: asciibetical`, so the server climbs back to the large layer by itself |
| Does a voice stop after `unsubscribe([peer], ['audio', 'screenshareAudio'])`? | **Yes, but 14 s later**: the sound kept arriving and playing for 14 s, then the track ended and `audioEnabled` went false. Cameras: 10 s. So the page silences a voice itself at once (element muted), the unsubscribe only saves the data |
| Does the key refresh take `expires_on`? | **Yes**: `POST …/participants/{id}/token {expires_on}` gave a key ending exactly then; without it 100 days. Creating the participant takes `token: {expires_on}` too. An expired key is refused at join (`ERR0004`, "expired"). **A connected page stays in after its key expires, but cannot reconnect** - so the key covers the whole round, and the page asks for a new key when a reconnect fails |
| Do peer ids change on reconnect? | **Yes, always**: a reload, and also a lost and regained connection of the same page (new peer id; after a lost connection `peerIdBeforeReconnect` named the one before, on both sides - measured again 2026-12-20, SDK 2.2.0, it was empty in the first measurement, so nothing may rely on it). After a reload the old peer stays listed for about 10 s beside the new one, same `customParticipantId`. Subscriptions follow `customParticipantId` and are made again on `participantJoined`; on a short connection loss the SDK kept the subscription by itself |
| Does the page know who films or speaks without subscribing? | **Yes**, `participant.producers` (`kind`, `screenShare`, `pause`) is filled for every peer; a muted microphone or a stopped camera shows `pause: true`. The documented `videoEnabled` / `audioEnabled` stay false until subscribed |
| Is a hidden viewer hidden? | Yes: puzzlers and hosts do not see a `hidden_participant` peer at all; it sees everybody. Its `enableVideo()` did nothing (role without camera) |
| Microphone on and off (push to talk) | `enableAudio(clone)` 130 ms the first time, then 1-2 ms; `disableAudio()` with our own track keeps our microphone live |
| Another camera while publishing | `enableVideo(newClone)` while one is on is ignored; `disableVideo()` + `enableVideo(newClone)` takes 2 ms, the watcher keeps the subscription |
| Screen share of our own picture | `enableScreenShare()` calls `navigator.mediaDevices.getDisplayMedia`; handing it our own track worked |
| Is a page's own id the one the others see it under? | **Yes** (measured 2026-12-20, three headless pages, SDK 2.2.0): `meeting.self.id` = the peer's `id` in everybody else's `participants.joined`, from `init()` on. After a reconnect it is another one, a UUID too, and **the page learns it at `self` `roomJoined`** (the others listed it 0.2 s before that, after the first join 1 s before). Earlier it may not be read: while the SDK tried to come back, `self.id` ran through three ids that never joined. A signalling loss of 4 s: back after 8 s; a short cut: after 0.7 s; the camera went out again by itself both times - in the stage's walk (2026-12-19) it did not and nobody saw it again, so a page that published joins anew instead (`REJOIN_NEEDED`, venue-parts.md §3) |
| Have two devices of one participant different ids? | **Yes** (measured 2026-12-20): two keys of one participant, both in the room at once, two ids, the same `customParticipantId` and `userId`, both cameras seen |
| Has every remote camera a producer's id? | **Yes** (measured 2026-12-20, the viewer looked every 50 ms for 26 s): 16 of 16 camera entries, right after joining, after camera off and on, and after both reconnects; a peer that just joined is listed with an empty `producers` first (0.2 s after a reconnect, else until its page turns the camera on). **It does not change**: off and on and over a reconnect the camera kept the id it had, so a different id never tells that a camera is a new one - the connection does, or having seen it off. The lounge shows no camera without an id and says so once in the console |
| Can the server take out one of a person's two devices? | **Not with the kick - read from the API reference, not measured**: `POST …/active-session/kick` takes participant ids only and removes "every connection of each participant". `DELETE …/participants/{id}/token` takes back one key and leaves the others valid, but "removes the participant from the active session" - whether a second device stays in is not documented |
| Delete the participant while connected | The page is out at once (`roomLeft` `kicked`), its key refused afterwards (404). A REST kick of a participant that is not connected does nothing |

### Layers (measured 2026-12-19 on the real service, SDK 2.2.0)

6 cameras of a noisy 720p picture, one viewer with a spotlight and 5 small tiles:

| | Before (the SDK's way) | After |
|---|---|---|
| Upload, lounge camera 640 × 360 | 1435-1553 kbit/s + small layer 160 × 90 (~150) | **445-450 kbit/s** + small layer 320 × 180 (~150) |
| Upload, round's camera 1280 × 720 | ~1500 kbit/s + 320 × 180 (~150) | **890-911 kbit/s** + 320 × 180 (~150) |
| Small tiles | flipped between 160 × 90 and the full picture, 643-760 kbit/s on 3 of 5 | 320 × 180 all the time, ~150 kbit/s each |
| Spotlight | 160 × 90 in 14 of 31 samples | 640 × 360 in 21 of 31, else 320 × 180 (two spells of ~10 s in the first minute, then steady), never 160 × 90 |
| Another tile becomes the spotlight | 160 × 90 in 6 of 11 samples, the old one small after 6.4 s | large after ~0.26 s (11 of 11 samples), the old one small after ~0.26 s |

- **Why**: the SDK asks for every camera with `preferredRid: f` (no layer of ours has that name) and
  `priorityOrdering: asciibetical` = "the server may pick by its own bandwidth guess". `none` = "keep what I asked for".
- **What we do** (`assets/online/realtimekit_layers.js`): a small tile (asked height ≤ 180 px) asks for `q` with `none`,
  the spotlight for `h` with `asciibetical` - on a thin line it steps down to 320 × 180 instead of freezing and taking the
  voices' bandwidth. A camera nobody gave a size (console, studio, watch page) is asked for as the SDK does. That is the
  VIEWER's line; for the sender's see "A large picture that stands still" below.
- **The one camera a host opened in the control room is kept large** (`keep`: `h` with `none`). With `asciibetical` the
  service gave the large size only about half of the time on a good line, too; with `none` all of it, for about 4.6 MB a
  minute more (a computer, 3 minutes each). The service then never steps down, so the page does: it reads that picture's
  packets once a second (the camera's `received()`), and after 3 seconds in a row with over 5 % lost it asks for the small
  size, without a word. Large again after a clean minute; each try that fails doubles the wait, up to 10 minutes
  (`standing_picture.js` `LossOfPicture`). The control room plays no voices; the Stage in another tab shares its line. A
  browser that does not tell new pictures keeps `asciibetical`. Everybody else's large picture (the Stage, the Lounge) asks
  as before. The step down is pinned by scenarios, not run on the service.
- **Bitrate**: the SDK has a bitrate per layer only for the whole meeting (`overrides.simulcastConfig.encodings`), so the
  running sender gets its own through `RTCRtpSender.setParameters()` (`cameraLayers()`): `q` 180 px / 150 kbit/s, `h` by
  what the camera is for - the lounge 450 kbit/s, a participant's puzzle camera in the hall 900 kbit/s (`joinRoom()`'s
  `puzzleCamera`: up to 150 of them), **a host's and the studio's (it may be broadcast) 2.5 Mbit/s at 1080p, 1.5 Mbit/s at
  720p**, 900 kbit/s below. The last two are limits set in code, not measured on the service yet.
- **A large picture that stands still** (`assets/online/standing_picture.js`, the control room's spotlight, 1 January 2027):
  when the SENDER's line is weak, its browser stops `h`, and the viewer of `h` may keep a picture that stands still although
  `q` goes out all the time (measured with a computer: 0.2 pictures a second for about a minute; cause not known). A puzzle
  that stands still looks live, so the spotlight says it: after 3 s with fewer than 3 new pictures "Picture frozen for 8 s"
  stands in the place of "Live" and the picture loses its colours (the corner alone is easy to miss), both gone by
  themselves once it moves. It asks for `q` first (nothing blinks, no work for the
  phone); if that brings nothing in 4 s it subscribes again (then after 6, 9, 13.5 … 30 s, at most 3 times a minute over
  all pictures opened). After 10 good seconds `h` again; each `h` that stood still doubles that wait, up to 160 s. The last
  picture is drawn over the video until a new one is there, never black. Camera off, page hidden or not
  drawn for 2 s (another window covers it), nobody looked for 2 s (the page slept), room gone = not standing.
  **What counts as a new picture** is `requestVideoFrameCallback` alone: in WebKit `totalVideoFrames` stops while the video
  is scrolled out of sight, and the clock of a live stream goes on under a picture that stands (both measured). A browser
  without it is told nothing, as before. Not yet: the Stage, the broadcast
  and watch pages. The lounge's tiles have their own `watchPictures()`, which takes
  either count as a sign of life: WebKit's own one made it subscribe again for tiles scrolled out of sight.
  **The lounge's large tile** keeps the spotlight's order (small, then again, large after it moved), looked at once a second
  and without a line about it; after 49 s its name stands alone as on every tile and nothing is asked for any more: a
  picture that comes again by itself shows at once, a broken subscription comes back only by a tap (small, then large) or
  a reload. The size always goes through `receivePicture()`, so the voices come first and the Stage's pictures are left
  alone. Only scenarios, not run on the service.
  **A host's picture on a second screen** has the same order, without a word and without the name instead of it
  (`watchHostPicture()`); only in a browser that tells its new pictures. It stands still, and
  moves again, on all second screens at once (`onManyPages`), so each waits a random 0 to 3 s before its first ask and
  0 to 5 s more before the large size, drawn anew each time. After 49 s it goes on asking once in 60 to 63 s while the page
  is visible and the host's camera is on: a tablet left on the table needs no reload. A picture may also start small
  (`startsSmall`: large after 10 good seconds), for the one big picture of the call while puzzling. Only scenarios.
  The session remembers a person's size, so the page says the host's large one with every change of the room: after a
  reconnect, or a small tile of theirs in the Lounge, it would stay small until a reload. A tile without a box (its part of the
  page is hidden: the second screen that has moved to Finished) is not judged and never asked for.
- **Subscribing again**: `unsubscribe` keeps the subscription 10-15 s, so off and on gives the same (broken) one back.
  `publication.resubscribe()` closes it first: a new picture after 1.7 s. `setSubscribed(false, { atOnce: true })` closes it too
  (the measuring page, and the pictures let go below; repaired after the measured runs, where it did nothing:
  `call-while-puzzling.md`).
- **Voices first** (`assets/online/voices_first.js`, the participant's page, `ONLINE_VOICES_FIRST`): on a line too thin for
  both, the voices never got clean while pictures went on (measured with a computer). So once a second, while others'
  cameras are wanted, the page reads what was lost of every voice and of four pictures. Voices over 20 % **and** pictures
  over 5 % for 3 s: the cameras of the strip, the Lounge and a second screen's host are let go at once, names with flags
  stand on their cards and one line says why, on the strip in the place of their number. A voice that breaks alone comes broken from its own sender: nobody's pictures
  go. **Whose line it is, voice by voice:** the service hands the holes of a speaker's own bad line on in their voice and in
  their picture, and hides nothing (measured 1 January 2027, three pages on one computer, made-up sound, one run: 30 % lost at the sender = 30 % in
  that voice and 16 % in that picture, the other voice and picture 0 %; the same at 15 %). So another voice that comes whole in
  the same second, or whole pictures of people whose voice does not break, say that this page's line is good: nothing goes,
  and what was let go before comes back. Picture by picture, half of them is enough: one more weak phone among them breaks
  its own picture only, while a thin line here broke every picture (27-76 % of each at 350 kbit/s). No such witness (one host alone talks and is the only picture, the other pictures
  brought nothing in that second, nobody knows whose stream it is): the rule as above, the voice comes before the picture.
  **Not covered:** once every picture is let go, only another voice can be the witness. With one person talking on a bad line
  of their own the pictures stay away until that person pauses for 5 s (then two small ones come and are the witness) or
  somebody else talks; the tries after 10, 20, 40 minutes do not help, they count from the last heavy second (`docs/TODO.md`).
  While nobody talks, every picture read losing over 20 % counts as the line, too (a single one only
  after a fall: it may come broken from its own phone): pictures kept through a silence broke
  the first 4 s of the next speaker (measured). After 5 clean seconds (or nobody talks) the large one comes back small, then 2, 8 and all small ones with a clean
  minute between, the large size after 10 clean minutes. The second fall from the same pictures keeps them away for
  10 minutes without a heavy loss, then they are tried once more; every further fall from them doubles the wait. Never touched: the Stage, the page's own camera, anything while solving (no camera is received
  then). `watchPictures()` asks for nothing meanwhile. The limits are measured with one computer, not with phones.
- **How we get in**: none of this is public, so the build puts four calls into the SDK
  (`assets/build/realtimekit-navigator-loader.js` `withOurCalls()`). **An SDK changed at any of these places stops the
  build**; `OnlineRealtimeKitSdkScriptTest` runs the real one with them. Measure again after every SDK update.
- **Licence**: the SDK is Apache-2.0, which asks a modified file to say so (4b). The same loader puts one `@license` comment
  on its first line ("modified by MySpeedPuzzling…"); the minifier keeps it with the SDK's own notices in the chunk's
  `.LICENSE.txt`.

The SDK adds at most 35 tracks in one go and continues by itself. **Not measured yet:** a real iPhone and Android, more
than 4 people.

### 2.2 One room

One meeting (`hall`) per event day holds everybody; a table in the lounge is a meeting of its own (up to 8 people). One
connection per device, one role for all puzzlers (camera and microphone allowed, no screen), one for hosts, one for hidden
viewers. No right ever changes while people are connected - **what a page loads and plays decides**, and our server says
what that is (`GET` state + Mercure):

| | Before the start | During the round | After the person's Done |
|---|---|---|---|
| Puzzler publishes | nothing, or the camera in the test | the puzzle camera | camera and microphone, as they choose |
| Puzzler sees and hears | the stage: hosts' screen, camera, voice | nothing; the stage when "Hear the talk" is on | the stage, the voices allowed to speak, a page of 16 cameras |
| Host sees | who arrived | pages of 16 puzzle cameras | the same, plus the lounge |
| Host hears | the other hosts; the lounge's open microphones on the stage page and, after a tap, on the moderation page | the same | the same |

- **A host's microphone** is the stage's (the table above) or a call from the control room, which everybody always hears
  (venue-parts.md §3 "Whose microphone is heard").
- **Who may be heard** is a list kept by our server (hosts, invited guests, the lounge's open microphones). A page
  subscribes to and plays only those voices, so somebody who opens a microphone without being let in is heard by nobody.
  Raised hands (from 12 open microphones, or when a host turns them on) change that list.
- A finisher's voice never reaches somebody still solving who did not turn the talk on.
- **A host's message** to everybody is text on the page with a sound (restart, "stop now"), by Mercure and the state - it
  works without video. A puzzler can write to the hosts during the round; that is also the backup for a time.
- The get-ready page says that the other people in the room can see the puzzle camera. The switch "Participants see each
  other" (`OnlineRound`, off by default) can no longer promise otherwise: its help text, the consent text and the internal
  API's description change with V. It then only decides what our pages show.
- The camera and the talk may be on two devices of one person; only one of them plays sound.

### 2.3 Server

`src/Services/LiveVideo/`, names without a provider in them outside the API client:

- `RealtimeKitApi` - meetings, participants, keys, kick, mute, delete; its own `HttpClient` with a short timeout. Keys are
  made in a controller or a handler outside a transaction (`HandledOutsideTransaction`).
- `LiveVideoRooms` - the meeting of a room, created on first need, stored in `live_video_room` (event day or table, kind,
  provider id; unique).
- `LiveVideoKeys` - one participant per person and room, one key per device. `custom_participant_id` = a random
  number kept by us (§2.7) - never an id of our own; `expires_on` always set (end of the round + 3 h, at most 12 h).
- `live_video_ban` - event, participant or player, by whom, until when; checked before any key is made. A ban deletes the
  provider's participant in every room of the event.
- `live_video_voice` - the people who may be heard now, per room.
- Roles (presets) are made by a console command from one PHP definition: `puzzler`, `host`, `viewer` (hidden).
- Settings: `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID`, `REALTIMEKIT_API_TOKEN`. Empty = video is not available.
  Production and sandbox have an app each.
- No webhooks: presence comes from our heartbeats. A guest is on air with
  their studio key (`RecordStudioGuestPresence`, §2.6), off air once no page of theirs is there (§2.6 "A guest who is gone"), an uninvited person is simply not on the voice list.

### 2.4 Browser

`assets/online/live_session.js` is the interface every page uses (`joinRoom`, `onParticipants`,
`onConnectionState`, `attach`, `publish`, `unpublish`, `replaceTrack`, `leave`), so `compete_video_runtime.js`,
`console_video.js` and the studio know no provider. Inside (`realtimekit_session.js`):

- starts in `MANUAL` mode, publishes a clone, and stops the clone itself;
- nobody can forbid a person in the room to receive a camera: our pages decide what they ask for;
- studio invitations come by Mercure and the heartbeat, which the pages listen to already;
- the SDK (about 1 MB before compression) stays a chunk of its own, loaded when a room is joined.

The server's answer names the provider (`provider: "realtimekit"`) and the page loads that adapter; a key of another
provider - an old container's during a deploy - is no key, and the page tries again later. This is the seam for §2.5's
fallback: Cloudflare's own Realtime SFU would be a second case of `LiveVideoProvider` and a second adapter.

**Jan, 2026-12-19: LiveKit is dropped, RealtimeKit only.** Nobody uses live video on production yet, so LiveKit is not
supported any more. **Done 2026-12-20** (branch `venue-without-livekit`): its provider, browser session, SDK, server API
client, webhook, tokens, dev compose service, settings and tests are gone, not waiting for §2.5 (its fallback is the
Realtime SFU, never LiveKit). What a server needs and what it can drop: [live-video-operations.md](live-video-operations.md).
Local walks use the app
`msp-spike-test` with a Realtime-only account token kept outside the repository (ask the maintainer; never committed).

### 2.5 Yes or no, by 8 January

Connections come from rented servers, not from a developer's computer. Both runs stay under the 10,000 free minutes of one
month (December) together; read the used minutes from the provider's report.

1. **Round**, 15 minutes: 150 puzzle cameras, 150 second devices, 5 hosts each watching pages of 16.
2. **Lounge**, 10 minutes: 150 people watching 16 cameras each, 12 voices, people coming and going.

Also watch that 16 small tiles stay on the small layer (§2.1 "Layers": measured with 5) and the burst when a page turns.

**Yes** when everybody joins within 60 s, 99 % stay connected, a page of 16 cameras fills within 5 s, 20 people can drop
and rejoin, and the server's list of people stays right. Otherwise: the cameras move to Cloudflare's Realtime SFU, which has
no rooms and no published limit of tracks, and the voices stay here. Before both runs: one real iPhone publishing its
camera in the app for 30 minutes.

### 2.6 As built: branch `venue-video` (2026-12-17)

**Switch.** Video is available when `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID` and `REALTIMEKIT_API_TOKEN` are all set
(`LiveVideoSettings::isAvailable()`, the one thing every place asks; `LIVE_VIDEO_PROVIDER` is not read since 2026-12-20).
Every key answer names its `provider`: `{provider, token, identity, room, voices}`. The pages import
`assets/online/live_session.js` only; it loads `realtimekit_session.js` (a chunk of its own, the SDK another, `@cloudflare/realtimekit` 2.2.0
pinned, Apache-2.0 with MIT / BSD dependencies; about 930 kB unminified ESM, 168 kB gzipped as UMD).

**Server** (`src/Services/LiveVideo/`):
- `RealtimeKitApi` (3 s timeout; meetings, participants, keys with a required expiry, delete, live count, presets),
  `LiveVideoRooms` (meeting on first need under a lock, `live_video_room`), `RealtimeKitKeys` (one participant per
  person and room under a lock, `live_video_member`; a second participant made in a race is deleted at once; keys
  expire at the round's end + 3 h, at least 30 min and at most 12 h from now; a host's id under a lock too),
  `LiveVideoKeys` (the provider-neutral
  entry of the three key controllers; the ban check), `LiveVideoVoices`.
- Ids in a room: one participant for **every** device of a person (the camera device and a second screen - the page tells
  the camera by what is published). Ids and names: §2.7.
- **Rooms - a decision of this branch:** the hall is one meeting per event day (`hall:{competitionId}:{Y-m-d}` in the
  round's zone), **but the studio stays a meeting per round** (`studio:{roundId}`): the public watch page gives a key to
  anybody, and in RealtimeKit any key may subscribe to any camera of its meeting - a hall key for strangers would show
  them every puzzle camera. A table of the lounge will be a meeting of its own (venue-lounge).
- Roles: `myspeedpuzzling:live-video:roles [--dry-run]` creates or updates `puzzler`, `host`, `viewer` from
  `LiveVideoRoles` (no chat, polls, plugins, recording, stage; `viewer` hidden).
- Bans: `POST online_live_video_ban` `{participantId, minutes?}` (control-room rules) stores `live_video_ban` and deletes
  the participant in every room of the event (`RemoveFromLiveVideo`, outside a transaction); every key afterwards is
  `video_banned` 403. No page has a button for it yet.
- Voices: hall = every host (`h:*`) + `live_video_voice` rows, studio = everybody (`*`: only hosts, guests on air and
  hidden viewers are in it). `POST online_live_video_voice` `{participantId, allowed}` changes the hall's list; pages
  read it with their key - pushing a change to connected pages comes with venue-lounge.
- No webhooks: a guest's studio key records them on air (`RecordStudioGuestPresence`) - the heartbeat stays untouched
  and Postgres-free; the host's "Thank you" deletes their studio participant (out at once, every key refused). An
  invitation reaches the phone by the heartbeat as before plus a public hint `{type: "online.studio", roundId}` on the
  stopwatch topic (no ids): the device that films asks the heartbeat within a second (`round_state.js pushAction()` =
  `beat`).
- **A guest who is gone** (page closed, network or battery gone - no webhook tells us) ends by themselves. The rule is
  `StudioGuestPresence`, by the heartbeats of their link: no device of the person beat for `OnlinePresence::GONE_AFTER_MS`
  (62 s) - now, or at any time since they joined (`lastSeenOfPeople()` keeps the last such gap, so "gone and back before
  anybody looked" counts too). Anything shorter changes nothing; a second device is enough; another round's page counts;
  pagehide alone says nothing (a reload looks the same). Presence that can not be read ends nobody.
  **Our own silence counts for nobody** (`OnlineEventSigns`, kept beside the event's people in redis-state): a silence is a
  person's only while we heard others. More than 32 s (two missed rounds of heartbeats) without a sign from anybody = an
  outage (redis-state or the server stuck, a deploy gone wrong); each one is kept, and who was silent in it has the full
  62 s from its end to come back - so nobody is ended while the event is silent, nor in the first 62 s after, and several
  outages all count. A record that was emptied begins like the end of an outage
  (a connection to a Redis that was away longer is opened anew after the request, the message or the command,
  `LostRedisConnections`; while the server does not answer, each process asks it once in 5 s and goes on without it in
  between, `RestingRedis`). A lounge camera's device "stays there"
  through an outage by the same rule; while it lasts the camera is not shown.
  **The sign that we work, where only one person is beating** (their own silence looks like an outage): the hosts' console
  reading the studio's invitations (`LostStudioGuests::endOf()` → `hostsLooked()`, every 3 s while a guest is
  on air). So the only guest of an event ends 62 s after their last beat while a console is open; a console opened later, or
  one in a background tab that reads only once a minute, takes 62 s from when it reads regularly. **With two or more people
  beating the console does not count**: it may be answered while heartbeats are not. **Once nobody beat for 62 s it
  counts again**: when everybody who was beating disappears within the same 62 s, that silence is noted as an outage and their
  guests end 62 s later - about 2 minutes after the last beat. Price: heartbeats alone stuck for longer than that, while the
  console is answered, end the guests too.
  **A heartbeat is never refused because of others**: it counts by its link alone (300 a minute, a limit of its own - a
  device sends at most 20), the address only for a link nobody looked up in the last 6 h (README §6).
  No cron and nothing for this in Postgres per heartbeat: whoever comes across them ends them (`LostStudioGuests` → `EndLostStudioGuests`, looked at again
  under the row lock) - the hosts' read of the invitations (every 3 s while a guest is on air), the next invitation (so a
  host invites again at once), the guest's own key to the studio (409 `studio_connection_lost`: nobody is put on air again
  without a new invitation). The invitation is `ended` with `connection_lost_at` = when they were there last
  (redis-state was emptied: the first moment it knows of again, not when they joined), their
  participant at RealtimeKit is deleted like after a "Thank you". A deletion RealtimeKit did not do - here, after a "Thank
  you", a ban, a lounge's "Ban" - is tried again from the queue (`RetryLiveVideoRemoval`, then 30 s, 2, 8, 30 min) unless
  the person was let in again meanwhile: only somebody banned and a studio guest. Who was only taken out of the lounge may
  come back at once, so nothing tries that again - the host reads that they may still be connected and presses again
  (`still_connected`). Hosts read "Connection lost" and "Invite again"; the
  guest's page says it too, also when it was opened again (state `studio.connectionLostAtMs`, 30 min): a line that stays until
  it is closed, a new invitation or the next round, at the top of the "Your result" window while that is open - on every
  screen of their own device except while they solve or practise; not in the organiser's preview nor on a second screen. The studio page's
  list says "connection lost" of a guest who was in the room and is not (`guestLine()`), never "joining".
  **A host who is gone** leaves nothing behind: the stage works out who is there at every read (`StagePresence`, 30 s), a
  studio stores no host. Their guest reads "Waiting for the host…" and can leave; **a guest left alone is ended**
  (2026-12-21, `StudioGuestsLeftAlone`): only the host's studio page joins the studio room, and its read of the
  invitations (every 3 s while somebody is on air, its own address `?page=studio` - never the control room's console,
  which is in the hall; in a hidden tab - OBS in front - every 30 s while the page is in the studio room or knows of an
  invitation waiting or a guest on air, and at once when a guest comes or goes in the room - invitations are sent from
  the control room, so a background studio page may know of none; `StudioInvites` `asksWhileHidden` + `present`,
  `HIDDEN_BEAT_MS`, pinned by `online-console-harness.mjs`) is the sign of a host there, kept in the studio's signal store. Without one for 3 minutes since
  the later of the Join and the last such read, the guest's own stage read (≤ 30 s while finished) ends them like a
  "Thank you" - `EndStudioGuest` without a host, their participant deleted, their page says "Thank you for joining the
  studio!", nothing of a lost connection; a host back on the page invites again. Judged like a guest who is gone: until
  the event's last sign of life, an outage gives the whole 3 minutes again, nothing known of the event ends nobody. Cost:
  one read of the signal store per stage read, a statement only for a studio guest on air (its signal is raised by the
  Join and cleared by the first look at a row that is no longer `joined`). Pinned by `StudioGuestGoneTest`.
- The watch page's limit counts RealtimeKit's live count of the studio (hosts and guests included - a few places fewer).
- RealtimeKit failing = `video_unreachable` 503 (warning); the pages retry it like a lost connection. **Nobody queues
  behind a slow API** (it would take every PHP worker): `LiveVideoLocks` never waits for a room somebody else is making
  and at most about 1 s for a participant or a host's id, then 503 "busy" (info); `RealtimeKitPause` refuses for 5 s
  without a call after a room could not be made, or - for every key - after the API did not answer at all (info).
- **What RealtimeKit no longer knows is made again, once per request:** a room keeps its `provider_app_id`, so with
  another `REALTIMEKIT_APP_ID` (or a meeting deleted there) the room and its participants are forgotten
  (`ForgetLiveVideoRoom`) and made anew; a deleted participant likewise. A missing role is a 404 too (measured), so a
  room is replaced only after `GET /meetings/{id}` says it is gone.
- **Decided again when the key is made:** a ban or a "Thank you" of the same moment could not delete a participant that
  was still being made - the ban and the invitation are looked at once more, the participant deleted, the key never
  handed out (`video_banned`, `studio_not_joined`). The ban answers `{banned, removed, failed}`: `failed` > 0 = that many
  participants may still be in a room: the queue tries again, the same request does at once.
- **Names and blocked people:** decided by our own answer, never by the key (§2.7).
- Our account and app ids are in every URL: `realtimekit.http_client` has no Sentry span and no request log, and a
  failure's message is cleaned of them and never chains the HTTP client's exception.

**Browser** (`realtimekit_session.js`, harness `tests/online-realtimekit-harness.mjs`; checked once against the real
service in two headless browsers: join, camera published as a clone, a host subscribing in MANUAL mode and getting
frames, a voice allowed then muted at once, the camera following a reload to the new peer within about 4 s, leave):
- entries per person with their publications (`setSubscribed`, `setVideoDimensions`, `isMuted`, `track`
  with `attach` / `detach` / `setVolume`); subscriptions follow the person, re-made on every peer change and every 2 s;
- auto-subscribe for the studio and the watch page, MANUAL for the console and the participant page;
- a microphone not on `voices` is not shown; `setVoices()` mutes a voice taken away at once;
- own tracks always as clones; mute = the clone is cut first (whatever the SDK answers), a fresh clone on unmute;
  another camera = off and on with a clone; whatever the SDK throws at or refuses leaves no clone and no entry behind,
  so the page's next try is a real one; a screen share hands `getDisplayMedia` our own track for that one call;
- a phone opens one camera at a time: `camera.js` lets the copies of its track go before it stops the track and opens
  the other lens (`track_copies.js`: whoever copies a track registers a release, at most 1 s is waited; nobody
  registered = nothing changes);
- voices play through the page's `AudioContext` with a gain each when the page hands one over
  (`roomOptions.webAudioMix`): iOS ignores an element's volume. The element stays
  attached and muted. Measured: 0.71 at full, 0.14 at volume 0.2, 0 when muted or taken off the list;
- the puzzle camera goes out in two layers (320 × 180 and full), each subscription asks for its own (§2.1 "Layers");
- `roomLeft: disconnected` = `reconnecting`, given up after 20 s (the page asks for a new key); deleted =
  `PARTICIPANT_REMOVED`; two tabs of one moderator both stay.

**Not done here / known gaps:**
- the console, studio and watch pages walked in a browser against RealtimeKit (their harnesses run with fake rooms;
  the adapter has its own harness); push of the voices list; a ban button; real phones; §2.5;
- the studio's audience count is 0 with RealtimeKit (hidden viewers are not visible to the page);
- every watch-page key makes a participant of its own in the studio meeting, never deleted (they expire);
- a ban takes out the banned participant row's participant; another participant row of the same player in the event is
  refused new keys (the ban names the player) but not taken out of a room it is in;
- the public watch page has no viewer, so nobody is hidden there - like the round's public results;
- `@cloudflare/realtimekit` bundles `@cloudflare/realtimekit-callstats` (licence field `null`) - the SDK sends call
  statistics to Cloudflare: the privacy texts (§7) must say so.

### 2.7 RealtimeKit gets numbers, the names come from us (branch `venue-names`, 2026-12-17)

**Decided** (2026-12-17): no name of ours goes to Cloudflare, only a random number. What RealtimeKit is sent is the neutral
name `Guest` for everybody (`RealtimeKitApi::NEUTRAL_NAME`), the meeting title `msp`, a role and an id:

| Who | Id | One per |
|---|---|---|
| Participant | `p:{16 random hex}`, in `live_video_member` (`custom_participant_id`, `participant_id`, `day`) | participant and event day - the same in the hall and in the studio, on every device |
| Host | `h:{16 random hex}`, in `live_video_host` | host and event |
| Hidden viewer | `s:{16 random hex}`, nowhere | key |

`RealtimeKitRequestsCarryNothingOfOursTest` walks an event day through every method of the API client with a named, a
private and a guest participant: no name, code, e-mail, link or id of our database in any request. A new method fails it.
There is nothing to rename any more. `live_video_member.name_hash` is written with a constant until a later release drops the
column (blue-green).

**Who is who** is an answer of ours, the first version of `people` of [venue-parts.md](venue-parts.md) §0 and §1
(`OnlinePeople`):

| Read | For | Who is in it |
|---|---|---|
| `GET /api/compete/{token}/people` | the holder of the personal link (its player, never the session's) | whom the page may meet (2026-12-18): themselves, their own pair or team, the guests who went on air in the round's studio, whoever a host let speak in the hall, whoever shows a camera in the lounge that the viewer may see (F2, venue-parts.md §4) and - only while the round's "Participants see each other" is on - the participants of the rounds they are entered in. Of those, nobody that player blocked, with the rest of their pair or team in the round, never the viewer's own line-up. `self`: the link's participant |
| `GET /en/online-rounds/{roundId}/people.json` | hosts | everybody, by the organiser's names |
| `GET /en/online-rounds/{roundId}/watch/people` | the public watch page | the guests of this round's studio, as a signed-out visitor may see them |

`{serverNowMs, people: [{id, name, country, avatar, video}], hosts: [{video, name}]}` - `id` the participant, `video` their id in
the rooms of the round's day (null before their first key). A private player the viewer may not see has the name the official
results show (shortened when the event shortens names) and the organiser's flag, nothing of the profile - **decided by Jan,
2026-12-17**: in the live video as in the official results, never "Hidden Puzzler". The
help of a private profile (Settings → Privacy, the old form, the allow list) says so. A private host in
`hosts` has the name null.

- **Cached 3 s:** only the event's raw rows (`OnlinePeopleDirectory`), never a decision. A new number forgets them, so the
  first read after somebody appears knows them.
- **The participants sheet** (a name, a flag, somebody added or removed) **and a round's settings that change who meets whom**
  (video, "Participants see each other", the studio): `SignalOnlineEventPeopleChanged` does the same for every online round
  of the event within 24 h. The signal also lets a page ask again for cameras it had given up on (`UNKNOWN_TRIES`).
- **A block, an unblock, a private profile, its allow list, another name:** `SignalOnlinePeopleChanged` forgets the rows and
  sends `{type: "online.people", roundId}` on the stopwatch topic of the rounds within 24 h the player is in - no names, no
  ids of people. The pages read again; nobody needs a new key. The participant who blocked somebody stops seeing and hearing
  them within a few seconds (measured: 0.6-3.4 s).
- **The page** (`assets/online/people.js`): reads when it joins a room, on the signal (spread over 2 s), every minute in case
  a signal got lost, and when a number it does not know appears - at once when this page would show or play that person now
  (the strip is open and has room, the studio, a voice), else within 10-15 s, one read for everybody who came meanwhile.
  150 arrivals are not 150 reads of every page. A failed read (500, 429, no answer in time: 10 s on the host pages and the watch page,
  `readPeople()`; 15 s on a participant's page, which reads through `compete_api.js`) keeps the last answer and is
  tried again after 3, 6, 12, 24 s and then every 30 s, each ±20 %; `Retry-After` is honoured, an answer starts over.
- **A failed or late read never takes a camera away on a host page:** the control room and the studio join with
  `showUnnamed` - a camera or voice without a name yet stays (the studio:
  "Name loading…"), and the control room's badge says "Names are loading…". A participant's page keeps the last names it
  had and shows nobody it cannot name (a blocked person must never appear); with no names yet its strip says "Names are
  loading…" instead of "0 other participants". The watch page shows a guest whose name is late without a name: everybody in
  the studio is on air for everybody, and its answer hides nobody from anybody. A second screen does not count the
  player's own camera among the others (`self`).
- **Limits of their own**, so `people` never uses up the heartbeat's: 90 a minute per personal link and 6,000 per address
  (a hall behind one Wi-Fi), the watch page's 2,000 per address (`online_people*`, `online_watch_people_ip`).
- **Who is in it** are the people taking part (`CompetitionParticipantGoing`): the waiting list is not.
- **A round moved to another event** takes its studio along (`LiveVideoRoom::roundMovedTo()`), with its people's numbers;
  deleting the event it came from leaves them alone.
- **No page knows who carries the video:** `joinRoom({people, …})` of `live_session.js` puts `id`, `name`, `country` and `avatar`
  into every entry. A participant who is not in the answer is not in the list; RealtimeKit is not even asked for their camera
  or voice (`isKnown`). A host who is not in it keeps the voice (the
  round's instructions), without a name or a camera.
- A host can let a participant be heard only once that participant has a number: before their first key
  `online_live_video_voice` answers 409 `participant_not_in_room`.

**What the browser itself sends to Cloudflare** (SDK 2.2.0, run in Chromium against mocked answers, 2026-12-17). Two channels
besides the picture and the sound; repeat the check with every version of the SDK:

- `POST /logs` every 7 s: by default with the **address of the page** - on the compete page that is the personal link - plus
  battery level, time zone offset and device data. Switched off in `realtimekit_session.js` (`QUIET_MODULES`, log level `off`;
  `tracing: false` alone does not stop it), pinned by the harness. With it no request carries the link.
- `POST /telemetry`, the call statistics: no switch in the SDK. The number of the participant in the call, user agent,
  processor cores, memory, kind of connection, quality of the call, when the page goes to the background, and the **list of
  the cameras, microphones and speakers** - as the SDK comes with their names and ids. People name them after themselves
  ("Anna's AirPods"), so **the SDK never learns them**: the build gives its files a `navigator` of ours
  (`assets/build/realtimekit-navigator-loader.js` → `assets/online/realtimekit_navigator.js`), whose device list is made
  from the kinds alone ("camera", "microphone", "speaker", no ids), and it gets our tracks without label and ids. The page's
  own navigator is not touched: our pickers and the scanner see the real names, and leaving a room has nothing to
  undo. Fails safe: an SDK file that reaches the navigator another way stops the build, an SDK built without the step is not
  started. `OnlineRealtimeKitSdkScriptTest` runs the real SDK both ways (start, join, publish, lost connection, new device,
  leave) and fails on any other version than the one read; the same in Chromium, 2026-12-17.
- The address of the page only as our host (`Referer`): the pages set their `Referrer-Policy`, whatever an old browser's
  default is. No title, no slug, no id of ours in any request; the ids in them are RealtimeKit's own and one random per call.
- The SDK can ask for the location, but nothing in it calls that function - and our `navigator` has none.


**Reserved (not built, Jan 2026-12-19):** the identity prefix `c:` and a role `camera` for a venue camera with no person
(no compete link; a token like `/display/{token}`), and `sources: [{video, label}]` on a `people` row. Broadcast out or
ingest in is its own seam, never a case of `LiveVideoProvider` (venue-parts §3 "Keep the door open").

### 2.8 People leave RealtimeKit 7 days after the event (branch `venue-names`, 2026-12-17)

RealtimeKit has no names of ours (§2.7), but a number is still a record of somebody's calls.

**What Cloudflare keeps** (its documentation and API schema, read 2026-12-17):

| What | How long | Can we delete it? |
|---|---|---|
| Participant of a meeting (`Guest`, our number as `custom_participant_id`) | indefinitely ([data retention](https://developers.cloudflare.com/realtime/realtimekit/platform/data-retention/)) | **yes**, `DELETE …/meetings/{id}/participants/{id}` ([participants](https://developers.cloudflare.com/realtime/realtimekit/concepts/participant/), [FAQ](https://developers.cloudflare.com/realtime/realtimekit/faq/)) |
| Meeting (titled `msp`) | indefinitely (same page) | no method in the [API schema](https://github.com/cloudflare/api-schemas) (commit `3a5b1ed`) |
| Past session and its people: `display_name`, `custom_participant_id`, `joined_at`, `left_at`, `duration` | **not stated** | no method: `/sessions` has reads only ([sessions](https://developers.cloudflare.com/api/resources/realtime_kit/subresources/sessions/)) |
| Call analytics | 6 months (data retention) | no method |
| Chat, recordings, transcripts, whiteboard | 7 days or indefinitely | we use none of them (`createMeeting()`, `LiveVideoRoles`) |

Nothing documented says that deleting a participant takes the number out of past sessions, so the policy says that we
cannot delete what Cloudflare keeps about past calls, and puts the 6 months only to the statistics.

**What we do.** `myspeedpuzzling:prune-live-video-people [days=7]`, daily → `PruneLiveVideoPeople`
(`HandledOutsideTransaction`): for every room of an event that ended that long ago (`GetLiveVideoMeetings`), everybody
RealtimeKit lists in the meeting is deleted (`LiveVideoPeopleRemoval`), then the room and its members are forgotten here
(`ForgetLiveVideoRoom`). A key asked for later makes a new room, cleared the same way.

- **RealtimeKit's list decides**, not `live_video_member`: it also holds participants of a lost race or a failed deletion.
  Hidden viewers of the watch page stay (a random id nobody is linked to, possibly thousands).
- **The event has ended** = its last day and the planned end of its last round, as they stand today - never the day in the
  room's name. An event moved or going on for weeks keeps everybody; a studio also waits for its own round, wherever it
  moved. With neither a date nor a round the day the room was made counts. A room made less than a day ago and a room with somebody connected wait (a deletion throws people out).
- **A failure** leaves the room for the next day; one warning per run, with the number of rooms. No answer, a refused
  token or too many requests (Cloudflare: 1,200 calls in 5 minutes for everything together) end the run; a run stops
  after 600 participants.
- **A deleted event** (also with its series, or turned into a series) takes its rooms with it, so the meetings go into
  `DeleteLiveVideoPeopleOfDeletedEvent` (async, after the commit; Messenger retries).
- Bans stay (`live_video_ban` is about the event). `REALTIMEKIT_*` not set = nothing
  happens, quietly.
- **Another `REALTIMEKIT_APP_ID` leaves the old app's participants behind**: we can no longer reach them. Before changing it, run
  the command with the old one until it reports nothing left, or delete the old app's participants in the dashboard.

## 3. Address and check-in (A)

- `OnlineVenue`: organisation (unique), `slug` (unique, 3-20 characters, typed from a label), `passcode` (organisers see
  and change it; a change works at once), `isOpen`. Address `/play/{slug}` without a locale; the page then uses the
  visitor's language. QR code from the generator the personal links use.
- Which event: the organisation's online events and editions from 3 h before the first online round until the lounge and
  the watching of time-lapses close. One = straight in; more = a choice; none = the next date.
- Check-in, through `CheckInToVenue`: passcode, then the name (guest) or one tap (player). A signed-in player who is linked
  to a participant is in at once when that link is proven (the organiser's, a claim link, their own join, or they opened
  the personal link) - a name they merely picked with "This is me" is a request. For a typed name (`ParticipantNameKey`, plus first and last name swapped):
  - **One exact match, not used, not linked to an account:** in.
  - **Anything else that matches** - linked to an account, already used, several, or only similar - is a request the
    host answers; the page also offers signing in. It never says why: "The organiser will let you in."
  - **No match:** joins as a new participant while the round takes people by link, otherwise a request.
  - *Used* = `checkedInAt` is set, the link was confirmed, or the participant has an online entry.
  - The passcode is known to every buyer of a puzzle, so a name alone must never open an account holder's entry:
    results go to profiles. This is the rule `JoinOnlineRoundHandler` has today.
- **"I'm playing instead of…"** is always a request. The host ticks which of the original's remaining rounds the
  substitute takes over (the next one is ticked already, and the card says how many there are and whom the original plays
  with in each; a single one is no choice; at least one). A yes makes a **new**
  participant with their own link - or uses the place a signed-in substitute already has - and gives it those rounds; the
  original keeps their row, account and the other rounds, and their link while a round is left. What remains is worked out
  again when the yes is processed: a round that started or got a result meanwhile stays.
- A yes hands over the link. A host can take a wrong check-in back: the person gets a new link
  (`RegenerateOnlineToken`), `checkedInAt` empties, open pages stop.
- **Coming back:** a cookie `msp_venue` for the venue's pages only (guests only, one event, HttpOnly, like
  `OnlineJoinCookie`) brings the same browser straight in again, also after the round - unless another event is open by
  then: its form comes first. `/pair` reads no cookie.
- `OnlineCheckInRequest`: competition, typed name, player, participant, replaces whom, status, who decided. The waiting
  page learns of the answer by Mercure, with polling behind it.
- `checkedInAt` exists for managed registration (`CheckInParticipantHandler` refuses other events). The venue sets it on
  every event it runs; the participants sheet shows it as before.
- Pairs and teams: whoever checks in first holds the team's entry, as today; partners check in on their own devices and
  become devices of that entry (§4). Naming the partners at check-in: venue-parts.md §9.
- Passcode guessing: Turnstile for guests as on the join page, wrong passcodes limited per IP address (a hall's
  right ones are not), counted per venue, the same answer for a wrong passcode and a closed venue.
  A guest is never shown the list of names.
- The host's attendance view: arrived, missing, waiting for an answer, not on the list.

### As built: A (branch `venue-address`, 2026-12-17)

**Data.** `online_venue` (organisation unique, `slug` unique, `passcode`, `is_open`, `passcode_changed_at`) and
`online_check_in_request` (venue, competition, `typed_name`, player, participant, `instead_of_name` + `replaces`,
`status` pending | admitted | accepted | declined | taken_back | withdrawn, `decided_by` / `decided_at`, `wait_token`,
`created_participant`, `linked_account` = the yes linked the player to a row linked to nobody; `replaces` once accepted =
who was really replaced). Every check-in is a row: an automatic one is `admitted`, so attendance and take-backs have a
history. One generated, additive migration.

**Organisers** (`online_venue_settings`, `/en/organization-online-venue/{organizationId}`, ORGANIZATION_EDIT; a card on
the edit organisation page links it): "Turn on" (`SetUpOnlineVenue`: the address from the organisation's address, cut to
20 characters, `-2`… while taken; a six-character passcode without look-alikes; closed), Open / Close
(`ChangeOnlineVenueOpening`), address + passcode (`UpdateOnlineVenue`, both work at once; "Make up a new passcode"), the
address with copy / share / QR (`NameTagQrCode`), the results link, the events now and next with their attendance views.
The Online timing page links the attendance view when the event's organisation has a venue.

**Guests and players** (`/play/{slug}` → 302 → `online_venue_page`, `/{locale}/play/{slug}`, cs `/hrat/{slug}`; the
visitor's language by `PreferredLocale`, like the join link - a page at the bare path would break the layout's language
links). One screen, in this order: waiting (the browser's `msp_venue_wait`) → welcome back (`msp_venue`, also after
the round) → nothing now (the next date) → the form (event radios only when several are open, passcode, name or "You",
"I'm playing instead of …" folded, Turnstile for guests). POST: CSRF → name → Turnstile → the door with its limits →
`CheckInToVenue`. In = 303 to `compete_page` (a guest's own row: `msp_venue` set); a request = 303 back to the page, which
waits (Mercure topic `/online-venue/check-in/{id}`, a data-free `venue.signal`, and `online_venue_status` every 5 s; the
answer reloads the page, a yes sends it to the link). A no shows the form again with one neutral line.

- **Several events open:** finished ones (every round's clock stopped or past its limit; a late start is not an end) come
  last with "(finished)" and are never preselected. A guest whose kept link is of a finished event, or of one out of the
  window, gets the open event's form and a small link to their earlier page; while theirs is still on, "Welcome back" with
  a small link to the other event's form (`?event=`). A kept link that points at an account's row by now is dropped.
- **Signing in while waiting** shows the one-tap form (their event preselected); checking in with the account withdraws the
  guest's request. This is how the real holder of a linked name gets into their entry.
- **The waiting secret is no standing key:** a yes sends the browser to the link until the event's first round starts (the
  clock, not the plan) and for at least `ANSWER_OPENS_MINUTES` (60) after it was given, and only while the row is still
  what the host let them in as (a guest's row linked to no account, a player's row still theirs, no newer link than the
  answer). A player's request counts only while that same player is signed in - on a shared computer the next person sees
  the form, and the secret stays for its owner.
- **Limits** (`OnlineVenueAttempts`; an address = the IP, of IPv6 its /64): `online_venue_wrong` 30 wrong passcodes / 10 min
  per address, then also the right one waits (otherwise the answer would tell a guesser they found it); `online_venue_ip`
  300 other attempts / 10 min per address, a hall behind one connection; `online_venue_venue` 1,500 wrong ones / 10 min per
  venue refuses nobody and logs one warning per window (fixed, so a long run never floods Sentry). A closed venue and a wrong passcode get the same 422 and words; at a closed
  venue nothing counts as wrong, so the limit tells nothing about the passcode and early birds are not locked out.
- **Nothing typed here goes to Sentry** (`OnlineVenueSentryScrubber`): on every `online_venue*` address, the settings form
  included, the request's body and the frames' arguments are withheld; the messages lose the same in
  `GenericObjectSerializer`.

"Start over" while
waiting withdraws the check-in (`WithdrawVenueCheckIn`, `withdrawn`), so no later yes makes a row nobody holds.

**The rules of `CheckInToVenue`** (under the event's participants lock, the venue read again there, every check before the first write):

| Case | Result |
|---|---|
| Wrong passcode, or the venue closed | refusal `door`, the same for both |
| Event not public / not in its window | refusal `not_now` |
| "I'm playing instead of …" | request (`replaces` = the one exact match of that name, if one) |
| Signed in, linked to a going row of the event, the link proven (`CompetitionParticipant::isProvenToBeThePlayers()`: `connected_via` other than `claim` / NULL, or they opened the personal link) | in at once - unless that row's latest check-in was taken back: request |
| Signed in, linked by "This is me" only (`claim`), or from before the way was recorded | request - the open claim policy lets anybody pick an unlinked name, so it never hands out the link |
| Signed in, a request waiting | the same request again |
| Guest, exactly one exact match (also first/last swapped), free, nothing similar | in at once |
| Exact match linked to an account, used, several exact, or only similar | request (`participant` = the single exact match, if one) |
| Signed in, not linked, the door's switch "Signed-in people not on my list" = *Pick their name or join* (`VenueDoorSignedIn::PickOrJoin`), registration not managed, no check-in of theirs taken back here | free names like their profile name (`VenueAccountMatches`): "Is this you?" first (`which_one`, nothing written) → "Yes, I'm …" = linked (`venue_match`) + in, the name taken meanwhile = request; "None of these" or no such name = new participant as in the row "No match …" below (a door for the list only: back to the rows below); their name only matches places that are not free = request |
| Signed in, not linked, the profile name matches anybody (the switch on *Wait for me*, a managed registration, or a check-in of theirs taken back here) | request |
| No match, join link on, a solo round open (`OnlineJoinWindow`), registration not managed | new participant through `JoinOnlineRoundHandler` (called in the same transaction; its refusals write nothing) - in |
| No match otherwise | request |

*Used* = `checkedInAt` set, `onlineLinkConfirmedAt` set, an online entry, or a check-in of that participant that was
taken back or declined. *Similar* = every word of one name is a word of the other, or at most 1 (up to 7 characters) / 2
(from 8) edits apart.

**Hosts** (`online_venue_attendance`, `/en/online-competitions/{competitionId}/attendance`, ONLINE_ROUNDS_MANAGE):
waiting (each with "Let in as …" per matching participant, "Let in as a new person", "Don't let in"; a guest who typed an
account holder's name: a line says that the name belongs to an account and that a new person is a second one on the list;
a substitution: per matching original the rounds to tick, "Let them play instead of …", and "Let in as a new person" -
`asNewPerson`, for a name nobody has or nothing to hand over; ticks survive the live refresh), arrived, not on the list (`source = join_link`, `connected_via = join_link` or a check-in
that made the row), missing; "Take back" on every arrival. Organiser names only, an account is a mark. Live: topic
`/online-venue/attendance/{competitionId}` + `?part=list` every 20 s.

| Answer | What happens |
|---|---|
| No | `declined`; the participant it named needs a host next time |
| Yes as a participant | a guest never onto a row linked to an account (refused), a player never onto another's; a player onto an unlinked row is linked (`ParticipantLinks`, `organiser`); waitlisted → promoted; link given if missing, `checkedInAt` |
| Yes as a new person | guest: new row `source = manual`; player: their own row (one they made themselves is kept, else `CompetitionSelfJoin`); entered in every solo online round not ended |
| Yes to a substitution | the ticked rounds (`roundIds`, at least one) that may still go - `VenueSubstitution::remainingEntries()`, worked out again under the lock: online timing, the clock not started, no online entry, no official data, the substitute not in it themselves. The entries move as they are (team, captaincy, division, table - `handOverTo()`) to a **new** row, or to the proven place a signed-in substitute has, whose link stays. The original keeps the row, account link and other rounds; their personal link changes only when no round that has not ended is left to them. A ticked round that stayed is said to the host; none left = refused |
| Take back | new link (old one dead, its cached heartbeat lookup forgotten after the commit), `checkedInAt` empty, the check-ins `taken_back` (one recorded when checked in another way); an account link the yes made (`linked_account`) or made since the check-in (somebody got in by the name, then signed in on the competition page) is undone (`ParticipantLinks::unlink()`) - not on a row the check-in itself made for that player, it is nobody else's; an older one stays but is no longer confirmed (the event page stops handing the player the link) and that player's next tap is a request until a host lets them in again. Removing an account's own row from the event stays the participants sheet's job |

**Cookies** (`OnlineVenueCookie`): `msp_venue` = a guest's personal-link token (never an account's row), HttpOnly,
Secure, Lax, 60 days, paths = the venue page in all six languages and `/play/{slug}`, no other page. `msp_venue_wait` = the waiting secret, venue paths, 1 day. Both values are redacted on
every `online_venue*` route (`OnlineTokenRedactor`).

**§8 results link**: `/play/{slug}/results` → 302 to the round results page of the latest round (by start) of the
organisation's public online events that shows official results; none = a small page.

**Decided in this branch (the plan left it open):** public events only (a draft test run uses the join link); window
end = last online round's end + 6 h until the lounge and time-lapses exist; a new walk-in joins the first open solo round
only (partners are named in the same form since `venue-teams-check-in`, venue-parts.md §9); "straight in again" = the welcome-back card with one button (it
names who, "Not you?" forgets); the passcode is re-checked on every POST, no "passcode passed" state; hosts = the event's
organisers (no separate host role); a yes for a name already used hands over the participant's current link without
making a new one (the host vouches; "Take back" is the way to cut it); check-in rows keep the typed names with no
retention rule yet (they go with the event, `ON DELETE CASCADE`; deleting an account empties its name in them -
`OnlineCheckInRequest::eraseNamesOfDeletedAccount()` - and withdraws its waiting one).

**After the browser walk (2026-12-17):**

- **The same form twice.** A double tap (80-180 ms) used to let the first request in and send the second to the host
  (the name was used by then). Now the button locks on the first submit (`online_venue_form_controller.js`, busy label;
  free again after Back or 20 s), and the server answers a repeat the same: the form carries `form_key`, a random secret
  made when the page is rendered, never in a URL or log (`OnlineTokenRedactor`), stored as the record's `wait_token` (no
  new column). Under the event lock, `VenueCheckInRepeat::outcomeOf()` finds a record of that key, venue, event and the
  same typed name / "instead of" (normalised) younger than 5 min: a pending or accepted one = the same request; an admitted
  one = the link and cookie again, only while the row is still going, checked in, its link not renewed since and (a
  guest) linked to nobody. Another name with that key is a new check-in with a new secret. The passcode and its limits
  come first. Turnstile tokens are single use: a guest's request with a key holds a short lock of that key
  (`lockOfForm()`, up to 4.5 s), so the second waits for the first; when its robot check fails, it is asked again as
  `repeatOnly` - it may only find the first one's record (else `Expired`, the form again). The key is no way around the
  check: without a record of the same key, name and event nothing happens.
- **Hosts stay at the queue.** Answers and take-backs are sent by the page's script (`Accept: application/json` →
  `{level, message, card}`, `AnswersTheHost`; without the script a 303 to `#venue-answer`: a flash of its own,
  `OnlineVenueAnswerController::ANSWER_FLASH` with the group it came from, which the list shows right above that group
  (`_answer_said.html.twig`: at the door, pairs to confirm, else at the top of the list) - the site's flash above the page
  stood out of sight there, 2026-12-25). The live list is swapped only when its text changed, and then typed names, opened questions,
  the focus, the ticks and the row at the top of the screen stay (`stateOf()` / `restoreState()`); never while a dialog is
  open. Take-back and a new passcode ask in the organiser dialog.
- **Nothing moves under a host's finger** (second walk: a double tap on "Let in as Sophia" also let in Ethan, whose card
  had moved up). The answered row stays in its place at its height and says what was done, with the person's name
  (`card` = `_answered.html.twig`: "Sophia Thomas is in" + Undo = the take-back with its question; a no and a take-back
  have no Undo; Undo is at the far right of the first line, away from where the buttons were, and asks first). A refusal stands under the row's buttons, the
  form stays usable. Every swap of the list, also one from outside, waits until the host has not touched it for 3 s, no
  answer is on its way and no question is open (`HeldList`; a list fetched before an answer got through is thrown away);
  then the first row still there keeps its place on the screen. A tap on a button that appeared or moved less than 700 ms
  ago does nothing (`FreshControls`, a capturing click listener, so the question dialog does not open either). Both are per
  row: answers to different people run side by side, a fast host waits for nothing. No message covers the buttons any more
  (`role=status` is read out only). Tests: `OnlineVenueHostScriptTest` (the controller in jsdom), `OnlineVenueLiveScriptTest`.
- **Two of one name:** every "Let in as …" has a line of what the organiser knows - country, their own number, the rounds
  with the table (`GetVenueAttendance::factsOf()`). When name and facts are all the same, the host reads "Your list has 2
  people called …, and nothing on it tells them apart. Ask for something only they know."
  (`VenueWaitingCheckIn::alike()`; the participants sheet is sorted by name, so "no. 12 on your list" would lead nowhere).
- **No name twice (§9):** a yes as a new person - also a substitute who becomes one, also a signed-in player's new row -
  is refused (`VenueAnswerRefusal::NameTaken`) while the event has that name (exact or first/last swapped); the host's
  form asks for the shown name with something added (surname, city), stored as the row's name (`shownName`, ≤ 255).
- **Replaced people:** who gave every round to a substitute is in a group "Replaced" (not arrived, not missing) with
  "Replaced by X"; who gave some keeps their group with "Replaced by X. Still plays: …"; the substitute reads "Playing
  instead of: Y". The original's page shows their own next round (`OnlineAccess::nextOfTheirs()`: their next round not
  run yet before a live or waiting round of others; then their own last round) with "You are in Evening final, <time>" (`compete/_your_round`).
- **Replaced in every round:** a signed-in player gets no "Welcome back" - the form says "Playing instead of you at …: X"
  ("somebody else" when X is a private or blocked player for them) and offers a check-in all the same. That one, and a guest's
  with the name, is a host's decision (`GetVenueReplacement::sqlIsReplaced()`, one rule with the attendance view's "Replaced"):
  the row has no round, so letting them in directly would end on "You are not entered". A host's yes enters them in the
  solo rounds still open, like a new person.
- **No promise of one tap:** the passcode is needed the first time, so a signed-in player reads "Type the passcode and you
  are in" and the button says "Check in".
- **Where organisers find it:** "Online venue" in the organisation's ⋯ menu, "Check-ins" in the event's ⋯ menu and on
  its More page (only with a venue), and on the event's Overview on a day with a round or while somebody waits. The
  organisation page's card is a link row named "Online venue" (one name per page).
- **What to send people** (2026-12-20): "Get ready" on the event's Overview and the wizard's "All set" show the check-in
  address with Copy, from when people can check in (`GetVenueEvents::OPENS_BEFORE_HOURS`) and - only for who has
  `ORGANIZATION_EDIT` - the passcode with Copy (`VenueAddressItem`, done once the venue is open; an event nobody approved yet says that instead of promising a check-in - the venue lists only what is public; a closed one says so with
  "Open check-in"). Only for an online event with online timing.
- **"1 person is waiting at check-in"** (2026-12-20) - on the control room (under the start buttons, always there with a
  venue: "Nobody is waiting at check-in") and on the Overview's "Check-ins" row. Rendered with the page
  (`GetVenueCheckInsWaiting`, a subselect of `GetEventSetupFacts`), then `online_venue_waiting_controller.js` asks
  `online_venue_waiting` (the line in words, never a name) on the Check-ins page's own signal - `VenueLive` without its poll:
  once when the stream opens, on each signal, on a page shown again. Only people who wait for a host's answer at check-in
  are counted, not the pairs of "ask to play together".
- **The label:** "Copy for the label" (address + passcode as text), QR downloads (`online_venue_qr`, PNG 1200 px and
  SVG, error correction Q), a copy button for the results link; the suggested address is cut at a word boundary.
- **Guests:** the only open event over = "This event is over" with the way to its page (no form, a POST = 422); the
  start time beside each event when there are several; "Not you?" asks first and says the organiser has to let them in
  again; the waiting page shows the typed name with "Fix my name" (withdraws, the form again) and "No connection - we keep
  trying" after two failed asks or when the browser is offline; a signed-in player already checked in gets "Welcome back"
  without the passcode (and a link to "I'm playing instead of someone"). The door's words: "The passcode is wrong, or
  check-in is not open yet. …" - one text for both cases.
- **Logs:** the light heartbeat cache keys use a sha256 of the token, so a replaced link never reaches the app log.

**Not built here:** a separate host role, the second device (C), the venue's own Mercure auth (the topics are public and
data-free), the told-apart name on the guest's own form (§9, a later branch).

**The summary the rule file held** (moved here from `.claude/rules/features/online-competitions.md` on 2026-12-19 to
keep that file within its budget; still true):

- **Online venue - address and check-in** (venue.md §3 "As built: A", 2026-12-17): `online_venue` (one per organisation,
  `slug` 3-20 `[a-z0-9-]`, `passcode` compared without case/spaces, `is_open`; set up closed by `SetUpOnlineVenue`, page
  `online_venue_settings` = ORGANIZATION_EDIT, linked from the edit organisation page). `/play/{slug}` → 302 to
  `online_venue_page` (`/en/play/{slug}`, cs `/hrat/{slug}`). Events = the organisation's **public** online events with
  an online round, from 3 h before the first online round to 6 h after the last one ends (`GetVenueEvents`; finished ones
  last, never preselected).
  `CheckInToVenue` (event lock, every check first): a wrong passcode and a closed venue = one refusal (`door`) and one
  422 page; a signed-in player linked to a going row is in at once only when the link is **proven**
  (`CompetitionParticipant::isProvenToBeThePlayers()` - a name merely picked with "This is me" (`claim`) never hands out a link); a guest's name (ParticipantNameKey, first/last
  swapped - `VenueNameMatcher`) is in at once **only** as the one free exact match (not linked, not used = no check-in,
  confirmed link, online entry, taken-back/declined check-in; no similar name beside it); anything else that matches,
  "I'm playing instead of …", or nobody while the join link takes nobody = `online_check_in_request` `pending`. No match
  + join link on + a solo round open = `JoinOnlineRoundHandler` called in the same transaction. Hosts = ONLINE_ROUNDS_MANAGE:
  `online_venue_attendance` (waiting / arrived / not on the list / missing, live by the data-free Mercure topic
  `/online-venue/attendance/{competitionId}` + 20 s poll), `AnswerVenueCheckInRequest` (a guest never onto an account's
  row; a substitute takes over the rounds the host ticked, as far as they may still go under the lock - `VenueSubstitution`,
  the one rule for the view and the handler - onto a new row or their own proven one; the original's link changes only with
  no round left; or `asNewPerson`), `TakeBackVenueCheckIn` (new link, `checkedInAt` empty, the name needs a host next time,
  an account link made by the yes or since the check-in is undone, an older one loses its confirmation, a linked player's
  next tap is a request). A yes opens the link from the wait cookie until the first round's clock starts (at least 60 min),
  while the row is unchanged and, for a player's request, only with that player signed in; a guest who signs in while
  waiting gets the one-tap form. Limits = `OnlineVenueAttempts` (wrong passcodes strict per address, right ones wide, the
  venue's count refuses nobody). Everything typed is withheld from Sentry (`OnlineVenueSentryScrubber`); "Start over" = `WithdrawVenueCheckIn`. Cookies `msp_venue` (a guest's
  link; venue paths and `/play/{slug}` only) and `msp_venue_wait` (the waiting secret, never in a URL) - both redacted on
  `online_venue*` routes. `/play/{slug}/results` = latest public online round with official results. Venue pages are in
  the Draft and HtmlEscaping canaries. **The same form twice** (a double tap): the form carries a random `form_key` (the
  record's future `wait_token`, only in the page, redacted from logs); under the lock the same key, event and typed name
  within `VenueCheckInRepeat::FRESH_MINUTES` (5) give the same outcome (the link and cookie again while the row is still
  what it gave, or the same request); the passcode is checked first, a guest's repeat waits for the first request
  (`lockOfForm()`) and only skips Turnstile (single use) when it finds that record. **Collisions:** a new person of a name
  the event has (exact or swapped) needs a told-apart `shownName` (`VenueAnswerRefusal::NameTaken`). Host answers go by
  fetch (JSON `{level, message, card}`, `AnswersTheHost`), the list is swapped only when its text changed (typed names, open
  questions, focus, ticks and the place on the screen stay). **Nothing moves under a host's finger:** an answered row stays
  in its place as "X is in" + Undo (`_answered.html.twig`), every swap waits for 3 s without a touch (`HeldList`), a button
  that appeared or moved < 700 ms ago takes no tap (`FreshControls`), answers to different people run side by side.
  `OnlineAccess`: own live round, own next (`nextOfTheirs()`), own last (`mostRecentOfTheirs()`), only then the rounds of
  others. Who gave every round away (`GetVenueReplacement`) is a host's decision at the next check-in.

### As built: the door (2026-12-21)

Jan, 2026-12-21: prefer the MySpeedPuzzling account, no passcode for whoever has the QR code, is signed in or is
remembered; configurable from the most secure to the most convenient, set by the organiser; **Balanced** is the default.

**Policy.** `VenueDoorPolicy` (value object, jsonb `online_venue.door`; the event's own door: nullable jsonb
`competition.online_door`, read through `OnlineVenue::doorOf($competition)`): `who` (`VenueDoorWho`: `list` / `list_and_asked`
/ `anyone`), `passcode` (`VenueDoorPasscode`: `everyone` / `strangers` / `nobody`), `qr` (the QR code skips the passcode -
only counts under `strangers`, `qrCounts()`), `remember_days` (0 or `REMEMBER_DAYS` 60), `account` (no guests),
`signed_in` (`VenueDoorSignedIn`: `pick` / `wait`, 2026-12-22 - "As built: signed-in people not on the list" below).
`VenueDoorPreset` (secure / balanced / convenient / custom) is derived from the switches, never stored. `fromArray()`
falls back to Balanced field by field, so `'{}'` (the column's default, every venue from before) and a damaged value are
Balanced; a door stored before `signed_in` existed takes the value of the preset its other five switches equal, else
`wait` (it waited for a host then) - no migration.

**What changes for a venue that exists today** (they all become Balanced on the deploy; before, every venue was "anyone
may come, the passcode from everybody"):
- *Stricter.* A walk-in whose name the list has not waits for a host instead of joining at once by the join link's rules
  (that is "anyone" now, Most convenient or Custom). In a pair or team round, partners typed by name whom the list has not
  make no new people unless the door is "anyone": the check-in goes to a host. A guest who typed the exact free name of
  somebody on the list still gets that place - with the passcode; at a door that asks nobody the passcode and recognised
  nothing (Most convenient, Custom "passcode: nobody"), that exact match is a host's decision instead (a new name still
  joins at once). The event's join link follows the door (below).
- *Looser.* Whoever is recognised types no passcode: a signed-in player with a proven place, a remembered device (60
  days), the venue's current QR key, a host. Nothing else is skipped - the list, the name rules, substitutes, Turnstile
  and the limits stay.

| Preset | Who | Passcode | QR skips it | Remember | Account | Signed-in people not on my list |
|---|---|---|---|---|---|---|
| Most secure | my list only | everyone | off | off | required | wait for me |
| Balanced | my list + people I let in | only people we don't recognise | on | 60 days | guests welcome | pick their name or join at once |
| Most convenient | anyone with the address | nobody | on | 60 days | guests welcome | pick their name or join at once |

**Recognised** (`VenueDoor::assess()` → `VenueDoorAssessment` with a `VenueDoorProof`, strongest first): a host of the
event (ONLINE_ROUNDS_MANAGE - the page shows them a host card, `host.html.twig`, "Take part yourself" = `?form=1`); a
signed-in player with a going, **proven** place (`isProvenToBeThePlayers()`, not taken back - a claim is nobody's proof);
a remembered device; the venue's current QR key. Being recognised replaces the passcode **only**: the list, the name rules,
substitutes, Turnstile and the limits stay. `opens()` = venue open and (no passcode asked or the right one).
`CheckInToVenueHandler` decides under the event lock, and reads again there what the page read before it (the event and
its own door, the remembered check-in and its participant, the player's places - `assess(fresh: true)`), so a take-back
or a door change committed in between counts; the page asks the same door only to show or hide the passcode field
(`passcode_events`), and `OnlineVenueAttempts::attemptDoor()` counts what the door counted as wrong. **No secret, no
list place:** where the door asked nobody the passcode and recognised nothing, a typed exact free name becomes a
request - nobody joins as a person on the list just by typing their name. A new participant made by the door ("anyone")
also counts in the join link's own buckets (`online_join_ip`, `online_join_event`; over them = `TooMany`), the address
anonymised as every venue limit takes it (`OnlineVenueAttempts::addressOf()`: an IPv6 client by its /64), on the join
page too - one bucket. **Most convenient behind one shared address: 30 new names per 10 minutes** (`online_join_ip`; a
hall behind one NAT is not the February case - people join from home).

**The hosts' queue holds no flood** (`CheckInToVenueHandler::request()`, 2026-12-21 delta review): a guest's name waits
once at an event (`VenueNameMatcher::areSame()` - folded, first and last swapped): the same browser (its wait cookie,
`CheckInToVenue::$deviceWaitToken`) gets that request back, another browser is refused `name_waiting` and never gets the
first one's secret (it would follow the host's yes to that person's personal link). **A name is held 10 minutes**
(`NAME_HELD_FOR_SECONDS`): a request of another browser waiting longer is withdrawn and the new one takes its place
(that browser's waiting page goes back to the form at its next poll, with "Your request ended before an organiser
answered. Ask again below." - `online_venue.notice.request_ended`, said for any withdrawn request the browser still
waited with) - nobody squats a name of the list. From the page a
waiting guest asks for another name by "Fix my name" ("Start over" signed in) on the waiting page, which withdraws the
request: a form sent again from a waiting browser is a 303 to its waiting page, never a second request. A browser's
secret sent with another name withdraws its earlier request all the same - a guard of the handler, one cookie, one
answer. **The guests' queue** holds at most max(50, 2 × the people going) waiting guest check-ins, and one address (of
IPv6 its /64) makes at most 5 new guest requests per 10 minutes (`online_venue_requests`) - beyond either, `too_many`;
checked before anything changes. Signed-in players' requests are outside it: a script filling it keeps no account out.

**Refusals.** Wrong passcode, closed venue and a wrong or old QR key = the one `door` 422 (at an open venue an old key
with an empty passcode says "This QR code no longer opens the door" and drops the cookie, counted the same; while the
venue is closed every key - the current one or an old one - gets the door's words byte for byte and keeps its cookie).
Where the door asks no passcode the refusal stands above the form, never inside the hidden field; no event picked at a
venue door that asks nobody the passcode = "pick an event", nothing counted. `?k[]=…` = a 400 (never a 500), array
cookies are none of ours, and the log line of it is still written (`OnlineTokenRedactor` reads every bag through `all()`). `AccountRequired` (a guest
at an account-only door; also the host's yes to a guest - `VenueAnswerRefusal::AccountRequired` - "Send your time" -
`UnofficialResultRefusal::AccountRequired` -, the guest welcome-back and new partners by name), `NotOnList` (only my
list: a neutral line, no request - also "instead of" a name nobody on the list has). `list_and_asked` = a request; `anyone` + the join link + an open solo round = joins as
before (`newPeopleLeft` is 0 at every other door).

**The QR key** (`VenueDoorKeys`): HMAC(kernel secret, venue id + `online_venue.door_key_seed`), 16 bytes as a 22-character
base58 token, compared with `hash_equals`, never stored, never the passcode. The seed changes with "Make a new QR code"
(`RenewOnlineVenueDoorKey`), a new passcode and closing the venue - each kills every printed copy (a kernel secret
rotation too). The address QR on the label stays keyless; the door QR is its own block on the settings page
(`online_venue_qr?door=1`, only while a door in use counts it - the venue's or the own door of an event open now or
next, `VenueDoor::qrCountsSomewhere()`). A new passcode or a new QR code leaves remembered devices remembered: after a
leaked QR code the team also taps "Forget all devices". `/play/{slug}?k=…` and `/{locale}/play/{slug}?k=…` put the key into
`msp_venue_key` (venue paths, 2 h) and answer 302 to the same address without it (other parameters kept, `no-store`,
`Referrer-Policy: no-referrer`) - the key never stays in an address bar, a history or a Referer; `k` is a
`PrivateAddress::QUERY_PARAMETERS` (no analytics) and `OnlineTokenRedactor` redacts `?k=` / `%3Fk%3D` anywhere and the
cookie on venue routes (Sentry: `OnlineTokenSentryScrubber`). Used once = forgotten.

**Remembered device** (`msp_venue_known` = `<check-in id>.<issued at>.<HMAC with the venue id>`, venue paths, 60 days,
HttpOnly/Secure/Lax): set when a guest gets in while the door remembers - and only for a check-in that proved something
(`VenueCheckInVia::remembersBy()`: passcode, qr, device or account; never `open` nor a row from before `via`), so an open
door's guests are not let in without the passcode once the door is tightened. The handler judges it: signature, issued within
the door's days, after `online_venue.devices_forgotten_at` ("Forget all devices", `ForgetOnlineVenueDevices`), the
check-in it names of this venue, proven as above, still admitted or accepted (a take-back ends it) and still nobody's
account. It recognises the device across the venue's events, but a new event still needs the list or the door's rules. A
signed-in player is remembered by the account (`latestInOfPlayerAtVenue`, same `via` rule), no cookie. "Not you?" forgets
it with the other cookies. A guest still waiting when the door becomes accounts-only: the request is withdrawn and the
page says "This event now needs a MySpeedPuzzling account" with the sign-in (`online_venue.notice.account_now`).

**Host side.** Settings card "Who gets in" (`_door_fields.html.twig` + `venue_door_controller.js`: preset radios, the
switches under "More options", Custom when they match no preset), the door QR + "Make a new QR code", "Forget all devices"
(`ChangeOnlineVenueDoor`, all in `ChangeOnlineVenueDoorHandler`). An event's own door: `online_event_door`
(`/en/online-competitions/{competitionId}/door`, ORGANIZATION_EDIT, "Same as the venue" = null, `ChangeEventVenueDoor`),
linked from the door row of the Online timing page's venue card. The attendance view says how each person got in
(`online_check_in_request.via`: account / device / qr / passcode / open; "personal link" derived for who checked in by
opening it; old rows nothing); the attendance and Online timing pages carry one quiet "door in use" line
(`_door_in_use.html.twig`; not the control room, whose partial has neither venue nor event).

**The event's join link follows the door** (Jan, 2026-12-21; events of an organisation with a venue only, the rest
untouched): accounts only = a guest is asked to sign in (`OnlineJoinRefusal::AccountRequired`, a state page with "Sign in
with MySpeedPuzzling" back to the link), only my list = nobody joins by it (`ListOnly`, also a signed-in player);
Balanced and Most convenient = as ever. `JoinOnlineRoundHandler` decides (`VenueDoor::joinLinkRefusal()`, the event's
own door first) before it writes anything; the join page only spares the form. The join-link card (Overview, Online
timing) and the one in the round's settings say why (`online_rounds.join_link.door_list` / `door_account`). Who joined before keeps
their "You're in".

**Invariants, every preset.** `OnlineVenueDoorTest`'s data provider: a typed name never opens a place linked to an
account; a substitute always waits for a host; a closed venue lets nobody in (hosts neither); a wrong key reads exactly
like a wrong passcode; a guest's check-in never links an account (results reach a profile only through a proven one).
`OnlineVenueDoorPagesTest`'s: no guest sees the list's names, Turnstile stays, a wrong passcode reads like a closed
venue, a wrong key counts in the wrong-passcode limits, watching makes nobody a participant. Also there: cookie flags and
paths, the key off the address on both routes, `?k[]=`, a closed venue's visible refusal and the same words for the right
and a wrong key, a double tap with the key, `via` on attendance, an event's door QR, the join link, another venue's
device, a guest waiting or known at a door now for accounts, an event door sent without a preset (Custom from its
switches, never a silent Balanced). The general venue pages (`OnlineVenueControllerTest`, `OnlineVenueTeamsPagesTest`)
run under Balanced; a test about the passcode of everybody or partners nobody has sets that door itself. Scripts:
`VenueDoorScriptTest`.

### As built: an online evening on one page (B2, 2026-12-22)

An organisation with a venue sets up an evening on one page: "Add event" → "Your online events" → "An online evening"
(name, day, rounds with one puzzle each, Camera on the puzzle / Simple timer). Everything else is the venue's default:
online timing on every round with `OnlineRoundSettingsFormData::proposed(true)`, the join link on, each puzzle secret until
the round's stopwatch starts, the event approved under an approved organisation - so the check-in address works for it
as soon as it is published. The next evening is prefilled from the last one. One message `SetUpOnlineEvening`; details in
`docs/features/competitions-management/creation-wizard.md` "An online evening".

### As built: an event without a list (B4, 2026-12-22)

An event whose join link is on and whose every going person came by a link (`notOnList` for every row - a join-link
guest, a player who joined through it, a venue walk-in) has **no list**: the hosts' check-in page must not speak of one. Decided in
`OnlineVenueAttendanceController` from the rows it already loads (`without_list`, no statement more); one person on
the organiser's list and every list word is back.
- Who walked in is **Arrived** - the "Not on your list (N)" group is left out (it would hold everybody).
- A waiting new name gets the quiet pill **"New name"** (`online_venue.attendance.new_name`) when nothing of
  the event matches it (no candidate, not a substitution) - the round takes nobody new any more, so a host decides.
- "I'm playing instead of …" with no such name: **"Nobody can take over: your event has no list…"** (`instead_no_list`)
  in place of "Nobody on the list has that name".
- The waiting help, the account-name help and "nothing tells them apart" drop "your list" (`waiting_help_open`,
  `account_name_open`, `alike_open`), and a candidate with nothing else to tell is "Nothing more is known"
  (`no_facts_open`, `without_list` handed down to `_candidate_facts` through every partial that shows one).
- Kept: "Missing" = going and not checked in at the venue, as with a list - somebody who joined by the link at home has
  not arrived until they check in. "Name on the list" (the told-apart name of a second person of one name) and "the list
  has just changed" speak of the page's own list.
- Nobody going yet with the join link on is no list too (the first waiting name is a "New name").
- Pinned by `OnlineVenueHostPagesTest::testAnEventWithAnOpenLinkAndNoListUsesNoListWords` (page and `?part=list`) and
  `testAnOpenLinkWithNobodyGoingYetUsesNoListWords`.

### As built: no silent gaps between rounds (B4, 2026-12-22)

The Online timing page says of the **next** round (`OnlineTimingRounds` `$next`, before its start only) who finished an
earlier round of the same event day and has no entry in it: "3 people who finished Solo 1 are not in Pairs 1 · Add them"
(several earlier rounds contributing: "… finished earlier rounds today …"). "Add them" opens the participants sheet on
the round's tab (`participants_sheet` `tab`) - "Copy people to other rounds" stays within one category, so it cannot
copy Solo → Pairs, and nothing is preselected. The whole line is the link (44 px touch target like the lines beside it).
When "N people going are not entered" counts more people than the gap, it comes first and the gap is a part of them:
"2 of them finished Solo 1 · Add them" (`gap_of_them` / `gap_of_them_several`) - never two counts that read like a sum.
Otherwise the gap's own sentence stands first, above "Nobody is in this round yet" when the round is empty (without a
gap, the row is as before).
- **Who counts** (`GetFinishersMissingFromRounds::ofRounds()`, one statement for every next round, none until a round of
  the day has started or has results): going people (`CompetitionParticipantGoing`) with an official result (time or
  pieces; `COALESCE` of the team's and the entry's, did-not-start is none) or a standing Finished tap (tap ≥ the run's
  start, not undone - the `GetOnlineRoundsWaiting` rule) in an earlier round of the same day (`EventRound::$day`, the
  round's zone), matched **by person**: a pair's Finished on its captain's row counts for every member, and a person in
  the next round on any pair/team is in.
- `OnlineRoundGap` (`count`, `fromRound` = the one earlier round's name, null = several), plural texts
  `online_rounds.links.rounds.gap` / `gap_several` / `gap_of_them` / `gap_of_them_several` / `gap_add`
  (`OnlinePluralMessagesTest`).
- Pinned by `OnlineTimingRoundsTest::testWhoFinishedAnEarlierRoundOfTheDayAndIsNotInTheNextOne` (pairs, the captain,
  undo, DNS, another day, a started round, the statement) and `OnlineLinksControllerTest` (the line, its link, and
  beside it: empty round → gap + "nobody", more not entered → "not entered" + "N of them…", the same people → the gap
  alone).

### As built: A1, the venue door (branch `a1-venue-door-page`, 2026-12-22)

For the CJPA tests (24 and 28 February, mostly first-timers with nobody beside them). The rule for every puzzler screen
of `/play/<slug>`: one big button, at most one quiet "Other options", nothing said twice, times in the puzzler's own zone.

**The frame.** Every puzzler page (check-in and its steps, waiting, welcome back, nothing now, event over, send your
time, the host's card, no results, not found) extends `templates/online_venue/_layout.html.twig`: no site header or
footer, like the compete page. On the web a quiet bar holds the way out (the logo + "MySpeedPuzzling" → home,
`data-venue-frame-home`) and the language (`data-venue-frame-language`, the footer's menu that is gone with the footer);
in the apps nothing (`is_web()`) - the native bar is the frame, Back is native. noindex and the `online_join` entry come
from the layout. The organisers' venue pages keep the site's layout.

**Which one are you here for?** With several events open and nothing saying which, the page starts with the choice
(`data-venue-state="choose"`): a big button per event, plain links to `?event=<id>` (`&form=1` kept for a host who
takes part), the start nearest to now on top (`OnlineVenueController::byNearestStart()`: the absolute distance, so a
round that began 30 min ago comes before one in an hour; finished ones last, labelled), **nothing preselected** - no
form before the choice. `GetVenueEvents`' own order (`is_finished, first_start`) is unchanged; the rest of the page reads
it. Exactly one unfinished event (with finished ones besides) = its form at once (`theOnlyOneOn()`), the others under
"Other options" → "Another competition", a link to `?choose=1`: the choice itself, never the fallbacks that would pick
the same event again (nor the welcome back). A chosen event's form posts it as a hidden field; a gone one = the choice
again with `errors.event`. Sign-in returns to `?event=` (and keeps `form=1`: `returnAfterSignIn()`).

**One solid button for a guest** (Jan, 2026-12-22). A guest at a door that takes guests sees the event's name and start
and "Sign in with MySpeedPuzzling" - the only `btn-primary` - with an outline **"Check in as a guest"** under it; the
passcode + name form waits folded below (`guest_form_folded`, `venue_guest_door_controller.js` opens it in place; the
button is a link to `?event=<id>&form=1` = the same form open, for a browser without the script). Turnstile starts only
when the form opens (the controller is put on the form then - never a widget under a hidden form). Its words
(2026-12-25, `turnstile_controller.js`): "didn't load" only when the script or the widget's iframe never came (error code
`200500`); a check that ran and did not confirm (every other code - Cloudflare tries again by itself) says so neutrally
(`online_venue.error.check_not_confirmed`, the `failed` target - also on "Send your time" and a solve in advance). A place
narrower than the widget's 300 px (a 320 px phone: the card leaves 246 px) gets Turnstile's compact widget, never one cut
off at the card's edge. Once the form is open
its own "Next" / "Check in" is the one solid button and "Sign in" turns outline (rendered so, and switched by the
controller's `signIn` target on opening - the 390 px walk found two solid buttons there). Open as before: after
an answer (an error, a notice), with `?form=1`, and for whom the door knows already (a remembered device, the QR code).
A passcode the door did not refuse stays in its field on a re-render (a lost robot check, a missing name); a refused one
never comes back, and none ever goes into an address. "Other options" stands under the form, also while it is folded
(its field joins the form by `form="venue-check-in"`).

**Other options.** One folded `<details data-venue-more>` under the big button holds what most people never need:
"Another competition", "I'm playing instead of …", "Send your time" (`_send_time_link.html.twig` `send_link_in_list`),
their page of an earlier event, "Not <name>?" of a remembered device (a button of the hidden forget form). Send your time
stays in view where it is the reason to come (event over, nothing now, no results - `_head.html.twig` `send_link: true`),
and is gone from waiting, welcome back and the host's card. The passcode field is rendered only when the chosen event's
door asks this visitor (no hidden, disabled copy any more; the server decides again).

**Who is your partner?** (Since 2026-12-23 the server's answer to the check-in step, only for the pair/team rounds the
person plays in - venue-parts.md §9 "The partner step asks only who plays in a pair"; what follows about "Next" and the
step shown by the script is history.) An event with pair or team rounds still to come gets a step of its own after the check-in step
- in the same form, one POST: the partners are part of `CheckInToVenue`'s decision under the event lock (a new person at
a pairs-only event needs a partner or a host), so a step after a finished check-in would change who gets in.
`online_venue_form_controller.js` shows one step at a time: the check-in step's button ("Next", or "Puzzle as <name>")
checks its fields (`reportValidity`) and opens the partner step; the event's name above it goes back; Enter on the
check-in step goes forward, never out; an error about a partner (`team_*`) opens the partner step
(`data-venue-partner-error`); Turnstile gates the check-in step's button, and a form that works again goes back there for
a new check. A check that runs out or fails while the guest is on the partner step (`turnstile:expired`, dispatched by
`turnstile_controller.js`) disables the partner step's buttons too and shows the check-in step, where the widget asks
again; `turnstile:passed` frees them. The round's name stands once when it says what its kind says ("Pairs", never
"Pairs · Pairs"); one help line under the fields. The partner step: one question per round (`_teams_question.html.twig`, no folds and no per-round "I don't
know yet" box any more), "Check in", and the big **"I'll tell the organiser later"** = `teams_later=1` → every round
`later` (`laterInEveryRound()`, whatever was typed). The buttons are disabled only after the browser has read the form
(`setTimeout(0)` - a disabled submitter loses its name/value). Without the script both steps stand one under the other
and the partner step's buttons send it. The join link's team-invite logic is untouched (the fields are its partial's).

**Times** in the puzzler's own zone: `_event_moment.html.twig` writes the event's moment with its zone named
(`organizer_moment()`); `venue_own_time_controller.js` rewrites it in the browser's zone (with the zone's name) only when
that gives another wall time.

Tests: `OnlineVenueControllerTest` (the frame on every state + the app, Other options holds Send your time, the choice
first and nearest first, nothing preselected, "Another competition" followed to the choice), `OnlineVenueDoorPagesTest`
(one solid button for a guest, the folded form and its link, the passcode kept or not), `OnlineVenueTeamsPagesTest`
(the partner step, its buttons, the later button checks in without a partner), `VenueDoorScriptTest` (the two steps,
the check running out on the partner step, the guest's form opening - jsdom).

### As built: signed-in people not on the list (branch `a1-venue-door-page`, 2026-12-22)

Jan, 2026-12-22: "if it is a paid online competition it might be sensitive, but otherwise I would allow match else
join". A door switch like the others (venue settings and an event's own door, under More options):
**"Signed-in people not on my list"** = *Pick their name or join at once* (`VenueDoorSignedIn::PickOrJoin`, `pick`) or
*Wait for me* (`Wait`, `wait` - what every door did before). Presets: Most secure waits, Balanced and Most convenient
pick or join. Guests are untouched (their rule is "Unknown people", `who`).

For a signed-in player linked to **no** row of the event, after every door check (passcode / QR / remembered device as
the door says, the rate limits), in `CheckInToVenueHandler::pickOrJoin()` (step 3b, under the participants lock):
- **Only where the join link's rules may take people**: never at an event that manages registration (a paid one: a host
  decides, as the switch's help line says), never for a player a host took a check-in back from at this event
  (`OnlineCheckInRequestRepository::wasTakenBackFromPlayer()` - a take-back always leads back to a host), and the
  participant-linking refusals hold (participant-linking.md D11, `GetRefusedParticipantLinks::ofPlayer()`, one
  statement): a refused pair (declined, "Not this person", "Not me") is never offered, three refusals by the organiser
  end the player's own way in at the event (`VenueAccountOffer::$claimsEnded` - a host decides).
- **"Is this you?"** = the free names of the list close enough to their own profile name for one tap
  (`VenueNameMatcher::isOneTapMatch()`, narrowed in the delta review of 2026-12-22: the profile name is the player's own
  to change, so a free account renamed "Novak" must not reach every "… Novak"): the same name or first and last
  swapped; every word of one a word of the other **only when both have two words or more** (a one-word profile name gets
  exact matches only); a typo **only when both have two words or more and the first and the last word each differ by
  one letter at most**. **At most 3** (`VenueAccountMatches::MOST_OFFERED`); more = none offered, a host decides. A free
  place that matches only loosely (`VenueNameMatcher`'s other similar names) is never offered and makes
  `VenueAccountOffer::$hostDecides`: with nothing offered a request, and "None of these, I'm new" past it a request too
  - never a new participant next to a place that may be theirs. **Free** = `VenueNameCandidate::isFree()` (no account,
  not used, not kept for an invited account, going) and no other account's pending link request for it, its last
  check-in not taken back, nobody playing instead of it (`VenueAccountMatches`). Refusal `which_one`, nothing written;
  the page (`data-venue-match-step`) hides the answered steps and Other options (they go along), "The host has this name
  on the list." / "… these names …" (`help` / `help_several`), one button per name - **solid when it is the only one** -
  "Yes, I'm %name%" and a link-look "None of these, I'm new". Each answer names its place by an opaque token
  (`hash_hmac` of the app secret + the viewer + the place, 24 hex, `CheckInToVenue::$match`) - never the place's id. The
  page does show names of the list: whoever sets a profile name learns whether free places of (nearly) that name exist -
  the narrow rule and the limit of 3 keep that small.
- **Yes**: the token is looked up among what is offered *now*; the row is read again under the lock (still unlinked, not
  checked in, going, not taken back, not replaced) - else a request about it (two accounts on one name: the second asks
  a host). Then `ParticipantLinks::link(…, ParticipantLinkMethod::VenueMatch)` (`venue_match`: like `claim`, nobody's
  proof - `isConfirmed()` false, `isThePlayersOwn()` true; the participants sheet says "linked by themselves"; treated
  as a claim where a claim is special: `TimeProposalOwnership::lateLinkIsAClaim()` refuses its time proposals when made
  after the round's start, `GetParticipantsToConfirm` lists it as a picked name for the league organiser),
  `confirmOnlineLink()`, the rounds and teams as any check-in, `admit(…, linkedAccount: true)`. The hosts' attendance
  says "picked their name" (`VenueAttendanceRow::$pickedTheirName`: a check-in of theirs still admitted with
  `linked_account`, also after later check-ins by their account);
  **Take back undoes the link** (`TakeBackVenueCheckInHandler::linkCameWithTheCheckIn()`, as for a host's yes). Their
  next check-in is step 3 (their account holds the confirmed link).
- **"None of these", or no name like theirs**: a new participant at once through `joinAsNew()` (the join link's
  handler in the same transaction, pair/team rounds through the partner step; the join link off or no open round =
  a request). A door for the list only (`who = list`) takes nobody new: back to the rows below (`not_on_list` / a request).
- **Their name only matches places that are not offered** (another account's, used, asked for, too loose, more than
  3): the steps below - a host.

Open notes: one tap still takes a free place of the same name - a profile renamed exactly as a free row of the list can
take it (and its personal link, which the linked account holds from then on: the point of the link); the narrow rule
and the limit of 3 make that a guess of one exact name, not a sweep. At Most convenient a guest's exact free name goes
to a host (no secret proves it) while an account may pick it - Jan's preset taken literally; Balanced links at once also
at an event whose claim policy is "approval" (the venue's switch decides at the venue, the claim policy on the event's
pages).

Tests: `OnlineVenueSignedInDoorTest` (presets + the fallback of an old door, one tap + attendance + take back, only names
like theirs - one letter apart too - and never another account's, one asked for or a refused pair, three refusals = a
host, the one-tap rule: a one-word profile name, a typo on a short name, "None of these" past a loose match and a
fourth match = a host; "None of these" and no match = new at once, managed registration / taken meanwhile / Wait = a
host), `ProposeRoundTimeHandlerTest::testALateLinkThatIsProofMayPropose` (`venue_match` refused late like `claim`),
`ConfirmLeaguePlayersTest::testANamePickedAtTheOnlineVenueDoorIsAPickedNameToo`,
`OnlineVenueCheckInTest::testATakenBackPlayerHasNoWayBackToTheNewLinkWithoutAHost` (also under pick or join),
`OnlineVenueDoorPagesTest::testASignedInPlayerLikeAFreeNameIsAskedIsThisYou` (the page, the token, the rendered form
through its own Yes = in) and the settings test (the switch on the venue and on an event's own door, a preset wins over
it), `VenueDoorScriptTest` (the question alone, both answers lock).

## 4. Two devices (C)

Today one device holds the entry (`OnlineEntry::$activeDeviceId`) and the second screen only shows.

- `OnlineEntryDevice`: online entry, device id (unique together), `hasCamera`, `hasControls`, `hasSound`, last seen. At
  most one camera and one sound device per entry. `activeDeviceId` stays and means the camera device.
- Pairing: the first device shows a QR code and a code of 6 characters (no look-alikes), valid for 10 minutes and once.
  The second device opens `/pair`, types it and gets the participant's personal link.
- **Done** from any device of the entry with controls, each with its own synchronised clock. **One rule, everywhere:** taps
  of one run from *different* devices within the 10 seconds of undo are one finish, its time is the earliest of them, and
  an undo or "Keep puzzling" on any device takes back all of them. One device alone behaves exactly as today (the last
  counting tap).
  - A tap of *another* device outside those 10 seconds never replaces a finish that stands. One that arrives late (a phone
    that was offline) and has an **earlier** moment changes nothing by itself either: the review shows it to the host, also
    when the result is already confirmed.
  - Where the rule lives: one PHP class used by `OnlineReviewAssessment` and `OnlineAutoConfirmation`, and its twin in
    `compete_flow.js` (`currentFinish()`), pinned against the same cases.
  - The state tells every device of the entry the current finish (id, moment, device) - today only a count.
  - The review's flags `takeover`, hidden page and offline count per role: a paired device is no takeover, and only the
    camera device's absence matters to the evidence.
- The camera device hears of a Done made elsewhere (Mercure, then polling) up to 15 s late, but its buffer holds 5 s. With a
  paired device it keeps **60 s** (about 12 MB) and takes the photo and the burst for that moment from the buffer.
- Finish photos and bursts of a Done are accepted for 10 minutes after the result is confirmed
  (`RegisterOnlineMediaHandler` refuses them today, and automatic confirmation takes 30 s). A missing photo never blocks
  the result.
- A device that dies: the other may take its role at any time, also mid-round.
- Pairs and teams keep one entry: a partner's phone is a device like any other.

### As built (branch `venue-devices`)

- **Roles come from the device.** Each device keeps a mode per participant in localStorage (`compete_flow.js`
  `DEVICE_MODES`): `both` (a device alone - exactly as before), `camera` (films: a big calm picture with "Filming your
  puzzle" and a smaller Finished button), `controls` (the clock, Finished and undo; the simple timer's look, no camera, no
  welcome, no detection). **Finished is on every device, always** - what a device is for only decides how it looks
  (`deviceLook()`), and two taps are one finish. Every
  `device.ready` says `roles {camera, controls, sound}` (and `paired`, which the server ignores); a ready without them (an
  old page) is exactly what it always was. `OnlineEntryDevice` rows exist only for devices **paired with a code** (plus
  `rolesAtMs` - an older declaration arriving late changes nothing).
- **The server decides who is paired**, from its own record: `online_pairing_code` keeps the device that showed the code
  (`device_id`) and the one that typed it (`used_by_device_id`), for the link as it is now (`OnlineDevicePairs`, the
  state's `entry.pairs`; a chain of codes is one group). Only then are a device's roles read and its row made; the
  device that was ready before it was paired gets its row with its partner's first ready. A device that only *says* it
  is paired, or one paired in another group, is what a second device always was: it takes the entry, the review flags
  `takeover`. A controls-only ready never takes `activeDeviceId` and never sets
  `readyAt` or the clock values; a device taking the camera or the sound takes it from the others.
- **Pairing.** "Devices → Use a second device" asks `POST /api/compete/{token}/pairing-code` → code, expiry, `/pair`
  and a QR code of `/pair#CODE` (the fragment never reaches a server, the SVG is never cached). `online_pairing_code`
  keeps only SHA-256 of the code and of the personal link it was made for (a link made anew kills old codes); 31
  characters without 0/O/1/I/L; redeemed under a row lock, so two devices typing it at once never both get it.
  `/pair` → `/{locale}/pair` (cs `/sparovat`, PreferredLocale) - one answer (422) for wrong, expired and used codes,
  limits `online_pair_ip` 20 / 10 min (IPv6: the /64 network) and `online_pair_site` 3,000 / 10 min - **only codes that
  open nothing count**, a whole hall pairs over one Wi-Fi - `OnlineTokenRedactor` keeps the typed code
  out of logs and Sentry. Success = 303 to the personal link with `#paired` → the device becomes `controls`. The device
  that showed the code sees the new pair (it polls every 3 s while the code works; after `expiresAtMs` the code goes
  from the screen, with a line that says so, and so does the poll) and turns into `camera` - only
  then, once (`compete_flow.js nextDeviceMode()`). From then on both say "Your second device is connected", also while the
  other one is not ready yet. A device kept as `camera` whose entry has no other device (the next round, another day) films and has
  Done (`effectiveMode()`). **A mode never outlives its pairing:** a device in no pair of the state is `both`, and that
  is what it keeps (a link made anew, a page opened without a code).
- **Never a camera round without a camera.** A Done-button device is not ready in a camera round until another device of
  the entry films: "I'm ready" stays off and the page says why, with "Film with this device" beside it
  (`cameraMissing()`; the same notice while the round waits or runs). It is never asked for the camera by itself. The
  server keeps its own check: the review flag `no_camera` (every device that was ready said it did not film) holds the
  automatic confirmation. In a simple-timer round, which films nothing, the Done button alone is ready (`readyAt`).
  Under a disabled "I'm ready" stands the first thing that is really missing (`readyBlocker()`: camera and clock, camera,
  clock, the raised-hands test, nobody films yet - the last one with "Film with this device" beside it).
- **One button, one thing.** "Film with this device" takes the camera (`both` - it keeps Finished; the other one becomes
  `controls`). "Use only this device" ends the pairing: event `device.unpaired` → the codes of the two used up to its
  moment are deleted (a tap told late never ends a newer pairing; the device rows stay for the review), the entry is
  signalled, and the other device says "No longer connected" and records nothing until "Use this device instead". A Done
  made on it before it heard of that (it was offline) counts - the moment of a real Done is never lost (coordinator's
  decision, 2026-12-17) - and its page then says so with the time (`ownTapMoment()`) instead of "records nothing any more".
  The device that stays says in its row that it films (its `device.ready` without a pairing), so a phone paired later finds
  a device that films. The device let go while offline, once back, may still take itself for one of two and say so: a
  `device.ready` with `paired` from a device no code pairs with anybody (let go, or never paired) never takes the entry
  from the device that holds it, whatever roles it names (none too) - only a choice of the person does, sent with
  `takeover` ("Use this device instead", "Film with this device", "Use only this device"; `RecordOnlineEntryEventsHandler`;
  before, both devices ended up locked out). "Connect
  the two devices" (a second browser on the link that was never paired) leads to `/pair`.
- **The photos are agreed to where one stands.** A Done-button device that never agreed is asked in a panel under the
  screen it is on (`filmConsent`, the same text as the welcome, no QR code) - Finished stays above it, and it stays the
  Done button until it agreed. A heartbeat still naming the dead phone never sends it back to `controls` before its claim
  is through.
- **A round without a camera** speaks of no filming anywhere: every device is a full timer, the panel is one quiet line
  ("Use a second device"), the words on `/pair` are the same for both kinds of round.
- **A device that dies.** The state's `entry.devices[].lastSeenMs` = the last heartbeat of each device, from redis (a
  field of its own in the round's presence hash, `OnlinePresence::lastSeenOfDevices()`; the heartbeat's answer is
  unchanged and it still never touches Postgres), else when its row was last written. Judged against the same answer's
  `serverNowMs` (`partnerSilenceMs()`), so a page without a connection claims nothing. Devices beat every 15 s: from 16 s
  the page asks every 5 s; from 20 s the filming device's Finished has its normal size; from 45 s the page says "Your
  other device stopped answering. No pictures are being taken." with "Film with this device" (the filming one: "Use the
  Finished button here."), under the Finished button, gone once the device is back. The sound plays here then too.
  **One fact, one place:** `deviceLook()` says whether the other device answers (`partner` = `answers` / `silent` with
  `silentSinceMs`), and the warning, the Devices panel's line ("Your other device is not answering (since 18:42)" without
  the tick, "connected" again when it is back) and the size of Finished only read it. One warning at most, the one that
  fits the device - never "no pictures" on the one that films; "Film with this device" stands in the warning while there
  is one, in the panel otherwise. Pinned by `online-finish-rule-harness.mjs` (each device going silent and coming back).
- **The finish rule** is `OnlineFinishRule` with its twin `finishOf()`, both pinned by
  `tests/fixtures/online-finish-cases.json`. Decided on the way: the 10 seconds count from the finish's first tap
  (sorted by moment); two taps of one device are never one finish; which finish stands goes by arrival - a later one
  replaces it only when it shares a device and is later; for the review's suggestion a finish taken back by "Keep
  puzzling" stays (as before) but gives way to any later finish, for the page and the automatic confirmation it is
  gone; a confirmed result freezes the standing finish at the confirmed moment (a later-arriving earlier tap of the same
  finish goes to `earlier_tap_elsewhere`); the undo window of a finish ends 10 s after its **last** tap (page and
  automatic confirmation). An undo or "Keep puzzling" made on another device than the tap names that tap's id; the page
  keeps such take-backs (`progress.takenBack`, with their moment) until the state has them. **A tap made after its finish
  was taken back is a finish of its own** (`takenBackAtMs` = the `client_ms` of the undo or "Keep puzzling"), also within
  the 10 seconds: a wrong tap undone on one device never swallows the real Done on the other.
- **Where it is used:** `OnlineReviewAssessment` (suggestion and reference tap; `finishRule` for the automatic
  confirmation), `OnlineAutoConfirmation` (no more `continuedTapMoments()`), `OnlineAccess` (a round's open end - a tap
  after the end still answers it, as before), the state (`entry.finish`, `entry.runTaps`, `entry.devices`; `taps` kept
  as it was). Unaffected on purpose: `OnlineAccuracy` (reads the assessment), `GetOnlineEntryRecordedMoments` /
  `OnlineReviewMoments` (gap marks per moment). **Not yet:** the control room's tap column (`GetOnlineLiveParticipants`)
  still shows the last tap not undone by its own id - with two devices it may show the later tap of a finish, or a tap
  taken back through its partner (`docs/TODO.md`). Detection `on` with two devices still suggests the first tap.
- **The automatic confirmation** of a device alone takes what it always took: the tap the review suggests, unless the
  participant went on from it. Only with paired devices it takes the finish their pages stand on.
- **In a camera round a finish is confirmed by itself only with pictures around it** (`OnlineFinishPictures`), one device
  or two: a finish photo or burst of a tap of that finish, or a periodic picture taken at most 90 s before it - and only
  one that is really in the store (`verified_bytes`). Else it waits for a host with the flag `no_finish_pictures` ("No
  pictures around the finish - the last one was taken at 00:20"; a camera that died is the same case for one device as for
  two). Settled without anybody once pictures come: a newly verified one asks for the confirmation again
  (`OnlineFinishPictureArrived`), and so does the round's end. The puzzler reads why (`entry.waitsForPictures`), the control room's tile has a chip. Rounds
  a person reviews are unchanged; the simple timer needs no pictures.
- **"Keep puzzling" after the result was recorded by itself withdraws it** (2026-12-17, one device too). One rule, in one
  place: `OnlineReviewAssessment::automaticResultTakenBack()` - the official result is still exactly what the automatic
  confirmation wrote and its finish was taken back ("Keep puzzling", or an undo that arrived late;
  `OnlineFinishRule::$takenBackMomentsMs`). `OnlineAutoConfirmation` then clears the official result through the one write
  path and puts the online entry back to pending (`OnlineEntry::withdrawAutomaticConfirmation()`), so there is nothing to
  teach to each page: the review, its counters and filter, the control room, the puzzler's page, the results desk, displays
  and public results all see an entry without a decision, and a second finish that is late or has no pictures waits like any
  first one. A second finish (or the pieces) that may be recorded by itself replaces the old one in one step.
  - **A host's own result taken back is another case** (`OnlineHostResultTakenBack`, 2026-12-20): a person typed a result over
    the puzzler's Done (or over their recorded time) and removed it again. The Done counts as before: the online entry is
    pending and the confirmation is asked for 30 s later under the same rules, as after a Done (before, it stayed "being
    verified" until the round ended). Not when they had confirmed it in the review.
  - **A recorded time a host removed stays removed**: the automatic result itself, or the very same time (or pieces) typed
    over it. It is their word on the own time, kept on the online entry (`reviewedBy` beside `autoConfirmedAt`,
    `OnlineEntry::automaticResultRemoved()`), so nothing typed and taken back later brings it back. A Reset clears it.
  - **Published results are final here too**: a result a host removes from them never comes back by itself, nor when they
    are published in the 30 s before the queued confirmation (`OnlineAutoConfirmation` checks it again). A Done nobody touched, or one
    made after the host's removal, is still recorded although the host published meanwhile.
    The one left out on purpose: a host types a time in the wrong row while the player solves, the player taps Done, the
    host removes it afterwards and the results are published within about 30 s - the Done is not recorded and waits for the
    review, because published results are final.
  - **A removed result is no result, everywhere** (2026-12-20, `OnlineReviewAssessment::isWithoutResult()`): no official
    result, and either the online entry is confirmed (a host removed it since) or a host's removal after the finish was the
    last word of published results. The walk: the page went on saying "Your time is recorded" and the board kept them first -
    both judged by the online entry, not by the official result. Now the state carries `entry.noResult` (every member's link
    of a pair or team), the page says "No result recorded - the organiser has no result recorded for you. The Finished tap at
    00:01:53 is saved. Something wrong? Tell the organiser.", shows no time as a result, closes the window after Done, and
    keeps "Keep puzzling" while the clock runs. Nobody else is told: no row on their board, no name.
    While the own time is about to come back (pending, the confirmation queued) the page says "saved", never this - no flicker.
    The page hears of it from the board (its "recorded" result has no row: `boardDiffers()`), else by its own slow check.
    The control room and the review say "Result removed" instead of "Confirmed"; the review's other lines go with it
    (`officialLine()`, `lookLine()`): "No official result: it was removed after it was confirmed" without the source, and
    "Nothing left to confirm · results removed: 1" instead of "Everything is confirmed". A paired phone says "Recorded on
    your other device" only while there is a result.
    **The profile follows the host** (`OnlineDeskResultToProfile` asks, `AddOnlineResultToProfileHandler` decides, whoever asks):
    - *Results not published yet*: only a removal ("did not start" too) goes through, at once. **Every value a host typed waits
      for the publishing** - the first one for a puzzler without a result and a correction of any result alike. A time of the
      puzzler's own that is already on the profile stays there until then, and publishing replaces it by the host's.
      What the online timing confirmed (by itself, or a host in the review) is the puzzler's own finish, never a typed value
      (`OnlineResultConfirmation::isConfirmedResult()`): it goes to the profile at once, as before.
    - *Results published*: every change follows at once.
    - *The own time is about to come back* (a host took back what they had typed over it): the result stays and the handler
      looks again 5 s after the queued confirmation. The same time: the same result, with its photo, reactions and place in the
      feed. No time (the confirmation refused, published meanwhile): it goes.
    - A result the player changed stays theirs.
  - **Another finish after the removal waits for a host** (`OnlineReviewAssessment::isFinishAfterRemoval()`): a Done, or the
    pieces, that reached the server after the host removed the confirmed result - also one tapped offline before it. Nobody has
    seen it, so it is never recorded by itself and never passed over: the board row is `waiting`, the round does not publish
    itself over it (the latest moment after the end stays as for any waiting finish), it counts in "to confirm", the review
    shows it as still to decide, the control room says "Finished again", and the page says that the organiser looks at it
    (`entry.waitsAfterRemoval`). Confirming it, or typing and removing a result again, decides it. Nothing is stored: the
    finish's arrival is compared with the removal's time. Once the results are published, a finish made before the removal
    changes nothing. While they go on after a removal their pictures are taken again (also when a host had confirmed the
    removed result), and a page held on the end of the round still asks for the pieces.
  - Queued at once with the event (no 30 s), again by the round's end. Also when the round was switched to the review.
  - **Never over a person:** confirmed (the same moment too), typed at the desk (typed back too), pieces missing / solved
    puzzles added, marked qualified, or the round's results published (a "Keep puzzling" from a phone offline till then)
    = theirs, not reopened. One rule says it: `OnlineReviewAssessment::decidedByPerson()`, beside
    `automaticResultTakenBack()` - the withdrawal asks it, and so does the state (`entry.decidedByPerson`, below).
    Publishing and unpublishing a round's results take the participants lock (`PublishRoundResults`,
    `UnpublishRoundResults` are `SerializedByLock`), so a publish never lands between the withdrawal's read and its write.
    A person who types at the desk the very result the automatic confirmation wrote makes it theirs: that write is
    applied (`resultEnteredBy` = them), not "unchanged" (`RecordRoundResultsHandler`: a result change by a person over a
    result nobody entered), so a later "Keep puzzling" does not take it back. The results desk sends such a value
    although it equals the server's (`PendingChanges.set(…, adopt)` for a row `enteredAutomatically`; a row a person
    entered stays a no-op), and so does the participants sheet: its state carries `enteredAutomatically` per place and
    team (`GetParticipantsSheetState`, live updates too), the result cell's `resultAction()` sends the same value as an
    `adopt` change through the sheet's queue. Its undo sends nothing: only online timing writes an automatic result,
    so the result stays the organiser's, with the same value. A desk row whose automatic result was
    taken back shows no "Entered" time (nobody's write, no result).
  - While they puzzle on, the review suggests and opens on nothing (`no finish`; `review_logic.js openingMoment()`), the tap
    is marked "Not complete - kept puzzling", and the control room shows no finish. Once the round is over without another
    finish or pieces, the old tap is the suggestion again - a person decides.
  - Two devices: a finish of the other device made before the moment they went on from is never recorded by itself.
- **The puzzler's page says nothing final before the server did** (`finishCaption()`): after the undo window "Your time is
  saved" (camera round or not - "checking the pictures" made people worry, 2026-12-21; the camera round's caption keeps its
  own key `online_devices.saved.pictures`), pieces "Your result is saved", "recorded" only once
  the state says confirmed - or `entry.decidedByPerson`, below -, "waits for the organiser" as soon as that
  is known, and "being verified" when nothing came for two minutes. It asks 32 s after the finish, then every 5 s, after two
  minutes every 30 s (`confirmationPollMs()`).
- **A result a person decided is final on the puzzler's page** (decided 2026-12-17): the state carries
  `entry.decidedByPerson` = the official result (`{seconds}` / `{piecesPlaced}` / `{didNotStart}`) whenever
  `decidedByPerson()` says so - in a round the organiser reviews too. The page reads it, never a rule of its own
  (`personDecision()`): the finished screen (or the end screen) shows that time with "The organiser confirmed your time"
  (pieces: "The organiser confirmed your result" + "Pieces placed: N") under the time - the title above it says "Your time is
  recorded" as before, also once the results are published (no title over a person's pieces or "did not start") -, and
  under it, quietly, "Something wrong? Tell the
  organiser." No undo, no "Keep puzzling", nothing "saved", "waiting" or "being verified", no pieces question at time
  up; a page still on the Finished button switches to that screen. The texts take the places of the captions they
  replace, so nothing above them moves when the decision comes in. A tap that still arrives (an offline phone) is
  recorded as it is (the review sees it as a later tap) and changes nothing; the let-go device's page then says "records
  nothing any more", never "saved". Nothing pushes a person's decision to a phone, so the page asks for it: after the
  confirmation polls of an automatic round (and once it was recorded by itself), and in a round the organiser reviews,
  every 60 s (`DECISION_POLL_MS`) for two hours after the finish or the pieces (`DECISION_WATCH_MS`,
  `confirmationPollMs()`), until a person decided; a result waiting for the organiser keeps its 30 s poll.
- **Review flags:** the devices paired with a code count as one for `takeover`; a paired device's camera lost / hidden
  page / offline / reload is left out only while another paired device really held the camera (from the `device.ready`s);
  `several_taps` counts finishes none of whose taps was undone; new `earlier_tap_elsewhere` (count, seconds) and
  `no_camera`.
- **The camera moving between two paired devices is a calm note** (Jan, 2026-12-17), no warning: "Camera moved to the
  other device at 23:41" (`OnlineReviewNote`, the entry's `notes`), a plain chip not counted as a flag, and in the
  timeline with the last photo before and the first one after it. Automatic results go through.
- **A late Done waits for a host** (Jan, 2026-12-17), in **every** round that confirms by itself, the simple timer too:
  `OnlineLateReport`, `OnlineAutoConfirmTiming::MAX_LATE_MS` = 15 000. How late = the server's **first** receipt
  (`received_at_ms`; a resend of the same id changes nothing) minus the moment the event claims.
  - Over 15 s it is never confirmed by itself - the Done the automatic confirmation would take (of two devices' taps the
    one whose moment counts, also when the other came in time), or the pieces reported at time-up (the latest report by
    its moment). The same after "Keep puzzling" - the old automatic result is gone by then.
  - The review shows a box: the claimed moment, the arrival, how late, the photos before and after that moment; the list
    row says "Came 02:18 late"; confirmed as always, the lateness stays readable (`late` + `waiting` on the entry). The
    control room's tile has a chip (`waitsLateMs`). A round the organiser reviews anyway is unchanged.
  - The puzzler's page: "Your result is saved and waits for the organiser …" - from the state (`entry.waitsForHost`, only
    then), and already offline once the event in the outbox can only arrive too late (`compete_flow.js waitsForHost()`,
    `LATE_MAX_MS` pinned to the PHP constant). When the event left the outbox it asks for the state
    until that knows the event, then every 30 s for the decision.
  - The event keeps its id and moment in IndexedDB over a reload or a closed page (`online-outbox-harness.mjs`).
  - `ARRIVED_LATE` (30 s, the device heard meanwhile) stays a flag of the review only; a moment later than its arrival
    (`clock_ahead`) is held as before. Part D's live results must show `waitsForHost` results as waiting.
- **Hearing the other device:** a private Mercure topic `/online-entry/{key}` (signal `{type: "online.entry"}`,
  `OnlineEntryLiveSignal`), in the subscription **only while the entry has paired devices or belongs to a pair/team** - the
  characterisation test pins one person's device;
  `round_state.js roundTopicCount()` leaves it out of "how many rounds", so a paired page of a
  one-round event still beats slowly after the end; plus a state poll every 15-17 s while a paired round runs (no clock
  sync with it).
- **A partner's phone follows the pair's round** (2026-12-20). One phone times the pair; the others - replaced by it, opened as
  a second screen, or still on the start page - were told nothing of the Done, since only paired devices got the signal.
  - The topic's key is the **team's** id (`keyOf()`; without a team the entry's): before anybody is ready the pair has no
    captain and every member's page holds its own row, so the entry's id would be another one after the first "I'm ready".
  - `compete_flow.js followsTeam()`: in a pair/team, and this phone is not the one that competes. Its screen: the clock while
    they solve (the start page stays what it is, with the live banner), then the pair's time and place, then the end - the
    same a fresh browser gets, also after a reload. The second screen of one person stays as it was.
  - **It only looks**: no camera, no Finished, no undo, no "Keep puzzling". Only the pieces at time-up are asked on a
    replaced phone too - either of them may answer, and the other one moves on. "Use this device instead" on
    the replaced phone is the only way back, and it is a tap. Also right after a reload: the page keeps that it was replaced
    (`progress.takenOver`) and starts from it, until the first heartbeat says that nobody else holds the link
    (never on a device connected by code: it has Finished always). One person's own
    phone still starts as the one that competes - it must never wait for an answer to be let in.
  - No polling while the stream is there. Without one such a page asks for the state every 30 s while the round runs
    (`FOLLOW_POLL_MS`), nobody else does.
- **Evidence:** a camera device with a partner keeps 60 s of frames, capped at 16 MB (`frame_buffer.js setWindow()`),
  and for every tap of another device in its run takes the nearest frame (640×360 - the buffer's, not a full-resolution
  still) as the `button` photo and the ±5 s burst. `RegisterOnlineMediaHandler` accepts `button` / `burst` of a
  `finish.button` of the entry up to 10 minutes after `reviewedAt`.
  **After an automatic confirmation the run's pictures are still taken** - the round goes on, "Keep puzzling" may follow:
  periodic ones until a minute after the end, sent up to 10 minutes after it; a photo whose tap has not arrived yet is
  accepted too (it came 50 ms before it). After a person's confirmation it is closed as before.
- **The control room** shows a pair as a quiet "2 devices"; the amber "Also open on another device" is for one that is not
  paired (`otherDevice.paired`).
- **"Tap here once"** (a page opened again): its place stays, empty, until the finger is up and the click has come
  (`TapHold`) - any tap is that first tap and does its own thing; before, the page jumped up under the finger and the
  button lost its click.
- **Sound** on one device: by default the Done-button device (the one in the person's hand); "Play it here" moves it.
- **Video (for V):** a `controls` device passes `secondScreen: true` in `planVideo`'s input only (never to
  `screenFor()` / `recordingAllowed()`), so `hallPlan()` gives it `room: 'screen'`; the key controllers are untouched.

## 5. Time-lapse (G)

- One picture (1280 × 720, about 120 KB) every 3 seconds. 20 pictures make one file, sent once a minute: 2 hours are
  120 uploads and about 290 MB, over today's 500 MB limit per entry for a round of 3.5 hours or more.
- Own consent, apart from the evidence's: `hasWithdrawnOnlineMediaConsent()` blocks all media of an entry today. Off = no
  pictures for a time-lapse, the round goes on as usual.
- Chunks carry the run they belong to: a Reset starts another time-lapse.
- A new media kind `timelapse_chunk`, with its own limits and its own retention. **Accepted after the result is
  confirmed**, unlike evidence (`OnlineEntryAlreadyConfirmed`), because the last chunks arrive after Done.
- The phone keeps waiting chunks in IndexedDB and gives them up before any evidence when space runs out.
- Rendering: ffmpeg in a worker of its own with its own queue, never `async`. Input = chunks from R2; output = MP4
  (H.264, 30 fps) with the round's clock, the final time and two logos. Starts when the last chunk is in, or 3 minutes
  after Done. Many people finish close together: measure the seconds per video before choosing the worker's size.
- "Your time-lapse is ready" = the page, the bell and a push. It is also shown on the round's results page.
- Watching: short-lived signed links. Downloading: only the owner. Others watch while the owner allows it, until the
  video is deleted (30 days).

### As built: G, pull request 1 (branch `venue-timelapse-capture`, 2026-12-18)

Capture, upload, consent and retention. Rendering, the worker, "ready" notifications, watching and downloading are
pull request 2.

**Behind the switch `ONLINE_TIMELAPSE`** (`.env` `0`, `OnlineTimelapseSettings`, docs/features/feature_flags.md): while
off nothing of the time-lapse shows or runs - no panel or texts on the page, `participant.timelapseOffered` /
`participant.timelapse` false in the state (no pictures), the switch's API a 404 and every chunk refused
(`timelapse_off`). On once the `timelapse` worker runs on lily and the own bucket is configured (pull request 2).

- **Switch** "Make my time-lapse": `competition_participant.online_timelapse_consent_at` (null = off, **off by
  default** - it is a consent; open question for Jan), `CompetitionParticipant::changeOnlineTimelapseConsent()` /
  `wantsOnlineTimelapse()` (on and the media consent not withdrawn). `ChangeOnlineTimelapseConsent` (participants lock)
  over `POST /api/compete/{token}/timelapse` `{consent: bool}` → `{timelapse: bool}` (`ApiTimelapseController`, the
  events' limits; the `compete_` route is redacted by `OnlineTokenRedactor` like every participant API). State:
  `participant.timelapse`. Switched off after it was on = the pictures taken so far go after the commit
  (`DeleteOnlineMediaOfParticipant(timelapseOnly: true)`, only `….mjpeg` leftovers). The page: the panel
  `assets/online/timelapse_panel.js` (venue-parts.md §0 seam) in the lobby's "Change my settings" (`waiting`); Get ready asks
  for it as one of its short things since 2026-12-29 (venue-parts.md §2, one owner of the answer: `timelapse_consent.js`),
  camera rounds only, never in a preview, texts `online_timelapse.switch.*` ("You can change it until the round starts" -
  it is not on the running screen); after an answer it asks the state again (`context.refresh()`, new in the panel
  context) and holds the answer for 15 s against a state fetched before it.
- **Capture** `assets/online/timelapse.js` (`TimelapseCapture`, `timelapseCapturing()`): one picture every 3 s
  (`FrameGrabber.timelapse()` = at most 1280 × 720, a portrait camera 720 × 1280, JPEG 0.7, never upscaled - the size
  follows the camera, so a run's frames may differ when the phone turns: rendering scales every frame to one size) while the screen is `running` on the
  device that films (`withCamera()` - a pairing's Done button films nothing), camera live, `mayRecord()`, not practice,
  `participant.timelapse` on. A beat whose picture before is not done is skipped. 20 pictures = one chunk (~2.4 MB, one a
  minute); Finished / time up / camera gone = the rest as a shorter chunk. The run = the round clock's `startedAtMs`: a
  Reset (or another round) drops the frames not sent yet; switching off drops them too. The compete controller only
  builds it, calls `update()` in `effects()` and `close()` on disconnect, and passes `runStartedAtMs` to the presign.
- **Chunk format** (simple for ffmpeg): the JPEGs one after another in one object `online/<event>/<round>/<participant>/<mediaId>.mjpeg`,
  `application/octet-stream` - ffmpeg reads it as it is (`-f mjpeg -i chunk.mjpeg`, or all chunks of a run concatenated
  in `taken_ms` order). The frames' moments come as the burst's manifest `[{offset, length, captureMs}]` in the
  `media.uploaded` event (≤ 20 frames). `takenMs` = the first frame's moment.
- **Server**: media kind `timelapse_chunk` (`OnlineMediaKind::isTimelapse()`), `online_entry_media.run_started_at_ms`
  (chunks only). `RegisterOnlineMediaHandler` takes a chunk only with the switch on (else `timelapse_off` 409), in a
  camera round (`required`), for the run on the round clock (`runStartedAtMs` = the clock's start, its `takenMs` within
  the run), until **30 minutes after the round's end** (`TIMELAPSE_AFTER_END_SECONDS`; else `timelapse_closed` 409) -
  also after the result is confirmed (evidence is refused then). A withdrawn media consent refuses it like any photo.
  Own limits (`OnlineEntryQuota`): ≤ 8 MiB a chunk, 600 chunks and 1 GiB per entry (a 3.5-hour round = 210 chunks,
  ~500 MB - twice with a Reset), 30 waiting uploads; the evidence's limits count no chunk and the chunks' count no
  evidence. The review's media list leaves chunks out (`GetOnlineReviewData`).
- **Seam for pull request 2**: `SELECT … FROM online_entry_media WHERE online_entry_id = :entry AND kind =
  'timelapse_chunk' AND run_started_at_ms = :run AND verified_bytes IS NOT NULL ORDER BY taken_ms` - verified like any
  medium (`VerifyOnlineMedia`), each with its manifest.
- **Phone outbox** (`media_outbox.js`): chunks are a third lane (`priority: timelapse`). Uploaded after all evidence,
  the oldest first; a critical item (start, button, burst, end…) stored while a chunk uploads aborts that upload (the
  chunk goes again later on the same URL, nothing counted) - a periodic photo waits for it, else a 2.4 MB chunk on a
  32 KB/s uplink (75 s) would be aborted every 30 s and never get through. A chunk's own trouble (a busy server, a store
  error, no answer) pauses only the chunks (`timelapseRetryAt`); its fresh URL names the upload it replaces
  (`previousFailure`), whose row is marked abandoned - an abandoned chunk counts toward neither the 600 chunks nor the
  1 GiB (`GetOnlineEntryUsage`), so a bad uplink never ends a time-lapse by its cap; retries have a cap of their own,
  200 per entry (`MAX_TIMELAPSE_RETRIES_PER_ENTRY`, their objects may have arrived) - and the server never tells the circuit breaker of a chunk's failure. A presign with no
  network at all is still the whole outbox's offline pause. Refused chunks are counted apart (`status().timelapse`), never in the
  uploads row's refusals; `pendingCount()` / `hasUnsent()` count no chunk (no "still sending" for a time-lapse). Space:
  chunks have their own budget (60 MB) and are given up first, the oldest first, whenever anything needs room - before a
  single periodic photo is thinned; a chunk never thins evidence (no room = the chunk itself is dropped); a chunk the
  device will not store is dropped, never held in memory; waiting chunks leave the device after 12 hours. **Switched off
  or consent withdrawn** (any state with `participant.timelapse` false): `MediaOutbox::dropTimelapse()`, called from the
  compete controller with that state, drops every chunk at once - waiting, presigned, uploading (aborted), and those an
  earlier page stored - and a late presign answer is never stored or uploaded.
- **Retention**: `PruneOnlineMediaHandler::TIMELAPSE_RETENTION_DAYS` = 7 (the daily prune, `PrunedOnlineMedia::$timelapse`).
  Withdrawal deletes them with the rest (no kind filter). Account deletion: an emptied self-added entry loses all its
  media as before; an entry that stays loses its time-lapse chunks (`DeletePlayerHandler`, time-lapse only) and its
  switch (`ParticipantLinksOfDeletedAccount`).
- Tests: `RegisterOnlineTimelapseChunkTest`, `ApiTimelapseControllerTest`, `PruneOnlineMediaHandlerTest`,
  `DeleteOnlineMediaOfParticipantHandlerTest`, `DeletePlayerHandlerTest`, the `timelapse:` scenarios of
  `tests/online-outbox-harness.mjs` (cadence, chunking, Reset boundary, preemption, lane pause, give-up order).

### As built: G, pull request 2 (branch `venue-timelapse-render`, 2026-12-18)

Rendering, the worker, "Your time-lapse is ready" and watching. Still behind `ONLINE_TIMELAPSE` (off): while off no video
is planned, rendered, listed or served (`OnlineTimelapseSettings`; the watch pages 404, the compete API `timelapse_off`).

**Measured first** (`myspeedpuzzling:online-timelapse:benchmark --minutes=N`, synthetic pictures only - 1280 × 720, a few
hundred dots on a dark mat, ~133 KB each like a phone's JPEG 0.7 - through the same `OnlineTimelapseRenderer::composeAndRun()`
as a real video: clock, final time, caption, two logos). 2026-12-18, Mac (Apple silicon) Docker VM, container capped at
2 CPUs / 2 GB, `nice 19`, the machine otherwise busy (load ~4.5); Debian's ffmpeg 5.1.9, libx264 `veryfast` CRF 26, 2 threads:

| Round | Pictures | Video | Render (wall) | ffmpeg CPU | Peak memory | MP4 |
|---|---|---|---|---|---|---|
| 30 min | 600 | 23 s | 5.0 s | 9.6 s | 182 MB | 10.0 MB |
| 60 min | 1,200 | 43 s | 9.6 s | 19.0 s | 188 MB | 20.1 MB |
| 120 min | 2,400 | 83 s | 20.2 s | 37.6 s | 227 MB | 39.9 MB |

Not in it: fetching the chunks from R2 and storing the MP4 (2 hours = ~320 MB down, ~40 MB up) and the scratch disk
(chunks + frames + MP4 ≈ 700 MB for 2 hours, freed after every video). So one worker with 2 CPUs makes about 175 two-hour
videos an hour of pure rendering, perhaps 120-130 with the transfers (not measured - first real R2 run). **150 people
finishing a two-hour round within minutes: the last video is ready ~50-75 minutes later on one worker**, half that on two
(each worker takes one video at a time; the panel keeps asking for 90 minutes). Lily's CPUs are another make - measure the
first real round (`online_timelapse_video.claimed_at` → `finished_at`).

- **Worker**: `RenderOnlineTimelapse` is routed to the transport **`timelapse`** (`queue_name=timelapse`, `max_retries` 0,
  `redeliver_timeout=3900` - after the claim went stale, so a redelivered message takes it again), never `async`. Its consumer:
  `php bin/console messenger:consume timelapse --time-limit=3600 --memory-limit=512M` in a container of its own
  (lily.srv, not this repository): 2 CPUs, **memory limit 1 GB** (`mem_limit: 1g`; ffmpeg ~230 MB measured + PHP, no
  single ffmpeg allocation above 256 MB - `-max_alloc`), ~3 GB free in `/tmp` (chunks ≤ 1 GB + frames ≤ 600 MB + MP4),
  `ONLINE_TIMELAPSE_THREADS=2`, a stop grace period above the render's 15-minute timeout. ffmpeg comes with the app image
  (`Dockerfile`: Debian's `ffmpeg`, `--no-install-recommends`, the build checks libx264 + the `ass` filter; **+~300 MB
  uncompressed**, 1.76 → 2.18 GB). `ONLINE_TIMELAPSE_FFMPEG` = the binary (`ffmpeg`).
- **One video per entry and run**: `online_timelapse_video` (unique `online_entry_id` + `run_started_at_ms`; status
  `rendering` / `ready` / `failed`, attempts, failure, `media_id` → the MP4's `online_entry_media` row of the new kind
  **`timelapse_video`** in the own bucket, `online/<event>/<round>/<participant>/<videoId>-<claimToken>.mp4`, `shared_at`). The handler
  is `HandledOutsideTransaction`: `ClaimOnlineTimelapseRender` (row lock: new, or a failed one with attempts left, or a
  claim older than 60 min = a dead worker) → download the run's verified chunks (`GetOnlineTimelapseRun::chunks()`, the
  seam of PR 1) → `OnlineTimelapseComposer` (frames in capture order; broken, earlier or out-of-order pictures left out;
  portrait when most pictures are; scaled + padded to 1280 × 720 / 720 × 1280; the round clock bottom left on every
  picture, then 3 s with the final time big in the middle and `event · round` below; our logo top left, the event's - or
  its series' - top right, our logo alone when it is missing, an SVG, above 2 MB or above 4096 px a side) → ffmpeg (`OnlineTimelapseFfmpeg`, 15-min
  timeout, reads only files of its work directory) → upload → `RecordOnlineTimelapseRendered` (row lock again). **Made
  once**: a second ask finds the row ready or being made. **A failure is recorded** (`RecordOnlineTimelapseRenderFailed`,
  a warning log), tried once more by a later trigger, then never (`MAX_ATTEMPTS` 2) - no retry loop; `too_large` is never
  tried again (the same chunks fail the same way).
- **Two attempts at once** (review of #1042): every claim writes a random `claim_token` on the row. The attempt's work
  directory (`/tmp/msp-timelapse-<videoId>-<token>`) and its object key carry it, and `RecordOnlineTimelapseRendered` /
  `…Failed` accept only the token the row holds now. So an attempt that went stale while still alive (its claim taken
  again by a redelivery) neither has its directory wiped nor overwrites the new attempt's video: its record answers
  false and its upload is deleted. Stale = `STALE_AFTER_SECONDS` 3600 = twice an attempt's worst case
  (`OnlineTimelapseRenderer::WORST_CASE_SECONDS`: downloads within a 600 s budget, checked after every chunk, else
  `timeout` + ffmpeg's 900 s timeout + 300 s for the upload - not enforced, the store client's timeouts). A killed
  attempt's directory is never visited again, so every render first removes `msp-timelapse-*` directories untouched for
  longer than `STALE_AFTER_SECONDS` (by age, never by a video's id). **A stuck row** (it may wait up to a day) (`rendering` past it, the message gone with
  its worker): the daily prune (`myspeedpuzzling:prune-online-media`) asks for it once more while attempts are left (the
  claim counts it), else marks it `failed` / `stuck` - no video says "being made" for ever.
- **Limits of a hostile chunk** (review of #1042; the bytes and the manifest come from a phone): the manifest's slices
  must follow one another - an overlapping or backwards slice, a frame above 15 MB or a manifest past the upload's signed
  size (`declaredBytes` - the presigned PUT signs it) refuses the `media.uploaded` report (`invalid_fields`), and the
  composer skips any slice outside the downloaded file, so a chunk's bytes are read once at most (300 entries on one
  8 MB picture would have written 2.4 GB). A picture is at most 1920 px a side and 2.1 Mpx, and all pictures of a run
  share one size - the one most of them have, found in a first pass (either way round - a phone turned mid-run keeps
  its pictures; the phone takes at most 1280 × 720 but never more than its stream, so another device may give another
  size, and an odd first picture never decides). A picture that breaks a rule is left out (one info log per video with
  the counts), never failing the video. `frames.mjpeg` holds at most 600 MB (a 2-hour run is ~290 MB): beyond it the
  video fails as `too_large` - **below the entry's 1 GB chunk quota, so a run of about 3.5 hours or more ends
  `too_large` for good (question for Jan)**. ffmpeg gets `-max_alloc` 256 MB, so a JPEG header claiming 65,535 px a
  side is refused instead of taking the worker's memory; 128 MB refused the largest allowed event logo (4096 × 4096,
  16-bit RGBA = 128 MB decoded, measured on Debian's ffmpeg 5.1 - `OnlineTimelapseFfmpegSmokeTest` pins it).
- **When**: whichever comes first - **3 minutes after Done** (a `finish.button` or `timeup.pieces` of the run on the clock:
  `PlanOnlineTimelapseRender` delayed `AFTER_DONE_MS`), **the last chunk** (a verified chunk shorter than 20 pictures =
  the phone's last; asked after Done's undo window, `OnlineAutoConfirmTiming::DELAY_MS`), or **3 minutes after the
  round's end** for everybody without a video (`OnlineRoundEndSafetyNet` → `PlanOnlineTimelapsesOfRound`). The planner
  asks for a render only when the entry consents, the run is still the clock's (a Reset = another run), there is a
  verified picture, the person is done (the last tap is a Done, not "Keep puzzling") or the round is over, and - for the
  last-chunk trigger - no chunk is still on its way. **A chunk that arrives after its run's video was made is not in it**:
  the video is not made again (the chunk stays 7 days and goes with the prune). "Keep puzzling" after a video was made
  keeps that video (question for Jan).
- **"Your time-lapse is ready"** (also of an earlier round once the page is at the next one: README §5.4 "After a round"): on the compete page by the panel `assets/online/timelapse_video_panel.js` (seam of
  venue-parts.md §0; screens finished / time-up / after; asks `GET /api/compete/{token}/timelapse/video` at once, every
  20 s while it is made, for 90 minutes at most; the video plays there, Download, the share switch) - the personal link
  is the owner, so a guest watches and downloads there too. **Signed-in players** whose link is proven
  (`isProvenToBeThePlayers()`) also get the bell (`NotificationType::OnlineTimelapseReady`, targets the round, opens
  `online_timelapse_of_round` = their newest video of the round) and its push (category Events, the usual
  `NotificationCreated` path). Guests get the page only. A pair's / team's video is the captain row's (whose phone filmed).
- **Watching** (`OnlineTimelapseViewer`, `GetOnlineTimelapseVideos`): links presigned for 15 minutes per answer, every page
  and answer carrying one `private, no-store`, `noindex`, `Referrer-Policy: same-origin`. The owner (the proven link's
  player on the site, the link holder on the compete page) watches at `/en/time-lapse/{videoId}` (cs
  `/casosberne-video/{videoId}`), downloads (a link answered as an attachment named after event + round) and switches
  **"Others can watch it" - off by default** (`ShareOnlineTimelapseVideo`, `shared_at`; the doc did not say - question for
  Jan). Anybody else watches only while: it is shared, the video exists (30 days), the round's results are published, the
  event is public (`IsCompetitionPubliclyVisible` - drafts never), the owner is not private to them
  (`PrivateProfileAccess`), neither blocked the other (`HiddenPlayers` + the owner's blocks of the viewer). Never a
  download for them. Note: a watch link is a link to the file - whoever holds it in its 15 minutes can save the file; the
  Download button is the owner's convenience, not a lock. **The round's results page** lists the shared videos under
  the results (`round_results/_timelapse_videos.html.twig`, one `include` at the end of the results block for part H to
  move; no byte and no statement while off or empty).
- **Retention and deletion**: videos 30 days (`PruneOnlineMediaHandler::TIMELAPSE_VIDEO_RETENTION_DAYS`, the object and
  its row; video rows without a file are removed with it). A withdrawal, "Make my time-lapse" off and an account deletion
  that keeps the entry delete the time-lapse **pictures and videos** of the participant (`ForgetOnlineTimelapseVideos`
  first, then the media; switch off deletes the videos of earlier rounds too - question for Jan). A withdrawal during a
  render keeps nothing: the record re-reads the video under a lock and deletes the uploaded MP4 when its row is gone.
  Videos are out of the review, the evidence's limits and the evidence API (`media_kind_unknown`).
- Two fixes of PR 1: `.compete-timelapse` keeps its margin at 390 px; a refused chunk presign (`timelapse_off`,
  `timelapse_closed`, `media_consent_withdrawn`) makes the phone ask for the state at once (`media_outbox.js`).
- Tests: `OnlineTimelapseRenderTest` (made once, failure, stale claim, a stale attempt finishing after a re-claim, a stuck
  row through the prune, `too_large` final, withdrawal mid-render, triggers, retention), `OnlineTimelapseComposerTest`
  (overlapping / out-of-range / huge slices, picture size, an odd first picture, the 600 MB cap, `-max_alloc`),
  `OnlineTimelapseRendererTest` (the event logo's caps, abandoned work directories swept), the smoke test's largest
  allowed logo, `OnlineEventInputTest` + `RegisterOnlineTimelapseChunkTest` (a manifest refused where it arrives), `OnlineTimelapseFfmpegSmokeTest` (the real encode where ffmpeg exists - skipped on CI's
  image), `OnlineTimelapseWatchTest`, `ApiTimelapseControllerTest`, `S3QueryPresignerTest` (the download parameter signed
  as async-aws signs it), the time-lapse cases of `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`,
  `tests/online-timelapse-video-harness.mjs`, the `timelapse:` scenarios of `tests/online-outbox-harness.mjs`.

## 6. Files on R2

`OnlineMediaStores` takes its primary store from `ONLINE_MEDIA_PRIMARY_*` (endpoint, region, bucket, keys, path style),
and from `S3_*` while those are empty. Rows know their store as "primary", so a change of bucket must not orphan old
rows: **production has no online media yet; check that again right before the switch.** The bucket needs CORS for `PUT`
from our two hosts; presigned addresses work only on the account's R2 host. A bucket per environment, created with the
**`eu` jurisdiction** (Jan, 2026-12-17): Cloudflare guarantees the files are stored and processed in the EU, and it can
not be changed after the bucket is created. Its endpoint is `https://<account>.eu.r2.cloudflarestorage.com` (also in the
CSP). Upload times from Canada are not measured yet - part of the test in §2.5. **To test with a real key:** a `PUT` signed for type and length.

### As built: §6 (branch `venue-timelapse-capture`, 2026-12-18)

- **Env vars** (all empty in `.env` = everything as before): `ONLINE_MEDIA_PRIMARY_ENDPOINT`
  (`https://<account>.eu.r2.cloudflarestorage.com`), `ONLINE_MEDIA_PRIMARY_REGION` (empty = `auto`, what R2 signs
  for), `ONLINE_MEDIA_PRIMARY_BUCKET`, `ONLINE_MEDIA_PRIMARY_ACCESS_KEY`, `ONLINE_MEDIA_PRIMARY_SECRET_KEY`,
  `ONLINE_MEDIA_PRIMARY_PATH_STYLE` (default `1`). **Set only in part** (an endpoint without its bucket or keys, or a
  bucket / key without the endpoint) = no own bucket: logged as `critical` once when `OnlineMediaStores` is built (once
  per worker process, the app's channel - Sentry), the evidence goes on to the site's bucket as before (evidence never
  fails for this store) and the time-lapse counts as off (`OnlineTimelapseSettings` needs `hasDedicated()`).
- **Rows know their store - not as "primary"**: the own bucket is a store of its own, `OnlineMediaStore::Dedicated`
  (`dedicated`), next to `primary` (the site's `S3_*` bucket, which every older row and the site's own files - copy
  photos, imports, reference images - use) and `secondary`. New uploads go to `uploadStore()` = `dedicated` while
  configured, else `primary`; the circuit breaker watches that store and fails over to `secondary` as before. A
  time-lapse chunk goes only to `dedicated` - never the site's bucket nor the second store. Switching the bucket on
  orphans nothing: every row resolves to the store it was written to. This differs from the plan above on purpose:
  re-pointing `primary` would have moved the site's own files and every older row to R2.
- **The own bucket's configuration must stay while rows of it exist.** Emptied or broken, its rows are skipped - kept,
  never deleted blindly - by the prune, the abandoned check and the withdrawal / account deletion, and each run logs an
  **error** with the count per store (Sentry): 7-day retention, withdrawals and account deletions cannot finish, and a
  withdrawal's answer says `complete: false` (`DeletedParticipantOnlineMedia::isComplete()`, internal API). Turning
  the bucket off = `ONLINE_TIMELAPSE=0` and new evidence to the site's bucket at once, but the variables stay until the
  last `dedicated` row is pruned (7 days for chunks, up to 12 months for evidence).
- Presigned PUTs sign `content-type;content-length;host` (unchanged `S3QueryPresigner`), the own bucket's for its R2
  host with its key and region (`S3OnlineMediaStorageTest`). The server reaches R2 by the same endpoint (it is public);
  `serverHosts()` adds it for the CV worker's allowlist (`ONLINE_CV_ALLOWED_HOSTS` needs the R2 host when CV runs).
- **CSP**: the app sends no CSP with `connect-src` (only `frame-ancestors` on the embeds and native auth), so there is
  nothing to add here. An edge CSP, if one comes, needs `connect-src https://<account>.eu.r2.cloudflarestorage.com`.
- The bucket's CORS: `myspeedpuzzling:online-media:cors --store=dedicated --apply` (PUT from our hosts), as for the others.

## 7. Privacy

**The policy says what is live, no more.** With `LEGAL_TEXTS_V2=1` (production and the sandbox) a merged text is published at
once. Texts: privacy policy `content_v2` sections 13, 14, 15, 16, 19, 22 and 23, `data_deletion.content`, the compete page's
consent card (`compete.page.consent_*`, `templates/compete/_consent_text.html.twig`), the note
`compete.checklist.camera_seen` and the help of the time-lapse's switch (`online_timelapse.switch.help`).

### Rules the code keeps

- Retention, one table for code and text: time-lapse pictures 7 days and videos 30 days (of a solve in advance both counted
  from the end of the **round**), messages + the moderation log + the lounge's camera record 30 days, small photos 30 days,
  finish photos 12 months (of a solve in advance from the end of the round), slides 30 days after the event, unofficial
  results the organisers did not accept 90 days after the time for sending them in (accepted ones stay with the event
  like official results; their photo, note and browser key go after the same 90 days - Jan, 2026-12-20). Change the number
  in the code and in six languages together.
- Every surface with names keeps the rules of `.claude/rules/queries.md`; cards, chat, live results and the lounge are in
  `BlocklistCanaryTest` and `PrivateProfileCanaryTest`.
- Cloudflare gets a random number for a person, never a name (§2.7); names, flags and pictures come from our `people` read.
- Chat and reports live in our database, not at the provider.
- Deleting an account deletes the player's messages, their reports, the unofficial results they sent and the time-lapses at
  once (`DeletePlayerHandler`); evidence photos keep their periods.
- Withdrawal of a media consent: [media-consent-withdrawal.md](media-consent-withdrawal.md).
- Check-in rows keep the typed names (one's own, a partner's, whom somebody replaces) as long as the event; deleting the
  account blanks them. The texts say so.

### Passages that follow a switch

Parts of the two legal texts are true only where something is on. They stand between markers in the translation, which may
lie inside each other, and the Twig filter `legal_text_parts` (`LegalTextTwigExtension`, `LegalTextParts`) keeps or removes
them:

| Marker | Shown when | Says |
|---|---|---|
| `[[timelapse]]…[[/timelapse]]` | `OnlineTimelapseSettings::isOn()` (`ONLINE_TIMELAPSE` and the own bucket) | time-lapses, solving in advance (`AdvanceSolving::isRecordingPossible()`), their periods and consent |
| `[[cloudflare_storage]]…[[/cloudflare_storage]]` | `OnlineMediaStores::isDedicatedInCloudflareEu()` (`ONLINE_MEDIA_PRIMARY_*`, the endpoint's host ends in `.eu.r2.cloudflarestorage.com`) | photos of online rounds are stored at Cloudflare (R2), in the EU |

**Switching one of them on changes the policy**: move `PrivacyPolicyController::UPDATED_ON` (the only place of the "Last
updated" day) in the same change. `LegalTextPartsTest` compares the markers of every language with English and checks that
nothing of it is said while it is off. The own bucket must have the `eu` jurisdiction (§6): the policy names no other storage
than the hosting provider's and this one. Slides are
in the site's own bucket, not at Cloudflare.

**A part stays visible until its data is gone.** The switches say what may be collected from now on; the marked passages also
promise what happens to what was collected. Turning one off therefore must not take its passage away while anything of it is
left: time-lapse pictures and videos (up to 30 days after the round), pictures of a solve in advance (12 months after the
round), names typed at the private address and notes (12 months; until the account is deleted), photos in the Cloudflare
bucket (12 months). So before anybody turns `ONLINE_TIMELAPSE` off or empties `ONLINE_MEDIA_PRIMARY_*` on a server that has
used it:

1. count what is left: `online_entry_media` of the kinds `timelapse_chunk` / `timelapse_video`, with an `advance_run_id`, or
   with `store = 'dedicated'`; `online_timelapse_video`; `online_advance_request`; `online_advance_run`;
2. anything left = the passage stays: first make `LegalTextTwigExtension` count the part as on although the switch is off
   (nothing does that today), release it, then turn the switch off. The bucket's variables stay set until it is empty anyway
   (the prunes need them);
3. nothing left = turn it off, and move `UPDATED_ON`.

While nothing can be recorded, nothing new of it is collected: the private address for solving in advance answers 404, no host
is shown it, and `AskToSolveInAdvanceHandler` refuses (`AdvanceSolving::isRecordingPossible()`, `addressTokenOf()`).

**What the texts say about people taken out of an event:** a `LiveVideoBan` "for the rest of the event" has no end (`until`
null) and **no cron deletes it**. It goes with the event, with the account of the person (foreign key), or with their row in
the event; a guest's stays as long as the event.

### Go-live list of the texts

State of 2026-12-20, the day the texts go live; the server's part is the orchestrator's.

- [x] "Last updated" = 20 December 2026 (`UPDATED_ON`).
- [x] RealtimeKit is the only live video (LiveKit removed, #1099); no text names a video server of ours.
- [x] No name and no personal link goes to Cloudflare: the numbers (#1014), a real call's requests, headers and WebSocket
      records read in the walk of #1099. Names of devices: `OnlineRealtimeKitSdkScriptTest` (code, no walk looked for them).
- [x] Nothing records in the code: `record_on_start: false` (`RealtimeKitApi::createMeeting()`), no recording right in
      `LiveVideoRoles`. Production's RealtimeKit app exists: no recordings, no webhooks.
- [x] Deleting an account deletes the player's messages, the photos of entries they added themselves without official
      results, and everything of a solve in advance but an official result (`DeletePlayerHandler`).
- [x] Live and in the texts: check-in page (#1002), result and photo on the profile, messages, microphone test, live
      results, lounge (#1053), studio and slides (#1069), giveaways and unofficial results, no Google Analytics on private
      addresses (#1098).
- [x] Not built, not in the texts: tables in the lounge, "Ask to the stage".
- [x] Cloudflare's data processing agreement: part of its Self-Serve Subscription Agreement (section 6.1, "incorporated by
      reference").
- [x] Crons run daily on production and the sandbox: `prune-live-video-people`, `prune-online-messages`,
      `prune-unofficial-results`, `prune-online-media` and, since 2026-12-20, `prune-online-slides`.
- [x] Production: `REALTIMEKIT_*` for the web, the cron and the messenger containers, `myspeedpuzzling:live-video:roles` run once
      ([live-video-operations.md](live-video-operations.md)) - done 2026-12-20, the API checked from the container.
- [ ] Production: a try with real cameras on two devices (live-video-operations.md §4 step 5).
- [ ] Accepted unofficial results kept like official ones (2026-12-20): the privacy table changes, so `UPDATED_ON` moves
      to the day that change goes live (set in the pull request to 24 December 2026 - put the real day on merge).
- [ ] Later, with the time-lapse on production: the own bucket with the `eu` jurisdiction, then `ONLINE_TIMELAPSE=1`, and
      `UPDATED_ON` moved.

## 8. Results and links

- A venue round defaults to **automatic confirmation**, also with the camera (camera rounds default to `review` today):
  results are there when the round ends, and stay correctable. The organiser can choose review.
- Live results show a time at once, marked as not final until its undo has passed or a person confirmed it.
- `/play/{slug}/results` = one lasting link to the organisation's latest results, for their website.

## 9. Order of work

**[venue-parts.md §10](venue-parts.md) proposes another order for waves 2-4** (more and smaller branches, some of them
earlier) and says which dates of §1 are at risk. Where the two differ, that one is newer.

At most three branches at once. Each one is a pull request with its own tests; pages are invisible until an organiser
turns the venue on. Full test runs on CI.

**The current order with dates is in [venue-parts.md](venue-parts.md) §10**; this table says who owns what.

| Wave | Branch | Owns | Leaves alone |
|---|---|---|---|
| 1 | `venue-address` (A) | `/play/…`, `OnlineVenue`, check-in, attendance | everything under `assets/online`, the compete page |
| 1 | `venue-devices` (C) | `compete_controller.js`, `compete_flow.js`, `frame_buffer.js`, `/pair`, events and state handlers | video files |
| 1 | `venue-video` (V) | `src/Services/LiveVideo/`, `live_session.js`, `compete_video*.js`, `console_video.js`, studio, video key controllers | `compete_controller.js`: its few lines come after C is merged |
| 2 | `venue-privacy` (§7 texts) | policy, consent | |
| 2 | `venue-timelapse` (G + §6) | media kinds, outbox, worker | |
| 2 | `venue-round` (B + D + §8) | `compete_controller.js` | starts after C and V |
| 3 | `venue-lounge` (F), `venue-studio` (E), `venue-extras` (H + I) | | after V |
| 3 | `venue-teams-check-in` | check-in of a pair or team in one go: one person types the partners' names, as the join link does (today the typed-name check-in is solo only) | after A |
| 3 | `venue-ranking` (K) | an organisation's ranking as a second kind of league (`LeagueRules`), a minimum number of individual events in a period, every point explained, points worked out elsewhere can be imported | needs nothing of the other branches |
| 4 | `venue-recorded` (J) | a solve recorded in advance, checked by a host | after G |

**Agreed between the branches:** `OnlineEntry::$activeDeviceId` stays and means *the camera device*. A device of the entry
without that role asks for a video key as `screen` and may not publish the puzzle camera. V does not change this rule, C does
not change the key controllers. New texts go under a top-level key of the branch (`online_venue`, `online_devices`,
`live_video`). Merge order A, C, V.

**Every pull request:** 6 locales, the rule file, this document, web + iOS + Android considered
(`is_native_app()`), no second Back, migrations generated by `doctrine:migrations:diff` and only additive.

## 10. Open

- [ ] 300 connections, round and lounge (§2.5) - by the orchestrator, not a branch
- [x] Does a role's `max_video_streams` limit what `MANUAL` may load (pages of 16)? - no limit (§2.1)
- [x] May a page ask for the small layer? - yes, through the SDK's own request (§2.1 "Layers"); 16 tiles still to watch in §2.5
- [x] Does a voice really stop after `unsubscribe` (shown for cameras only)? - after 14 s; the page mutes it itself (§2.1)
- [ ] Real iPhone and Android: own camera track, heat, battery, lost pictures, the app in the background
- [ ] R2 upload with a real key
- [x] Seconds of rendering per time-lapse - 20 s for 2 hours on 2 CPUs (§5 "As built: G, pull request 2"); lily's CPUs at the first real round

## 11. Before it is called done

In this order; a part is not done while one of its points is open.

1. **Design first.** B, D, E, F, H, I, J, K and pairs at check-in: [venue-parts.md](venue-parts.md), its open questions in
   §11 there. A branch starts from its section and corrects it where the code says otherwise.
2. **Every requirement, done for real.** The organiser's list is walked line by line in the sandbox: as a host, as a
   guest, as a signed-in player, as a pair; on a computer and on a phone, with one device and with two. A line counts
   only when somebody did it there - "the code exists" is not enough.
3. **A real browser before every merge**, by a tester who did not write the branch: one and two devices, a device that
   dies, offline, 390 px and a computer. Green tests did not see that a dead camera phone went unnoticed (part C).
4. **UX and UI reviews by two separate reviewers** who did not build it. UX: can a first-time guest get from the address
   on the box to the start without help, can a host run the event alone, what happens when something fails. UI: look,
   spacing, words, small phones, long names, all 6 languages, iOS and Android conventions, accessibility. After each
   wave for its own pages, and once at the end for the whole way through.
5. **Fix what they found**, then walk the changed lines of step 2 again.
