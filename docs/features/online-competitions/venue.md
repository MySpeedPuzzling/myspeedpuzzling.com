# The online venue - technical plan

An organisation runs a whole online competition inside MySpeedPuzzling: one lasting address, check-in, cameras, a
studio, a lounge after the round, time-lapses. Web, iOS and Android; guests and players with an account. First real use:
end of February 2027, 150 puzzlers.

**Status:** plan, reviewed 2026-12-17. Part V is on main (behind `LIVE_VIDEO_PROVIDER`), C (two devices) is built - §4 "As built" -, A is in review, the rest is not built. What exists already: [README.md](README.md), [STATUS.md](STATUS.md).

**Decisions (Jan, 2026-12-17)** - they replace the rule "open source and self-hosted only" for live video and for the
venue's files:

- Live video = **Cloudflare RealtimeKit**, one provider. LiveKit goes once §2.5 says yes.
- Photos and videos of online rounds = **Cloudflare R2**. The site's other photos stay where they are.
- One person may use **one or two devices**. Guests need no account.

**Product decisions (Jan, 2026-12-17):**

- A result goes to the player's profile by itself when they joined with their MSP account, **right after Done**. While the
  organiser keeps the puzzle secret (the round puzzle's own setting), the result stays hidden and comes out at the reveal.
  Each person has a switch on the get-ready page, on by default ([venue-parts.md](venue-parts.md) §1).
- A round publishes its results by itself at the end; a host's click stays possible (venue-parts.md §2).
- A Done becomes the official result after its undo, also in camera rounds. Organisers can still correct it or choose review.
- A guest who types the name of a participant linked to an account is let in by the host (§3).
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
| V | Live video on RealtimeKit | `assets/online/livekit_session.js`, `src/Services/LiveKit/` | 15 January |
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
| May a page ask for the small layer of one camera? | **No public option, and not settled.** The SDK has a hint: `participant.registerVideoElement(video)` asks for the small layer when the element is more than 1.2 times smaller than the received picture and for the larger one below 0.8. But on our (overloaded) computer the server switched between the layers every 10-20 s by itself, **with or without** the hint and whatever the element's size - its own bandwidth guess. Every new subscription also starts on the top layer. To measure in §2.5 from rented servers. Meanwhile our pages publish two layers (`overrides.simulcastConfig.encodings`: 320 × 180 and the full picture, at most 1.5 Mbit/s) and give the hint through a hidden element sized to the wanted layer (a visible tile of another size makes the hint flip back and forth) |
| Does a voice stop after `unsubscribe([peer], ['audio', 'screenshareAudio'])`? | **Yes, but 14 s later**: the sound kept arriving and playing for 14 s, then the track ended and `audioEnabled` went false. Cameras: 10 s. So the page silences a voice itself at once (element muted), the unsubscribe only saves the data |
| Does the key refresh take `expires_on`? | **Yes**: `POST …/participants/{id}/token {expires_on}` gave a key ending exactly then; without it 100 days. Creating the participant takes `token: {expires_on}` too. An expired key is refused at join (`ERR0004`, "expired"). **A connected page stays in after its key expires, but cannot reconnect** - so the key covers the whole round, and the page asks for a new key when a reconnect fails |
| Do peer ids change on reconnect? | **Yes, always**: a reload, and also a lost and regained connection of the same page (new peer id, `peerIdBeforeReconnect` empty). After a reload the old peer stays listed for about 10 s beside the new one, same `customParticipantId`. Subscriptions follow `customParticipantId` and are made again on `participantJoined`; on a short connection loss the SDK kept the subscription by itself |
| Does the page know who films or speaks without subscribing? | **Yes**, `participant.producers` (`kind`, `screenShare`, `pause`) is filled for every peer; a muted microphone or a stopped camera shows `pause: true`. The documented `videoEnabled` / `audioEnabled` stay false until subscribed |
| Is a hidden viewer hidden? | Yes: puzzlers and hosts do not see a `hidden_participant` peer at all; it sees everybody. Its `enableVideo()` did nothing (role without camera) |
| Microphone on and off (push to talk) | `enableAudio(clone)` 130 ms the first time, then 1-2 ms; `disableAudio()` with our own track keeps our microphone live |
| Another camera while publishing | `enableVideo(newClone)` while one is on is ignored; `disableVideo()` + `enableVideo(newClone)` takes 2 ms, the watcher keeps the subscription |
| Screen share of our own picture | `enableScreenShare()` calls `navigator.mediaDevices.getDisplayMedia`; handing it our own track worked |
| Delete the participant while connected | The page is out at once (`roomLeft` `kicked`), its key refused afterwards (404). A REST kick of a participant that is not connected does nothing |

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
- `LiveVideoKeys` - one participant per person and room, one key per device. `custom_participant_id` = `p:{participant id}`
  for puzzlers and `h:{random id kept in live_video_host}` for hosts - never a player's id (today's `m:{playerId}` goes); `expires_on` always set (end of the round + 3 h, at most 12 h).
