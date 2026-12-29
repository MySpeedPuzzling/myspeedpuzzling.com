# Live video on a server: settings, crons, what LiveKit leaves behind

For whoever runs the servers. How the video works inside the app: [venue.md](venue.md) §2. Since 2026-12-20 the only
live video is **Cloudflare RealtimeKit**; our own LiveKit and everything the app had for it are gone (Jan, 2026-12-19).

**Where it stands (2026-12-20):** both sites run on RealtimeKit, each with an app and keys of its own. **Production was
switched on 2026-12-20** (§4): its own RealtimeKit app, the keys in Infisical, the roles command run, and a check from the
container that the API answers. Not done yet: a try with real cameras on two devices (§4 step 5).

## 1. Settings

| Variable | Production (set since 2026-12-20) | Sandbox (set) | What it is |
|---|---|---|---|
| `REALTIMEKIT_ACCOUNT_ID` | set | the same account | the Cloudflare account |
| `REALTIMEKIT_APP_ID` | production's own app | the sandbox's own app | an app per environment, never a shared one: an app's people and rooms are one pool |
| `REALTIMEKIT_API_TOKEN` | a token of its own (secret) | a token of its own (secret) | a Cloudflare API token with the permission **Realtime Admin** and nothing else; one per environment, so each can be revoked alone |

- **All three set = live video is on. Any of them empty = off** - the default of `.env`. Off is a normal state: online
  rounds run without video, every video endpoint answers 409 `video_unavailable`, the organiser sees no video switches.
  **Emptying `REALTIMEKIT_APP_ID` is the kill switch** (and the restart that brings the new value in).
- On every container that runs the app's PHP: web, API, the Messenger consumer (it deletes the people of a deleted event and tries a failed removal again)
  and whatever runs the crons.
- `ONLINE_WATCH_MAX_SPECTATORS` (empty = 200) is unchanged: how many may watch a studio on our page.
- `LIVE_VIDEO_PROVIDER` and every `LIVEKIT_*` are **not read any more**. Left over or with any value they do nothing.

**Once per app**, before its first room, and again after every change of `LiveVideoRoles`:

```
bin/console myspeedpuzzling:live-video:roles --dry-run
bin/console myspeedpuzzling:live-video:roles
```

It makes the roles `puzzler`, `host` and `viewer` in the app. Without them every join fails (503 `video_unreachable` and a
warning in the log). Running it twice changes nothing.

**Another app id later:** the old app's people can no longer be reached from here. Run `myspeedpuzzling:prune-live-video-people`
with the old id until it reports nothing left, or delete them in Cloudflare's dashboard (venue.md §2.8).

## 2. Crons

| Command | When | Without it |
|---|---|---|
| `myspeedpuzzling:prune-live-video-people` | daily (runs on production and the sandbox) | people stay at RealtimeKit after the event; the privacy text promises 7 days. Does nothing while `REALTIMEKIT_*` is empty (production has the keys since 2026-12-20) |
| `myspeedpuzzling:prune-online-slides` | daily 03:54 (runs on production and the sandbox since 2026-12-20) | the stage's slides stay in the store (30 days promised) |
| `myspeedpuzzling:prune-online-media` | daily (runs since 2026-10-13; on the sandbox 03:47) | photos of online rounds stay |
| `myspeedpuzzling:prune-online-messages` | daily (runs since 2026-12-18) | messages and the lounge's chat stay; reports of them are not passed on |
| `myspeedpuzzling:prune-unofficial-results` | daily (runs since 2026-12-19) | old unofficial results stay |

All of them run on production and on the sandbox. No webhook, queue or worker belongs to the live video.

## 3. Network

**Our server → Cloudflare:** `https://api.cloudflare.com` (443). Nothing comes back in: no webhook, no open port.

