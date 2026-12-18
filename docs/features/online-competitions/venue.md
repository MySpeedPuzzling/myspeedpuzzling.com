# The online venue - technical plan

An organisation runs a whole online competition inside MySpeedPuzzling: one lasting address, check-in, cameras, a
studio, a lounge after the round, time-lapses. Web, iOS and Android; guests and players with an account. First real use:
end of February 2027, 150 puzzlers.

**Status:** plan, reviewed 2026-12-17. Part V is on main (behind `LIVE_VIDEO_PROVIDER`), A (address, passcode, check-in, attendance - §3 "As built: A") is built, C is in review, the rest is not built. What exists already: [README.md](README.md), [STATUS.md](STATUS.md).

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
  offline" and a host confirms it with the photos. The moment itself is never changed. Today `ARRIVED_LATE` (30 s, and
  only when the device was heard meanwhile) does not hold the automatic confirmation.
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
- `LiveVideoKeys` - one participant per person and room, one key per device. `custom_participant_id` = a random
  number kept by us (§2.7) - never an id of our own; `expires_on` always set (end of the round + 3 h, at most 12 h).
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
  entry of the three key controllers; the ban check for both providers), `LiveVideoVoices`.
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
  stopwatch topic (no ids) - the phone acting on it needs one line in `compete_controller.js` (after venue-devices).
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
- **Names and blocked people:** decided by our own answer, never by the key (§2.7).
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
column (blue-green). LiveKit, our own server, keeps its identities (`p:{participantId}`…) and the names in its tokens.

**Who is who** is an answer of ours, the first version of `people` of [venue-parts.md](venue-parts.md) §0 and §1
(`OnlinePeople`), the same for both providers:

