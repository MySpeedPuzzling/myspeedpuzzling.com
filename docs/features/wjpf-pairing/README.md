# WJPF player pairing

Connects a MySpeedPuzzling player with their account in the World Jigsaw Puzzle Federation player database
(`worldjigsawpuzzle.org`). Both sides then hold each other's id: we store their `IdJugador` + `NombreURL`, they store our
player UUID.

> **Only with the player's explicit consent (Jan, 2026-12-14): nothing happens automatically and nothing is exchanged
> before the player confirms it.** The privacy policy promises exactly that (section 11, all six languages), so a change
> here is a change of the policy. Removed for it: the outbound e-mail lookup (`WjpfClient`, `SyncWjpfIdentity`, the command
> `myspeedpuzzling:sync-wjpf-identities`) and the inbound answer to an e-mail address. **Never bring either back.**
> `WjpfPairingControllerTest::testAnEmailAddressAloneIsNeverAnswered` pins it.

Not to be confused with `WjpcParticipant.remoteId`, which is a competition-scoped
`IdJugador` for WJPC entrants. This mapping is account-level.

## The one way in: the player confirms it in the browser

The identity comes from the player's own MySpeedPuzzling session. No e-mail address travels in either direction.

```
WJPF (member signed in there)
  └─> GET https://myspeedpuzzling.com/connect/wjpf?state=<opaque>
        ├─ not signed in with us -> standard ?return= login, comes back here
        └─ consent page -> POST /connect/wjpf
              └─> 302 https://worldjigsawpuzzle.org/users/users_pr.php?accion=msp_pair_redirect&code=<code>&state=<opaque>
                    └─ WJPF back-channel: POST /api/v0/wjpf-pairing {token, code, idusuario, nombreurl}
                          └─> {"status":"ok","MySpeedPuzzlingId":"…"}
```

**The redirect carries a code, never the player id.** A player id would be forgeable — ours
appear in public API paths, so anyone could hand WJPF somebody else's id and link their own
WJPF account to that person's profile. A code is only ever issued to a browser that has just
authenticated, so the worst it can do is link the account that asked for it. Codes are
single-use, expire in 10 minutes, and are stored hashed
(`Services\Wjpf\WjpfPairingCodeStore`, `wjpf_pairing_code_cache` pool).

**`state` is theirs and must be checked by them.** We echo it back untouched, but only after
it passes a strict unreserved-character allowlist (`Value\WjpfPairingState`) — it goes back
into a URL we build, so anything that could add a parameter or break a header is dropped
rather than escaped. Without WJPF verifying `state` against their own session, an attacker can
feed a victim a code of their own and link the victim's WJPF account to the attacker's profile.

The return URL is configuration (`WJPF_PAIR_REDIRECT_URL`), never taken from the request:
accepting a redirect target from the caller, on a page that sits right after a login prompt,
is the textbook phishing primitive. Empty disables the flow (404).

Cancelling returns `?error=access_denied&state=…`, mirroring the OAuth convention so their
side can tell a refusal from a failure.

The endpoint takes `token`, `code`, `idusuario` (or `idjugador`) and `nombreurl`, from the body or the query. Without a
code it answers 400, the same for a known and an unknown address.

**Their write is permanent** (`if (!$fila['MySpeedPuzzlingId'])`): once their column holds a value, nothing we send can
change it. Deleting a connection on their side therefore means asking them (the policy promises that we ask).

## Storage

`wjpf_identity`, one row per player (`WjpfIdentity`): `wjpf_id` (deliberately not unique - duplicates are logged as a
warning), `wjpf_name_url`, `status`, `checked_email` (our own address of the player, never sent), `paired_at`,
`last_response`.

## History: the one-off comparison of August 2026

On 2026-08-09..11 the removed command sent the addresses of players with a public profile to WJPF: 2,286 paired + 3
conflicts, 8,067 not found; 2,059 of the pairs were also stored on their side. The policy says so openly. The statuses
`not_found` and `conflict` and the column `claimed_at` exist only for those rows. Anomalies: `anomalies.md`. Whether to
delete these rows is Jan's decision (`docs/TODO.md`).

## Configuration

```
WJPF_API_TOKEN=
WJPF_PAIR_REDIRECT_URL=https://worldjigsawpuzzle.org/users/users_pr.php?accion=msp_pair_redirect
```

The token guards their calls to us. Empty = closed-by-default: the endpoint 401s everything, and `/connect/wjpf` 404s
without a redirect URL.

**Production values live in Infisical**, which the box re-renders into `.env` on every
deploy — anything written to that file by hand is wiped at the next release. That is exactly
how the endpoint shipped rejecting every request on 2026-08-09: the token was deployed in code
but never added to Infisical, so the containers ran with an empty one and the closed-by-default
guard did its job. Adding a value means `infisical secrets set` (the box's machine identity
has write access) followed by `dump_secrets myspeedpuzzling` and a `rollout`.

Note `/api/v` is a Traefik `PathPrefix` for the **api** service, so the pairing endpoint is
served by `api`, not `web` — both need the env, and both need rolling out after a change.

The endpoint sits on the `stateless` firewall (`security.php`) so a server-to-server call
never mints a session.

## Still open with Alfonso

- **Overwrite/clear path for `MySpeedPuzzlingId`** — see quirk 2. Highest priority; without
  it every pairing is write-once-forever.
- A dedicated pairing token, separate from the legacy `/api/v0/players/{id}/results` one.
- The profile URL pattern for `NombreURL`, needed before any UI can link to their site.
- Their `BUSCAR_MYSPEEDPUZZLING_ID` case needs `json_decode` on our response — it reads keys
  off the raw string today, which never yields the value.

## Not built yet

An MSP-initiated entry point. Today the manual flow only starts from WJPF; a "Connect WJPF
account" button on edit-profile would need their equivalent of `/connect/wjpf` — a URL that
authenticates the member on their side and hands us back a code we redeem with the same token.
Worth asking Alfonso for once the WJPF-initiated direction is live.

Showing the current link on the consent page (and on profiles) is also open — it needs the
`NombreURL` profile URL pattern from Alfonso.
