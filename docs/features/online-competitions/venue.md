# The online venue - technical plan

An organisation runs a whole online competition inside MySpeedPuzzling: one lasting address, check-in, cameras, a
studio, a lounge after the round, time-lapses. Web, iOS and Android; guests and players with an account. First real use:
end of February 2027, 150 solo puzzlers.

**Status:** plan, 2026-12-17. Nothing of it is built. What exists already: [README.md](README.md), [STATUS.md](STATUS.md).

**Decisions (Jan, 2026-12-17)** - they replace the rule "open source and self-hosted only" for live video and for the
venue's files:

- Live video = **Cloudflare RealtimeKit**, one provider. LiveKit goes once §2.5 says yes.
- Photos and videos of online rounds = **Cloudflare R2**. The site's other photos stay where they are.
- One person may use **one or two devices**. Guests need no account.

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
| J, K | Solve recorded in advance, organisation ranking | - | March |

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

**Not measured yet:** a real iPhone and Android, more than 4 people.

### 2.2 Rooms

| Room | Who publishes | Who is in it |
|---|---|---|
| `cameras` (one per round) | each puzzler's camera device: video, never audio | puzzlers' camera devices and the hosts |
| `stage` (one per event day) | hosts, guests, in the lounge everybody's camera and microphone | hosts; a puzzler's sound device when "Hear the talk" is on, and everybody in the lounge |
| `table` (up to 8 people) | everybody in it | after the round only |

Two rooms, because a microphone right cannot change without touching the camera, and because most puzzlers need no
connection to the talk while they puzzle. A second connection is paid for, at $0.002 per device and minute.

- Everybody's lounge role may use the microphone. "Raise hand" (from 12 open microphones, or when a host turns it on) is
  kept by our server and page: the host's yes opens the microphone. Somebody who speaks without it is muted by the host
  or the server, and removed when they go on.
- The get-ready page says that the other people in the room can see the puzzle camera. No page may promise the opposite.
- Hosts watch pages of 16 cameras (`MANUAL` view mode, subscribe to the page on screen only), small video layer.

### 2.3 Server

`src/Services/LiveVideo/`, names without a provider in them outside the API client:

- `RealtimeKitApi` - meetings, participants, keys, kick, mute, delete; its own `HttpClient` with a short timeout. Keys are
  made in a controller or a handler outside a transaction (`HandledOutsideTransaction`).
- `LiveVideoRooms` - the meeting of a room, created on first need, stored in `live_video_room` (round or event, kind,
  provider id; unique).
- `LiveVideoKeys` - one participant per person and room (`custom_participant_id` = today's identities `p:{id}`,
  `m:{playerId}`), one key per device, `expires_on` always set (end of the round + 3 h, at most 12 h).
- `live_video_ban` - event, participant or player, by whom, until when; checked before any key is made. A ban deletes the
  provider's participant in every room of the event.
- Roles (presets) are made by a console command from one PHP definition: `puzzle_camera`, `listener`, `lounge`, `host`.
- Settings: `REALTIMEKIT_ACCOUNT_ID`, `REALTIMEKIT_APP_ID`, `REALTIMEKIT_API_TOKEN`. Empty = video is not available, as
  with `LIVEKIT_*` today. Production and sandbox have an app each.
- Webhooks are optional: who is present comes from our heartbeats.

### 2.4 Browser

`assets/online/live_session.js` keeps the interface of `livekit_session.js` (`joinRoom`, `onParticipants`,
`onConnectionState`, `attach`, `publish`, `unpublish`, `replaceTrack`, `leave`), so `compete_video_runtime.js`,
`console_video.js` and the studio change little. Different inside:

- publishes a clone, and stops the clone itself;
- `setSubscribers()` goes: the provider cannot enforce it;
- `onData()` from the server (studio invitations) moves to Mercure, which the pages listen to already;
- the SDK (about 1 MB before compression) stays a chunk of its own, loaded when a room is joined.

During the change the server's answer names the provider (`provider: "livekit" | "realtimekit"`) and the page loads that
adapter. LiveKit's code goes in one pull request after §2.5.

### 2.5 Yes or no, by 8 January

150 camera publishers, 150 further connections and 5 watching hosts in one meeting for 25 minutes (under the 10,000 free
minutes of one month). The connections come from rented servers, not from a developer's computer. **Yes** when: everybody
joins within 60 s, 99 % stay connected, a host's page of 16 cameras fills within 5 s, 20 people can drop and rejoin, and
the bill matches. A no on the number of people: the `cameras` room moves to Cloudflare's Realtime SFU, which has no rooms
and no published limit of tracks; `stage` and `table` stay.

## 3. Address and check-in (A)

- `OnlineVenue`: organisation (unique), `slug` (unique, 3-20 characters, typed from a label), `passcode` (organisers see
  and change it; a change works at once), `isOpen`. Address `/play/{slug}` without a locale; the page then uses the
  visitor's language. QR code from the generator the personal links use.
- Which event: the organisation's online events and editions with a round whose check-in is open (from 3 h before the
  start until the end). One = straight in; more = a choice; none = the next date.
