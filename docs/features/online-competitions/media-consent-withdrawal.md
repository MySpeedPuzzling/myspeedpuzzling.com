# Withdrawing the consent to the evidence photos

Built 2026-12-03 (stream `legal-code`, the legal review of the privacy policy, PR #539). The privacy policy says about
online competitions: *"You can withdraw it at any time by writing to us at support@myspeedpuzzling.com; we then delete
your photos."* This is the tool behind that sentence. There is no self-service button: the request arrives by e-mail,
Jan (or Claude on his request) runs it through the internal API.

## What happens

1. **`WithdrawOnlineMediaConsent(competitionId, participantId)`** (under `CompetitionParticipantsLock`) sets
   `competition_participant.online_media_consent_withdrawn_at` - the first moment stays. From then on
   `RegisterOnlineMediaHandler` refuses every new evidence object of the entry (`OnlineMediaConsentWithdrawn` →
   `POST /api/compete/{token}/media` answers `409 media_consent_withdrawn`). The phone's media outbox treats a 4xx
   refusal as "this item can never be taken": it is counted, listed and **erased from the device**
   (`assets/online/media_outbox.js`), so nothing is uploaded later either. The compete page shows no new text for it.
2. **`DeleteOnlineMediaOfParticipant(participantId)`** (handled outside a transaction - it waits for object storage)
   reads every `online_entry_media` row of the entry's online entries (`GetParticipantOnlineMedia::objects()`), deletes
   the objects per store in requests of ≤ 1,000 keys (`OnlineMediaStorage::deleteObjects()`), and the rows of the
   deleted ones through `ForgetOnlineMedia` (a transaction per batch; the completeness checks cascade). The same rules
   as the retention prune: a key the store refuses keeps its row (`failed`), a row of a second store that is not
   configured is left alone (`skipped`), both with a warning; calling again tries them again.
3. Then it reads the entry's rows again (a row made after the first read keeps its object) and lists the entry's own
   key prefixes (`online/<competition>/<round>/<participant>/`, one per round with an
   online entry) in every configured store and deletes any object no remaining row holds (`leftoverObjectsDeleted`):
   an upload whose presigned URL was handed out before the withdrawal and arrived after its row was gone. A listing
   that fails is a warning - the daily orphan sweep (`SweepOnlineMediaOrphans`, objects older than a day without a
   row) gets them later.

Kept: the online entry, its timing events (device, readiness, finish taps - no images), the review's decision and the
official result. Only the photos, the finish bursts, the time-lapse pictures and the time-lapse videos go (venue.md §5: a
withdrawn consent also keeps "Make my time-lapse" off - `wantsOnlineTimelapse()` - and refuses every chunk). The videos'
rows go first (`ForgetOnlineTimelapseVideos`), then their MP4s with the other media; a video being made at that moment
is never kept - the worker's record finds its row gone and deletes the uploaded file.

**Time-lapse only** (`DeleteOnlineMediaOfParticipant(participantId, timelapseOnly: true)`): the same steps for the
`timelapse_chunk` and `timelapse_video` rows alone (every round of the participant), leftovers only `….mjpeg` / `….mp4` -
dispatched when the person switches "Make my time-lapse" off
after it was on, and by account deletion for every entry that stays. Nothing found = no store asked. Live video was never stored (it is only relayed).

## Scope and finding the entry

- Per **competition entry** (`competition_participant`): the consent is asked per event on the compete page, so a later
  event asks again and is not affected.
- By **player**: the `DELETE` records the withdrawal on **every** entry linked to the account - also one whose online
  round has not started yet (no photo so far; its phone's later uploads are refused) - and on removed entries that hold
  photos, then deletes the photos. Answer: `consentRecorded` (entries recorded) + the deletion counts of the entries
  with an online entry. The `GET` lists the entries with an online entry and says `consentWouldBeRecordedOn`.
- A person who competed through a personal link without an account (or whose account is deleted - the rows stay,
  unlinked): find the participant id in `GET /internal-api/competitions/{id}/online-links` by name.
- Account deletion: the photos of the self-added entries it empties (no official results - participant-linking.md §11)
  go right after the deletion commits (`DeletePlayerHandler` dispatches `DeleteOnlineMediaOfParticipant` per emptied
  entry with `DispatchAfterCurrentBusStamp`; a store failure never stops the deletion - what fails goes with the
  retention prune). Entries the organiser made or holding official results keep their photos until the retention ends
  or until this tool deletes them - all but the time-lapse pictures and videos, which go after the commit (time-lapse only, above); whether the deletion should take those too is an open decision
  (`docs/features/account-deletion.md`).

## Internal API

`GET|DELETE /internal-api/competition-participants/{participantId}/online-media` and
`GET|DELETE /internal-api/players/{playerId}/online-media` - see `docs/features/internal-api.md` §"Online-competition
photos: withdrawn consent". On production: `GET` first, show Jan the scope (entries, rounds, counts), `DELETE` only
after his OK in chat (`~/.claude/rules/destructive-actions.md`).

## Files

- `Entity/CompetitionParticipant` (`onlineMediaConsentWithdrawnAt`, `withdrawOnlineMediaConsent()`), migration
  `Version20261203093400`
- `Message/WithdrawOnlineMediaConsent`, `Message/DeleteOnlineMediaOfParticipant`, `Message/ForgetOnlineMedia` + handlers,
  `Exceptions/OnlineMediaConsentWithdrawn`, `Query/GetParticipantOnlineMedia`, `Results/{ParticipantOnlineMedia,
  ParticipantOnlineMediaRound,DeletedParticipantOnlineMedia}`, `Services/OnlineRounds/OnlineMediaConsentWithdrawal`
- `Controller/InternalApi/{Get,Delete}{Participant,Player}OnlineMediaController`
- Tests: `tests/MessageHandler/DeleteOnlineMediaOfParticipantHandlerTest`,
  `tests/Controller/InternalApi/OnlineMediaConsentInternalApiTest`

## Open

- No admin button on the web: the internal API is the tool (requests come by e-mail). An "Delete this person's photos"
  action on the review page would need texts in 6 locales - add it if requests become frequent.
- A periodic photo the phone already took while the withdrawal was recorded mid-round is erased from the phone, not
  uploaded; the page keeps taking photos locally (and dropping them) until the round ends - acceptable for a
  withdrawal that comes by e-mail, normally after the event.
