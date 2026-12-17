# The online venue - technical plan

An organisation runs a whole online competition inside MySpeedPuzzling: one lasting address, check-in, cameras, a
studio, a lounge after the round, time-lapses. Web, iOS and Android; guests and players with an account. First real use:
end of February 2027, 150 puzzlers.

**Status:** plan, reviewed 2026-12-17. Part A (address, passcode, check-in, attendance) is built - §3 "As built: A"; the rest is not built yet. What exists already: [README.md](README.md), [STATUS.md](STATUS.md).

**Decisions (Jan, 2026-12-17)** - they replace the rule "open source and self-hosted only" for live video and for the
venue's files:

- Live video = **Cloudflare RealtimeKit**, one provider. LiveKit goes once §2.5 says yes.
- Photos and videos of online rounds = **Cloudflare R2**. The site's other photos stay where they are.
- One person may use **one or two devices**. Guests need no account.

**Product decisions (Jan, 2026-12-17):**

- A result goes to the player's profile by itself when they joined with their MSP account. Each person has a switch on
  the get-ready page, on by default.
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

**Yes** when everybody joins within 60 s, 99 % stay connected, a page of 16 cameras fills within 5 s, 20 people can drop
and rejoin, and the server's list of people stays right. Otherwise: the cameras move to Cloudflare's Realtime SFU, which has
no rooms and no published limit of tracks, and the voices stay here. Before both runs: one real iPhone publishing its
camera in the app for 30 minutes.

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
  venue refuses nobody and logs one warning. A closed venue and a wrong passcode get the same 422 and words; at a closed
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

**Not built here:** a separate host role, the second device (C), the venue's own Mercure auth (the topics are public and
data-free).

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

At most three branches at once. Each one is a pull request with its own tests; pages are invisible until an organiser
turns the venue on. Full test runs on CI.

| Wave | Branch | Owns | Leaves alone |
|---|---|---|---|
| 1 | `venue-address` (A) | `/play/…`, `OnlineVenue`, check-in, attendance | everything under `assets/online`, the compete page |
| 1 | `venue-devices` (C) | `compete_controller.js`, `compete_flow.js`, `frame_buffer.js`, `/pair`, events and state handlers | video files |
| 1 | `venue-video` (V) | `src/Services/LiveVideo/`, `live_session.js`, `compete_video*.js`, `console_video.js`, studio, video key controllers | `compete_controller.js`: its few lines come after C is merged |
| 2 | `venue-privacy` (§7 texts) | policy, consent | |
| 2 | `venue-timelapse` (G + §6) | media kinds, outbox, worker | |
| 2 | `venue-round` (B + D + §8) | `compete_controller.js` | starts after C and V |
| 3 | `venue-lounge` (F), `venue-studio` (E), `venue-extras` (H + I) | | after V |

**Agreed between the branches:** `OnlineEntry::$activeDeviceId` stays and means *the camera device*. A device of the entry
without that role asks for a video key as `screen` and may not publish the puzzle camera. V does not change this rule, C does
not change the key controllers. New texts go under a top-level key of the branch (`online_venue`, `online_devices`,
`live_video`). Merge order A, C, V.

**Every pull request:** 6 locales, the rule file, this document, web + iOS + Android considered
(`is_native_app()`), no second Back, migrations generated by `doctrine:migrations:diff` and only additive.

## 10. Open

- [ ] 300 connections, round and lounge (§2.5) - by the orchestrator, not a branch
- [ ] Does a role's `max_video_streams` limit what `MANUAL` may load (pages of 16)? May a page ask for the small layer?
- [ ] Does a voice really stop after `unsubscribe` (shown for cameras only)? Until then the page mutes it itself
- [ ] Real iPhone and Android: own camera track, heat, battery, lost pictures, the app in the background
- [ ] R2 upload with a real key
- [ ] Seconds of rendering per time-lapse