| Read | For | Who is in it |
|---|---|---|
| `GET /api/compete/{token}/people` | the holder of the personal link (its player, never the session's) | whom the page may meet (2026-12-18): themselves, their own pair or team, the guests who went on air in the round's studio, whoever a host let speak in the hall and - only while the round's "Participants see each other" is on - the participants of the rounds they are entered in. Of those, nobody that player blocked, with the rest of their pair or team in the round, never the viewer's own line-up. `self`: the link's participant |
| `GET /en/online-rounds/{roundId}/people.json` | hosts | everybody, by the organiser's names |
| `GET /en/online-rounds/{roundId}/watch/people` | the public watch page | the guests of this round's studio, as a signed-out visitor may see them |

`{serverNowMs, people: [{id, name, country, avatar, video}], hosts: [{video, name}]}` - `id` the participant, `video` their id in
the rooms of the round's day (null before their first key). A private player the viewer may not see has the name the official
results show (shortened when the event shortens names) and the organiser's flag, nothing of the profile - **decided by Jan,
2026-12-17**: in the live video as in the official results, never "Hidden Puzzler". The
help of a private profile (Settings → Privacy, the old form, the allow list) says so. `hosts` is empty with
LiveKit (the token names them); a private host has the name null.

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
  `showUnnamed` - a camera or voice without a name yet stays (LiveKit: in its tile, the id is in the identity; the studio:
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
  or voice (`isKnown`). `hidden` stays in LiveKit's key answer for one release, for pages opened before
  the deploy (docs/TODO.md). A host who is not in it keeps the voice (the
  round's instructions), without a name or a camera.
- A host can let a participant be heard only once that participant has a number: before their first key
  `online_live_video_voice` answers 409 `participant_not_in_room` with RealtimeKit.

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
  own navigator is not touched: our pickers, the scanner and LiveKit see the real names, and leaving a room has nothing to
  undo. Fails safe: an SDK file that reaches the navigator another way stops the build, an SDK built without the step is not
  started. `OnlineRealtimeKitSdkScriptTest` runs the real SDK both ways (start, join, publish, lost connection, new device,
  leave) and fails on any other version than the one read; the same in Chromium, 2026-12-17.
- The address of the page only as our host (`Referer`): the pages set their `Referrer-Policy`, whatever an old browser's
  default is. No title, no slug, no id of ours in any request; the ids in them are RealtimeKit's own and one random per call.
- The SDK can ask for the location, but nothing in it calls that function - and our `navigator` has none.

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
- Bans stay (`live_video_ban` is about the event). Who carries the video today does not matter, only whether
  `REALTIMEKIT_*` is set: people made before a switch back to LiveKit go too. Not set = nothing happens, quietly.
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
  substitute takes over (the next one is ticked already; a single one is no choice; at least one). A yes makes a **new**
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
  become devices of that entry (§4).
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
| Signed in, not linked, the profile name matches anybody | request |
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
only (pairs and teams need the host or the join link); "straight in again" = the welcome-back card with one button (it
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
  `{level, message, card}`, `AnswersTheHost`; without the script a 303 to `#venue-waiting` and a flash). The live list is swapped only when its text changed, and then typed names, opened questions,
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
  its More page (only with a venue), and on the event's Overview on a day with a round. The organisation page's card is a
  link row named "Online venue" (one name per page).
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
- The room itself sends only a random number to every device; names, flags and pictures come from our `people` read, decided
  for the person who looks (§2.7).
- Withdrawal deletes ([media-consent-withdrawal.md](media-consent-withdrawal.md)) and covers time-lapses.
- Chat and reports live in our database, not at the provider.
- **Texts written** (branch `venue-privacy`, waits for Jan's approval and for the infrastructure): privacy policy
  `content_v2` sections 13, 15, 16, 19, 22 and 23 (time-lapse, result photo on the profile, live video through Cloudflare with
  call statistics, who sees the camera, lounge, retention table, legal bases), `data_deletion.content`, the compete page's
  consent card (`compete.page.consent_*`) and the get-ready note `compete.checklist.camera_seen`. Markup
  without logic, switched by template variables the building branches pass: `timelapse_offered` (the time-lapse's own
  unticked box `#compete-timelapse-consent`, `data-compete-timelapse-consent-box` - venue-timelapse reads and records it)
  and `result_to_profile` (`consent_result_photo`, `compete.checklist.result_photo` - venue-round).
  With `timelapse_offered` on, the consent card holds a second `data-compete-show="team"` line:
  `CompetePageControllerTest` expects one - venue-timelapse updates it. The texts say no more than the code must do: the
  video room is the event day's (`hall`), Cloudflare gets a number instead of a name (§2.7), and
  storage in the EU holds only with the bucket's `eu` jurisdiction (§6).
- **What the texts say about the parts of [venue-parts.md](venue-parts.md)** (2026-12-17): the result goes to the
  profile shortly after Done and waits hidden while the puzzle is secret; messages 30 days, reported ones in the
  moderation records; the log of the hosts 30 days; slides 30 days after the event; tables; a solve in advance (its
  time-lapse **is** the evidence, so the organisers watch it; pictures until 7 days after the end of the **round**);
  unofficial results and winners with the name on the results page; the check-in page and its two cookies; a random
  number, the picture and sound, the IP address and the SDK's call statistics at Cloudflare, without the names of the
  devices (§2.7), the number's record deleted after 7 days (§2.8); a private player is seen by the name they are entered with, as in the
  official results, in the lounge and its chat too.
- **What the texts promise and the branches build:** the finish photo on the profile follows the player's "Show to
  others" like every result photo, with that switch next to it in the window after Done (also for a guest who claims
  later); deleting the account deletes the time-lapse pictures and videos **at once** while the evidence photos keep
  their periods; organisers open a time-lapse only with the player's permission.

### Go-live list of the texts

The sites show the policy the moment it is merged (`LEGAL_TEXTS_V2=1`), so `venue-privacy` is merged **in the release that
switches the venue on**, with all of this true:

- [ ] **"Last updated"** = that day: `PrivacyPolicyController::UPDATED_ON`, the only place (six languages and the tests
      follow it).
- [ ] **Cloudflare carries the live video** in the same release: `LIVE_VIDEO_PROVIDER=realtimekit` + `REALTIMEKIT_*` on the
      web, the cron **and** the messenger containers; `myspeedpuzzling:live-video:roles` run once.
- [ ] **The numbers are live** (`venue-names`, §2.7) and a real call was checked in the browser's network log: no name, no
      device's name and no personal link in anything sent to `*.realtime.cloudflare.com`.
- [ ] **Recording is off**: `record_on_start: false` in `RealtimeKitApi::createMeeting()`, no recording right in
      `LiveVideoRoles`, none switched on in the app's dashboard (the same for transcripts and stored chat).
- [ ] **Files of online rounds in the EU bucket** (R2 with the `eu` jurisdiction, §6) - photos, time-lapses, slides.
- [ ] **Cloudflare's data processing agreement in place** for the account - checked by Jan.
- [ ] **Cron** on lily: `myspeedpuzzling:prune-live-video-people` daily (§2.8); `prune-online-media` knows the new kinds (pictures 7
      days, videos 30 days, both of a solve in advance counted from the end of the round); messages, the hosts' log and slides 30 days.
- [ ] **Deleting an account** deletes the player's messages, tables' seats and reports with it (venue-parts.md "For every
      part"): the policy names only entries and the evidence photos as what stays (16). If a branch keeps them for their
      30 days, 16 and "How to delete your data" must say so.
- [ ] **Each part below is live, or its sentences go out again** (all six languages):

| Sentences | Branch |
|---|---|
| Check-in page (22 "Joining"), cookies `msp_venue` + `msp_venue_wait` (14) | `venue-address` |
| Time-lapse: own consent, own download, sharing, deleted at once with the account (16, 22, "How to delete your data") | `venue-timelapse` |
| Result and photo on the profile, hidden while the puzzle is secret; messages to and from the hosts; microphone test (19) | `venue-round` |
| Lounge, tables, chats, reports, the hosts' log | `venue-lounge` |
| Slides | `venue-studio` |
| Unofficial results, giveaways | `venue-extras` |
| Solving in advance | `venue-recorded` |

**Decided for the later branches** (2026-12-17):

- [ ] `venue-recorded`: the finished **video** of a solve in advance is kept until 30 days after the end of the **round**, not
      after it was made, so it outlives the judging - the same anchor as its pictures (7 days). The policy's table says so;
      `compete.page.timelapse_consent_how_long` ("7 days … 30 days") needs its own wording on the solve-ahead page.
- [ ] `venue-lounge`: a ban (`live_video_ban`) ends with the event day; its row is deleted with the moderation log, 30 days
      after it was made.

**Open:** check-in rows keep the typed name as long as the event (the texts say so).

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
