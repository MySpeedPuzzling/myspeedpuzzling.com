<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;

/**
 * The time-lapse video of one run of an online entry (docs/features/online-competitions/venue.md §5 "As built: G, pull
 * request 2") - one row per entry and run (the unique key: a retry, a second trigger or a second worker never makes a
 * second video). Its id is the MP4's media id and names its object (`online/…/<id>.mp4`), so every attempt writes the
 * same key.
 * - `rendering`: a worker took it at `claimedAt` (ClaimOnlineTimelapseRender); a claim older than STALE_AFTER_SECONDS
 *   (the worker died in a deploy) is taken again, at most MAX_ATTEMPTS times in all;
 * - `ready`: the MP4 is `media` (an OnlineEntryMedia of the kind `timelapse_video`, pruned after 30 days - the row goes
 *   with it, ON DELETE CASCADE);
 * - `failed`: `failure` says why (OnlineTimelapseRenderFailed's short reason) - never retried forever.
 * `sharedAt`: the owner lets others watch it (null = only the owner, the default - venue.md §7); downloading stays the
 * owner's.
 */
#[Entity]
#[UniqueConstraint(name: 'online_timelapse_video_run', columns: ['online_entry_id', 'run_started_at_ms'])]
class OnlineTimelapseVideo
{
    public const int MAX_ATTEMPTS = 2;
    // Far above a render's ffmpeg timeout (OnlineTimelapseRenderer::FFMPEG_TIMEOUT_SECONDS) plus the downloads
    public const int STALE_AFTER_SECONDS = 1_800;

    #[Column(length: 16, enumType: OnlineTimelapseVideoStatus::class)]
    public OnlineTimelapseVideoStatus $status = OnlineTimelapseVideoStatus::Rendering;

    #[Column]
    public int $attempts = 1;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $finishedAt = null;

    #[Column(length: 32, nullable: true)]
    public null|string $failure = null;

    #[OneToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|OnlineEntryMedia $media = null;

    #[Column(nullable: true)]
    public null|int $frames = null;

    #[Column(nullable: true)]
    public null|int $durationMs = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $sharedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineEntry $onlineEntry,
        // The round clock's start the chunks were taken in (OnlineEntryMedia::$runStartedAtMs)
        #[Immutable]
        #[Column(type: Types::BIGINT)]
        public int $runStartedAtMs,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $claimedAt,
    ) {
    }

    /**
     * May a worker take it (again) now: a claim gone stale or a failure, while attempts are left
     */
    public function mayBeTakenAgain(DateTimeImmutable $now): bool
    {
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        return $this->status === OnlineTimelapseVideoStatus::Failed
            || ($this->status === OnlineTimelapseVideoStatus::Rendering && $this->claimedAt < $now->modify(sprintf('-%d seconds', self::STALE_AFTER_SECONDS)));
    }

    public function isStuck(DateTimeImmutable $now): bool
    {
        return $this->status === OnlineTimelapseVideoStatus::Rendering
            && $this->claimedAt < $now->modify(sprintf('-%d seconds', self::STALE_AFTER_SECONDS));
    }

    public function takeAgain(DateTimeImmutable $now): void
    {
        $this->status = OnlineTimelapseVideoStatus::Rendering;
        $this->attempts++;
        $this->claimedAt = $now;
        $this->failure = null;
        $this->finishedAt = null;
    }

    public function markReady(OnlineEntryMedia $media, DateTimeImmutable $now, int $frames, int $durationMs): void
    {
        $this->status = OnlineTimelapseVideoStatus::Ready;
        $this->media = $media;
        $this->finishedAt = $now;
        $this->frames = $frames;
        $this->durationMs = $durationMs;
        $this->failure = null;
    }

    public function markFailed(string $reason, DateTimeImmutable $now): void
    {
        $this->status = OnlineTimelapseVideoStatus::Failed;
        $this->failure = mb_substr($reason, 0, 32);
        $this->finishedAt = $now;
    }

    /**
     * The owner's "Others can watch it" (venue.md §7) - the first moment stays while it is on
     */
    public function share(bool $shared, DateTimeImmutable $now): void
    {
        $this->sharedAt = $shared ? $this->sharedAt ?? $now : null;
    }

    public function isReady(): bool
    {
        return $this->status === OnlineTimelapseVideoStatus::Ready && $this->media !== null;
    }
}