**The browser → Cloudflare** (SDK 2.2.0, Cloudflare's
[network allowlist](https://developers.cloudflare.com/realtime/realtimekit/platform/network-allowlist/), read 2026-12-20):

| Host | Ports | For |
|---|---|---|
| `api.realtime.cloudflare.com` | 443 (https, wss) | joining, signalling, call statistics |
| `stun.cloudflare.com` | 3478/udp, else 53/udp | finding a way for the picture and the sound |
| `turn.cloudflare.com` | 3478/udp, 53/udp, 3478/tcp, 80/tcp, 5349/tcp, 443/tcp | networks that let nothing else through |

- The site sends no Content-Security-Policy with `connect-src`, so nothing has to be allowed in the app. If the edge ever
  gets one: `connect-src https://api.realtime.cloudflare.com wss://api.realtime.cloudflare.com` (and the R2 host of
  venue.md §6 for the pictures). The SDK itself is served from our own `/build`.
- The SDK's file also contains its former maker's hosts (`turn.dyte.in`, `api.cluster.dyte.in`). They belong to a
  connectivity test of its statistics part which the SDK itself switches off (`skipConnectivityChecks: true`, read in 2.2.0):
  nothing should go there. Look again with a new version, and in the network tab of the live check.
- The allowlist also names `r2.cloudflarestorage.com` for RealtimeKit's chat: we do not use it (our roles have no chat).
- An organiser whose hall blocks video: the table above is what their network has to allow; Cloudflare's test page is
  `https://test.realtime.cloudflare.com/`.

## 4. Deploying the release that removed LiveKit

**Done 2026-12-20 - kept for the record and for another environment.** Production had no round with live video, so the release could go out there before the keys. Live video was then off
on production until the switch below: the switches are gone from the organisers' pages, a round runs as without video.
Look again right before the release - no round may have its live video on:
`SELECT count(*) FROM online_round WHERE video_enabled`.

**The sandbox** already has its app, its keys and `LIVE_VIDEO_PROVIDER=realtimekit`: nothing to do, video goes on.

**The switch on production** (done 2026-12-20, steps 1-4; step 5 still open), in this order:

1. The privacy texts that name Cloudflare are live (pull request #1006; venue.md §7).
2. Production's own RealtimeKit app and API token exist (§1).
3. `REALTIMEKIT_*` in the settings of every container (§1) - **these three values are what turns the video on**.
4. The roles command (§1), once for the new app.
5. A check with two devices: a test round with live video, a camera in the control room, a guest in the studio and the
   watch page on the other device; "Thank you" takes the guest off air.

**Who may see a camera is decided by our answers and pages, not by RealtimeKit.** Everybody with a key to a room can
subscribe to every camera in it; RealtimeKit enforces who may *publish*, never who watches whom. Our server says who is who
and whom a page may show (`OnlinePeople`, the lounge's camera list), and our pages subscribe to nothing else - a person
with a changed page could. What that means for an event with a secret puzzle in a later round of the same day, and what to
look into: `docs/TODO.md` "Provider-level camera permissions on RealtimeKit".

Old and new containers answer side by side for minutes, and the order of release and settings is free (the migration goes
before the new containers, as always: they read its column with every invitation to the studio):

| Server has | The new release | The old release (during the change, after a rollback) |
|---|---|---|
| `LIVEKIT_*` only (production until 2026-12-20) | video off | LiveKit, as before |
| `REALTIMEKIT_*`, no `LIVE_VIDEO_PROVIDER` or `livekit` | RealtimeKit | LiveKit |
| `REALTIMEKIT_*` and `LIVE_VIDEO_PROVIDER=realtimekit` (sandbox) | RealtimeKit | RealtimeKit |

Keep `LIVE_VIDEO_PROVIDER=realtimekit` beside the keys for one release, so a rollback keeps the video; one release later
`LIVE_VIDEO_PROVIDER` and `LIVEKIT_*` can go.

**Reload every control room that was open during a release** (also the stage and studio pages). A control room from before this
release says "On air" while its push-to-talk counts as the stage's voice: nobody hears it while the stage is off air, and
whoever solves hears it only while the server says the stage is live. That page cannot be told to say so.
A stage or moderation page from before the release of 2026-12-20 ("Hosts hear the lounge") plays no lounge: load it again
before the event. **Sound check of a host**: Stage → Start camera and microphone → "Lounge sound" is on → a finisher turns the
microphone on → their name stands after "Speaking:". One computer per host with sound, or headphones.

A page that was open during the deploy asks again by itself: a key it cannot use (LiveKit's from an old container) counts
as "no answer yet" and the page tries again after its usual pause. The round - clock, Finished, photos - never waits for
the video. The migration of this release adds one empty column (`studio_invite.connection_lost_at`, venue.md §2.6 "A guest who
is gone"); no table or column goes (what can go later: `docs/TODO.md`).

## 5. What can be removed on the server

After the release (a running LiveKit is not used by it; its webhook `/-/livekit-webhook` answers a plain 404 -
`OldLiveKitWebhookTest` -, which LiveKit only logs). Production and sandbox each:

- [ ] the `livekit` service (and a Redis of its own, if there is one), its place in the deploy script's list, its image,
      `livekit.yaml` and the template with the key pair
- [ ] `LIVEKIT_API_URL`, `LIVEKIT_PUBLIC_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` in the compose files and the secret
      store - a release later (§4)
- [ ] Traefik: the HTTP router of `live.` / `sandbox-live.` and the TCP router (SNI) of `turn.` / `sandbox-turn.`
- [ ] DNS: `live`, `turn`, `sandbox-live`, `sandbox-turn`
- [ ] the published ports and their rules in both firewalls (provider and `ufw`): media 7882/udp and 7883/udp, ICE over TCP
      7882/tcp and 7883/tcp, TURN 7884/udp and 7885/udp
- [ ] the `internal` network alias of `web` that only the webhook used; the larger UDP buffers (`net.core.rmem_max`,
      `net.core.wmem_max`) unless something else needs them
- [ ] monitoring: the scrape of LiveKit's metrics, its alerts and dashboard, the uptime probe of `live.`; CrowdSec's
      exception for `live.` / `sandbox-live.`

Read the list from the server's own repository before deleting: it was written from the app's side. Keep the exception for
the online pages' background calls (`/api/compete/*`, `/-/time`).