- `live_video_ban` - event, participant or player, by whom, until when; checked before any key is made. A ban deletes the
  provider's participant in every room of the event.
- `live_video_voice` - the people who may be heard now, per room.
- Roles (presets) are made by a console command from one PHP definition: `puzzler`, `host`, `viewer` (hidden).
- Settings: `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID`, `REALTIMEKIT_API_TOKEN`. Empty = video is not available, as
  with `LIVEKIT_*` today. Production and sandbox have an app each.
- No webhooks: presence comes from our heartbeats. What `LiveKitWebhookController` does today moves with it:
  `RecordStudioGuestPresence` is dispatched from the guest's heartbeat, an uninvited person is simply not on the voice list.

### 2.4 Browser

`assets/online/live_session.js` keeps the interface of `livekit_session.js` (`joinRoom`, `onParticipants`,
`onConnectionState`, `attach`, `publish`, `unpublish`, `replaceTrack`, `leave`), so `compete_video_runtime.js`,
`console_video.js` and the studio change little. Different inside:

- starts in `MANUAL` mode, publishes a clone, and stops the clone itself;
- `setSubscribers()` goes: the provider cannot enforce it;
- `onData()` from the server (studio invitations) moves to Mercure, which the pages listen to already;
- the SDK (about 1 MB before compression) stays a chunk of its own, loaded when a room is joined.

During the change the server's answer names the provider (`provider: "livekit" | "realtimekit"`) and the page loads that
adapter. LiveKit's code goes in one pull request after §2.5.

### 2.5 Yes or no, by 8 January

Connections come from rented servers, not from a developer's computer. Both runs stay under the 10,000 free minutes of one
month (December) together; read the used minutes from the provider's report.

1. **Round**, 15 minutes: 150 puzzle cameras, 150 second devices, 5 hosts each watching pages of 16.
2. **Lounge**, 10 minutes: 150 people watching 16 cameras each, 12 voices, people coming and going.

Also watch which layer a page of 16 small tiles really receives (§2.1: not settled) and the burst when a page turns (every new subscription starts on the top layer).

**Yes** when everybody joins within 60 s, 99 % stay connected, a page of 16 cameras fills within 5 s, 20 people can drop
and rejoin, and the server's list of people stays right. Otherwise: the cameras move to Cloudflare's Realtime SFU, which has
no rooms and no published limit of tracks, and the voices stay here. Before both runs: one real iPhone publishing its
camera in the app for 30 minutes.

### 2.6 As built: branch `venue-video` (2026-12-17)

