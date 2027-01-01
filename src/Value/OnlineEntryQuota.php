<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one personal link may put into the database and object storage (docs/features/online-competitions/
 * contracts/phase-1.md §6) - every link is treated as a possibly hostile client. A 90-minute round sends a few dozen
 * events, ~200 photos (35 KB periodic ones, every 30 s) and a few finish bursts of 1-2 MB, so the caps are far above
 * any real phone and far below what would hurt.
 */
final readonly class OnlineEntryQuota
{
    // Events of one online entry (a participant in one round) - beyond: refused `too_many_events`
    public const int MAX_EVENTS_PER_ENTRY = 5_000;
    // ... and so many more for `consent.given`: taking an agreement back is never refused for a full entry
    public const int MORE_CONSENTS = 200;
    // One event's `data` as JSON - a `media.uploaded` event's manifest is counted apart (MAX_MANIFEST_FRAMES)
    public const int MAX_EVENT_DATA_BYTES = 2_048;
    // A finish burst is ±5 s at ~10 fps
    public const int MAX_MANIFEST_FRAMES = 300;

    // One evidence object - the presigned upload is signed for exactly the declared size
    public const int MAX_MEDIA_BYTES = 15 * 1024 * 1024;
    // Media rows of one online entry, and the bytes they declared - beyond: refused `media_quota_exceeded`
    public const int MAX_MEDIA_PER_ENTRY = 1_500;
    public const int MAX_MEDIA_BYTES_PER_ENTRY = 500 * 1024 * 1024;
    // Presigned uploads the phone has not reported done (`media.uploaded`) within PENDING_MEDIA_WINDOW_SECONDS - beyond:
    // `too_many_pending_media` (429, the phone comes back later; a store that is down makes every phone ask again and
    // again). What the phone uploaded counts no more, verified or not - the async check never holds a phone up
    public const int MAX_PENDING_MEDIA_PER_ENTRY = 100;
    public const int PENDING_MEDIA_WINDOW_SECONDS = 1_800;
    public const int PENDING_MEDIA_RETRY_AFTER_SECONDS = 60;

    // Time-lapse pictures (venue.md §5) have limits of their own - they never take room from the evidence, nor the
    // evidence from them. One chunk = 20 pictures of 1280 × 720 (~120 KB each, ~2.4 MB); a round of 3.5 hours sends
    // ~210 chunks and ~500 MB. The caps leave room for a busier picture (~200 KB), a Reset and the chunks a page sends
    // shorter (a round's end, a reload): 600 chunks, 1 GiB.
    public const int MAX_TIMELAPSE_CHUNK_BYTES = 8 * 1024 * 1024;
    public const int MAX_TIMELAPSE_CHUNKS_PER_ENTRY = 600;
    public const int MAX_TIMELAPSE_BYTES_PER_ENTRY = 1024 * 1024 * 1024;
    // Presigned chunks not reported done within PENDING_MEDIA_WINDOW_SECONDS - the outbox presigns one at a time
    public const int MAX_PENDING_TIMELAPSE_CHUNKS_PER_ENTRY = 30;
    // Chunks given up and sent again (abandoned rows): they count toward neither the chunks nor the bytes above, so a bad
    // uplink never ends a time-lapse by its cap - but their objects may still have arrived, so they have a cap of their
    // own: about one retry for every chunk of a 3.5-hour round. Worst case per entry: 1 GiB + 200 × 8 MiB.
    public const int MAX_TIMELAPSE_RETRIES_PER_ENTRY = 200;
    // A solve recorded in advance sends chunks of 10 pictures (what never comes back to the device is lost), and a shorter
    // one whenever its page goes away: at most 400 + those. The bytes and the pending ones have the limits above
    public const int MAX_ADVANCE_CHUNKS_PER_RUN = 1_000;
    public const int MAX_ADVANCE_CHUNK_RETRIES_PER_RUN = 400;
}