- Check-in, through `CheckInToVenue`: passcode, then the name (guest) or one tap (player).
  - Names are compared without accents, capitals and extra spaces, also with first and last name swapped.
  - **One exact match** that nobody has used yet: in. **Not exact, used already, or several:** a request the host
    answers. **No match:** joins as a new participant if the event allows it, otherwise a request.
  - "I'm playing instead of…" is always a request.
  - A yes gives the participant's existing personal link (`onlineToken`, `OnlineJoinCookie`) and sets `checkedInAt`.
- `OnlineCheckInRequest`: competition, typed name, player, participant, replaces whom, status, who decided. The waiting
  page learns of the answer by Mercure, with polling behind it.
- Passcode guessing: limits per IP address and per venue, the same answer for a wrong passcode and a closed venue.
  A guest is never shown the list of names.
- The host's attendance view: arrived, missing, waiting for an answer, not on the list.

## 4. Two devices (C)

Today one device holds the entry (`OnlineEntry::$activeDeviceId`) and the second screen only shows.

- `OnlineEntryDevice`: online entry, device id (unique together), `hasCamera`, `hasControls`, `hasSound`, last seen. At
  most one camera and one sound device per entry. `activeDeviceId` stays and means the camera device.
- Pairing: the first device shows a QR code and a code of 6 characters (no look-alikes), valid for 10 minutes and once.
  The second device opens `/play/{slug}` or `/pair`, types it and gets the participant's personal link.
- **Done** from any device of the entry with controls. Each device has its own synchronised clock; the first tap of the
  current run counts; undo works on both. Two taps within the undo time are one finish.
- The camera device hears of a Done made elsewhere (Mercure, then polling) and saves the photo and the burst around
  that moment from its buffer. A photo that comes late is fine; a missing one never blocks the result.
- A device that dies: the other may take its role at any time, also mid-round.
- Pairs and teams keep one entry: a partner's phone is a device like any other.

## 5. Time-lapse (G)

- One picture (1280 × 720, about 120 KB) every 3 seconds. 20 pictures make one file, sent once a minute: 2 hours are
  120 uploads and about 290 MB, over today's 500 MB limit per entry for a round of 3.5 hours or more.
- A new media kind `timelapse_chunk`, with its own limits and its own retention. **Accepted after the result is
  confirmed**, unlike evidence (`OnlineEntryAlreadyConfirmed`), because the last chunks arrive after Done.
- The phone keeps waiting chunks in IndexedDB and gives them up before any evidence when space runs out.
- Rendering: ffmpeg in a worker of its own with its own queue, never `async`. Input = chunks from R2; output = MP4
  (H.264, 30 fps) with the round's clock, the final time and two logos. Starts when the last chunk is in, or 3 minutes
  after Done. Many people finish close together: measure the seconds per video before choosing the worker's size.
- Watching: short-lived signed links. Downloading: only the owner. Others watch while the owner allows it and the
  window is open.

## 6. Files on R2

`OnlineMediaStores` takes its primary store from `ONLINE_MEDIA_PRIMARY_*` (endpoint, region, bucket, keys, path style),
and from `S3_*` while those are empty. Rows know their store as "primary", so a change of bucket must not orphan old
rows: **production has no online media yet; check that again right before the switch.** The bucket needs CORS for `PUT`
from our two hosts; presigned addresses work only on the account's `r2.cloudflarestorage.com` host. A bucket per
environment, in eastern North America. **To test with a real key:** a `PUT` signed for type and length.

## 7. Privacy

- Every surface with names keeps the rules of `.claude/rules/queries.md`; cards, chat, live results and the lounge join
  `BlocklistCanaryTest` and `PrivateProfileCanaryTest`.
- The room itself is a new leak: a name, a picture and our id are sent to every device. A private player's `name` and
  `picture` are masked **before** the provider gets them, and the id is the participant's, never the player's.
- Consent on the get-ready page: who sees the camera, where pictures are kept, how long. Withdrawal deletes
  ([media-consent-withdrawal.md](media-consent-withdrawal.md)) and covers time-lapses.
- Chat and reports live in our database, not at the provider.

## 8. Order of work

At most three branches at once. Each one is a pull request with its own tests; pages are invisible until an organiser
turns the venue on. Full test runs on CI.

| Wave | Branch | Owns |
|---|---|---|
| 1 | `venue-address` (A) | new `Venue` controllers, `OnlineVenue`, check-in, attendance |
| 1 | `venue-video` (V) | `src/Services/LiveVideo/`, `live_session.js`, the token controllers, console and studio video |
| 1 | `venue-devices` (C) | `compete_controller.js`, `RecordOnlineEntryEventsHandler`, pairing |
| 2 | `venue-timelapse` (G + §6) | media kinds, outbox, worker |
| 2 | `venue-round` (B + D) | `compete_controller.js` after C is merged |
| 3 | `venue-lounge` (F), `venue-studio` (E), `venue-extras` (H + I) | after V is merged |

`compete_controller.js` has nearly 2,900 lines: one branch at a time may change it.

**Every pull request:** 6 locales, the rule file, this document, web + iOS + Android considered
(`is_native_app()`), no second Back, migrations generated by `doctrine:migrations:diff` and only additive.

## 9. Open

- [ ] 300 connections (§2.5)
- [ ] Real iPhone and Android: own camera track, heat, battery, lost pictures, the app in the background
- [ ] R2 upload with a real key
- [ ] Seconds of rendering per time-lapse