**Switch.** `LIVE_VIDEO_PROVIDER` = `livekit` (default) or `realtimekit` (`LiveVideoSettings`); video is available when the
chosen provider's settings are complete (`REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID`, `REALTIMEKIT_API_TOKEN`). Every
place that asked `LiveKitSettings::isAvailable()` asks `LiveVideoSettings` now (LiveKit's webhook excepted). Every key
answer names its `provider` (LiveKit's too: `{provider, url, token, identity, room}`; RealtimeKit's
`{provider, token, identity, room, voices}`). The pages import `assets/online/live_session.js` only; it loads
`livekit_session.js` or `realtimekit_session.js` (a chunk of its own, the SDK another, `@cloudflare/realtimekit` 2.2.0
pinned, Apache-2.0 with MIT / BSD dependencies; about 930 kB unminified ESM, 168 kB gzipped as UMD).

**Server** (`src/Services/LiveVideo/`):
- `RealtimeKitApi` (3 s timeout; meetings, participants, keys with a required expiry, delete, live count, presets),
  `LiveVideoRooms` (meeting on first need under a lock, `live_video_room`), `RealtimeKitKeys` (one participant per
  person and room under a lock, `live_video_member`; a second participant made in a race is deleted at once; keys
  expire at the round's end + 3 h, at least 30 min and at most 12 h from now; a host's id under a lock too),
  `LiveVideoKeys` (the provider-neutral
  entry of the three key controllers; the ban check for both providers), `LiveVideoVoices`, `LiveVideoNames`.
- Ids in a room: `p:{participantId}` for **every** device of a participant (the camera device and a second screen are
  one participant - the page tells the camera by what is published), `h:{random}` for hosts (`live_video_host`, one per
  player and event), `s:{random}` for hidden viewers. Names: the participant's name, `Hidden Puzzler` for a private
  player, `Host` for a private host; no pictures; meeting titles carry ids only.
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
  participants may still be in a room, the same request tries again.
- **Names:** `live_video_member.name_hash` remembers the name RealtimeKit has; another one now (a profile turned
  private) is sent (`PATCH` participant) before the next key - no rename, no key. Measured: an open connection shows the
  old name until that person joins again, then everybody sees the new one.
- **Blocked people:** a participant's key lists `hidden` (only when there is somebody, both providers;
  `GetLiveVideoHiddenIdentities`): the people their player blocked, with the rest of their pair or team (one camera
  shows both; pairs and teams of the round the key is for), never the viewer's own line-up. The page neither lists nor
  loads them. With RealtimeKit a blocked host keeps their voice (the round's instructions) without a name or a camera;
  with LiveKit a host stays as they are - their identity there is the player's id, and a block an admin made must not
  hand it out. One direction, hosts see everybody, the blocked one is told
  nothing. Like the camera switch it is a matter of our page: the provider would hand out any camera.
- Our account and app ids are in every URL: `realtimekit.http_client` has no Sentry span and no request log, and a
  failure's message is cleaned of them and never chains the HTTP client's exception.

**Browser** (`realtimekit_session.js`, harness `tests/online-realtimekit-harness.mjs`; checked once against the real
service in two headless browsers: join, camera published as a clone, a host subscribing in MANUAL mode and getting
frames, a voice allowed then muted at once, the camera following a reload to the new peer within about 4 s, leave):
- entries per person with LiveKit-shaped publications (`setSubscribed`, `setVideoDimensions`, `isMuted`, `track`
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
  (`roomOptions.webAudioMix`, as LiveKit's adapter takes it): iOS ignores an element's volume. The element stays
  attached and muted. Measured: 0.71 at full, 0.14 at volume 0.2, 0 when muted or taken off the list;
- the puzzle camera goes out in two layers (320 × 180 and full); the layer hint is a hidden element of the asked size;
- `roomLeft: disconnected` = `reconnecting`, given up after 20 s (the page asks for a new key); deleted = LiveKit's
  `PARTICIPANT_REMOVED`; there is no `DUPLICATE_IDENTITY` (two tabs of one moderator both stay); `setSubscribers()` and
  `onData()` do nothing.

**Not done here / known gaps:**
- the console, studio and watch pages walked in a browser against RealtimeKit (their harnesses run with LiveKit fakes;
  the adapter has the same interface and its own harness); push of the voices list; a ban button; real phones; §2.5;
- a guest who leaves the studio by themselves is not recorded as off air (no webhook; the invitation stays `joined`
  until the host's "Thank you") - the heartbeat could carry it, but it must stay Postgres-free;
- the studio's audience count is 0 with RealtimeKit (hidden viewers are not visible to the page);
- every watch-page key makes a participant of its own in the studio meeting, never deleted (they expire);
- a ban takes out the banned participant row's participant; another participant row of the same player in the event is
  refused new keys (the ban names the player) but not taken out of a room it is in;
- a name changed or a person blocked while connected counts from the next key (a reload, a rejoin); the public watch page
  has no viewer, so nobody is hidden there - like the round's public results;
- `@cloudflare/realtimekit` bundles `@cloudflare/realtimekit-callstats` (licence field `null`) - the SDK sends call
  statistics to Cloudflare: the privacy texts (§7) must say so.

## 3. Address and check-in (A)

- `OnlineVenue`: organisation (unique), `slug` (unique, 3-20 characters, typed from a label), `passcode` (organisers see
  and change it; a change works at once), `isOpen`. Address `/play/{slug}` without a locale; the page then uses the
  visitor's language. QR code from the generator the personal links use.
- Which event: the organisation's online events and editions from 3 h before the first online round until the lounge and
  the watching of time-lapses close. One = straight in; more = a choice; none = the next date.
- Check-in, through `CheckInToVenue`: passcode, then the name (guest) or one tap (player). A signed-in player who is linked
  to a participant is in at once. For a typed name (`ParticipantNameKey`, plus first and last name swapped):
  - **One exact match, not used, not linked to an account:** in.
  - **Anything else that matches** - linked to an account, already used, several, or only similar - is a request the
    host answers; the page also offers signing in. It never says why: "The organiser will let you in."
  - **No match:** joins as a new participant while the round takes people by link, otherwise a request.
  - *Used* = `checkedInAt` is set, the link was confirmed, or the participant has an online entry.
  - The passcode is known to every buyer of a puzzle, so a name alone must never open an account holder's entry:
    results go to profiles. This is the rule `JoinOnlineRoundHandler` has today.
- **"I'm playing instead of…"** is always a request. A yes makes a **new** participant with their own link in the
  original's place in the round; the original keeps their row and account but leaves the round, and their link changes.
- A yes hands over the link. A host can take a wrong check-in back: the person gets a new link
  (`RegenerateOnlineToken`), `checkedInAt` empties, open pages stop.
- **Coming back:** a cookie `msp_venue` for `/play/{slug}` and `/pair` (guests only, one event, HttpOnly, like
  `OnlineJoinCookie`) brings the same browser straight in again, also after the round.
- `OnlineCheckInRequest`: competition, typed name, player, participant, replaces whom, status, who decided. The waiting
  page learns of the answer by Mercure, with polling behind it.
- `checkedInAt` exists for managed registration (`CheckInParticipantHandler` refuses other events). The venue sets it on
  every event it runs; the participants sheet shows it as before.
- Pairs and teams: whoever checks in first holds the team's entry, as today; partners check in on their own devices and
  become devices of that entry (§4).
- Passcode guessing: Turnstile for guests as on the join page, limits per IP address and per venue, the same answer for a wrong passcode and a closed venue.
  A guest is never shown the list of names.
- The host's attendance view: arrived, missing, waiting for an answer, not on the list.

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
  - Queued at once with the event (no 30 s), again by the round's end. Also when the round was switched to the review.
  - **Never over a person:** confirmed (the same moment too), typed at the desk (typed back too), pieces missing / solved
    puzzles added, marked qualified, or the round's results published (a "Keep puzzling" from a phone offline till then)
    = theirs, not reopened. One rule says it: `OnlineReviewAssessment::decidedByPerson()`, beside
    `automaticResultTakenBack()` - the withdrawal asks it, and so does the state (`entry.decidedByPerson`, below).
    Publishing and unpublishing a round's results take the participants lock (`PublishRoundResults`,
    `UnpublishRoundResults` are `SerializedByLock`), so a publish never lands between the withdrawal's read and its write.
    A person who types at the desk the very result the automatic confirmation wrote makes it theirs: that write is
    applied (`resultEnteredBy` = them), not "unchanged" (`RecordRoundResultsHandler`: a result change by a person over a
    result nobody entered), so a later "Keep puzzling" does not take it back.
  - While they puzzle on, the review suggests and opens on nothing (`no finish`; `review_logic.js openingMoment()`), the tap
    is marked "Not complete - kept puzzling", and the control room shows no finish. Once the round is over without another
    finish or pieces, the old tap is the suggestion again - a person decides.
  - Two devices: a finish of the other device made before the moment they went on from is never recorded by itself.
- **The puzzler's page says nothing final before the server did** (`finishCaption()`): after the undo window "Your time is
  saved, checking the pictures" (on both devices of a camera round - the round's camera, not the device's; without a camera
  "Your time is saved", pieces "Your result is saved"), "recorded" only once
  the state says confirmed - or `entry.decided`, a result typed past the review -, "waits for the organiser" as soon as that
  is known, and "being verified" when nothing came for two minutes. It asks 32 s after the finish, then every 5 s, after two
  minutes every 30 s (`confirmationPollMs()`).
- **A result a person decided is final on the puzzler's page** (decided 2026-12-17): the state carries
  `entry.decidedByPerson` = the official result (`{seconds}` / `{piecesPlaced}` / `{didNotStart}`) whenever
  `decidedByPerson()` says so - in a round the organiser reviews too. The page reads it, never a rule of its own
  (`personDecision()`): the finished screen (or the end screen) shows that time with "The organiser confirmed your time"
  (pieces: "The organiser confirmed your result" + "Pieces placed: N") under the time - the title above it stays -, and under it, quietly, "Something wrong? Tell the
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
- **Hearing the other device:** a private Mercure topic `/online-entry/{entryId}` (signal `{type: "online.entry"}`,
  `OnlineEntryLiveSignal`), in the subscription **only while the entry has paired devices** - the characterisation test
  pins one device's topics; `round_state.js roundTopicCount()` leaves it out of "how many rounds", so a paired page of a
  one-round event still beats slowly after the end; plus a state poll every 15-17 s while a paired round runs (no clock
  sync with it).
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

## 6. Files on R2

`OnlineMediaStores` takes its primary store from `ONLINE_MEDIA_PRIMARY_*` (endpoint, region, bucket, keys, path style),
and from `S3_*` while those are empty. Rows know their store as "primary", so a change of bucket must not orphan old
rows: **production has no online media yet; check that again right before the switch.** The bucket needs CORS for `PUT`
from our two hosts; presigned addresses work only on the account's R2 host. A bucket per environment, created with the
**`eu` jurisdiction** (Jan, 2026-12-17): Cloudflare guarantees the files are stored and processed in the EU, and it can
not be changed after the bucket is created. Its endpoint is `https://<account>.eu.r2.cloudflarestorage.com` (also in the
CSP). Upload times from Canada are not measured yet - part of the test in §2.5. **To test with a real key:** a `PUT` signed for type and length.

## 7. Privacy

**Blocks everything else: no real player uses the new video or R2 before these texts are live in 6 locales.** The policy and
the consent screen say today that photos and live video stay on our own servers, go to no other company and that video is
not recorded (`messages.en.yml`, the privacy policy's online part and the compete page's consent).

- Say: live video runs through Cloudflare and is not recorded; photos and time-lapses are stored at Cloudflare; who sees
  the camera; how long files stay.
- Retention, one table for code and text: time-lapse pictures 7 days, time-lapse videos 30 days, chat 30 days, evidence as
  today (30 days periodic, 12 months finish). `PruneOnlineMediaHandler` keeps every kind it does not know for 12 months, so
  the new kinds get their own rule in the same change that adds them.
- Every surface with names keeps the rules of `.claude/rules/queries.md`; cards, chat, live results and the lounge join
  `BlocklistCanaryTest` and `PrivateProfileCanaryTest`.
- The room itself sends a name, a picture and an id to every device. A private player's name and picture are masked
  **before** the provider gets them.
- Withdrawal deletes ([media-consent-withdrawal.md](media-consent-withdrawal.md)) and covers time-lapses.
- Chat and reports live in our database, not at the provider.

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
- [ ] May a page ask for the small layer? - only a hint by element size; the server switched layers by itself in our runs - measure in §2.5
- [x] Does a voice really stop after `unsubscribe` (shown for cameras only)? - after 14 s; the page mutes it itself (§2.1)
- [ ] Real iPhone and Android: own camera track, heat, battery, lost pictures, the app in the background
- [ ] R2 upload with a real key
- [ ] Seconds of rendering per time-lapse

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
