<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One time-lapse video to render (venue.md §5), as ClaimOnlineTimelapseRenderHandler took it: where the MP4 goes (the own
 * bucket, `objectKey` - the same key on every attempt, so a retry overwrites), the run's chunks in the order they were
 * taken (each with its frames' manifest), and what the video shows besides the pictures.
 */
final readonly class OnlineTimelapseRenderJob
{
    /**
     * @param list<array{store: OnlineMediaStore, key: string, manifest: list<array{offset: int, length: int, captureMs: int|float}>}> $chunks
     */
    public function __construct(
        public string $videoId,
        public string $objectKey,
        public int $runStartedAtMs,
        // The finish on the round clock (epoch ms) - null when there is none (time-up, unfinished)
        public null|int $finishedAtMs,
        // Event · round
        public string $caption,
        // The event's logo in the site's own bucket (Competition::$logo, else its series') - null: ours alone
        public null|string $eventLogo,
        public array $chunks,
    ) {
    }

    public function finalMs(): null|int
    {
        return $this->finishedAtMs === null ? null : max(0, $this->finishedAtMs - $this->runStartedAtMs);
    }
}
