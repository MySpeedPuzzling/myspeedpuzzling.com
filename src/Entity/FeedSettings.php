<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;

/**
 * The player's Customize feed (docs/features/home-feed/phase-2-feed.md "Chips and settings"), one row per player,
 * written on the first change - no row = every default (the PushSettings precedent). Changes only through the named
 * methods; `settingsVersion` moves only with what the player changed in Customize (Home reloads its held list when it
 * differs after a sheet closed), never with the seen mark or a dismissed card.
 */
#[Entity]
class FeedSettings
{
    public const int MAX_HIDDEN_PLAYERS = 500;
    public const int MAX_DISMISSED = 200;
    public const int DISMISSED_KEPT_DAYS = 8;

    /**
     * @param array<string, bool> $kinds FeedCardKind value => on; a kind missing here is at its default (not yet asked)
     * @param null|list<string> $pieceBuckets FeedPieceBucket values; null = every bucket
     * @param list<string> $hiddenPlayerIds muted in the feed only - never a block
     * @param array<string, string> $dismissedBeaten feed_event id => when dismissed (Y-m-d H:i:s)
     */
    public function __construct(
        #[Id]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 20, options: ['default' => 'everyone'])]
        public FeedFinishesFrom $finishesFrom = FeedFinishesFrom::Everyone,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $kinds = [],
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
        public null|array $pieceBuckets = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $hiddenPlayerIds = [],
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $dismissedBeaten = [],
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $seenUntilAt = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => 0])]
        public int $settingsVersion = 0,
        // The chip Home opens on (Jan 2026-12-09: "remember it any time I come back") - null = All
        #[Column(length: 20, nullable: true)]
        public null|FeedChip $lastChip = null,
        // "Reactions to my results" (docs/features/home-feed/phase-3-reactions-share.md "Settings"): the bell and push of
        // ResultReactions - Edit profile's switch, not a Customize feed setting, so it never moves settingsVersion
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $notifyReactions = true,
        // "Comments on my results" and "Replies to my comments" (docs/features/home-feed/phase-4-comments.md
        // "Settings"): the bell and push of ResultComments / ResultCommentReplies - Edit profile's switches
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $notifyComments = true,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $notifyCommentReplies = true,
        // "Answers to my questions" (docs/features/home-feed/phase-5-puzzle-qa.md): the bell row and push of answers
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $notifyQuestionAnswers = true,
        // "New times from puzzlers I follow" (docs/features/notifications.md "Settings"): the bell row and push of
        // SubscribedPlayerAddedTime - Home's Following feed is not touched
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => true])]
        public bool $notifyFollowedTimes = true,
    ) {
    }

    public function changeFinishesFrom(FeedFinishesFrom $finishesFrom, DateTimeImmutable $now): void
    {
        $this->finishesFrom = $finishesFrom;
        $this->changed($now);
    }

    public function switchKind(FeedCardKind $kind, bool $on, DateTimeImmutable $now): void
    {
        $this->kinds = [...$this->kinds, $kind->value => $on];
        $this->changed($now);
    }

    /**
     * @param list<FeedPieceBucket> $buckets
     */
    public function changePieceBuckets(array $buckets, DateTimeImmutable $now): void
    {
        $values = array_map(static fn (FeedPieceBucket $bucket): string => $bucket->value, $buckets);
        sort($values);

        // Every bucket (or none, which would empty the feed) = no filter
        $this->pieceBuckets = count($values) === count(FeedPieceBucket::cases()) || $values === [] ? null : array_values(array_unique($values));
        $this->changed($now);
    }

    public function hidePlayer(string $playerId, DateTimeImmutable $now): void
    {
        $playerId = strtolower($playerId);

        if (in_array($playerId, $this->hiddenPlayerIds, true) === false) {
            $this->hiddenPlayerIds = array_slice([...$this->hiddenPlayerIds, $playerId], -self::MAX_HIDDEN_PLAYERS);
        }

        $this->changed($now);
    }

    public function showPlayer(string $playerId, DateTimeImmutable $now): void
    {
        $playerId = strtolower($playerId);
        $this->hiddenPlayerIds = array_values(array_filter(
            $this->hiddenPlayerIds,
            static fn (string $id): bool => $id !== $playerId,
        ));
        $this->changed($now);
    }

    /**
     * The chip the player last picked: Home opens on it. Not a Customize change - `settingsVersion` stays, so the
     * apps' held list is not reloaded for it
     */
    public function rememberChip(FeedChip $chip, DateTimeImmutable $now): void
    {
        $this->lastChip = $chip === FeedChip::All ? null : $chip;
        $this->updatedAt = $now;
    }

    public function reset(DateTimeImmutable $now): void
    {
        $this->finishesFrom = FeedFinishesFrom::Everyone;
        // Beat your time and being asked about puzzles are notification switches too (Edit profile shows them, "Stop
        // showing these" / "Stop asking me?" set them): a reset never turns bell rows and pushes back on
        // (docs/features/home-feed/phase-5-puzzle-qa.md D-reset). A value no longer a kind goes with the reset
        $this->kinds = array_filter(
            $this->kinds,
            static fn (string $kind): bool => FeedCardKind::tryFrom($kind)?->isNotificationSwitch() === true,
            ARRAY_FILTER_USE_KEY,
        );
        $this->pieceBuckets = null;
        $this->changed($now);
    }

    /**
     * One "Someone was faster than you" card gone - the list is bounded and forgets entries older than 8 days (the card
     * only looks 7 days back)
     */
    public function dismissBeaten(string $feedEventId, DateTimeImmutable $now): void
    {
        $limit = $now->modify('-' . self::DISMISSED_KEPT_DAYS . ' days')->format('Y-m-d H:i:s');
        $kept = array_filter($this->dismissedBeaten, static fn (string $at): bool => $at >= $limit);
        $kept[strtolower($feedEventId)] = $now->format('Y-m-d H:i:s');

        $this->dismissedBeaten = array_slice($kept, -self::MAX_DISMISSED, preserve_keys: true);
        $this->updatedAt = $now;
    }

    /**
     * The newest card the player saw on Home - only ever forward
     */
    public function sawUntil(DateTimeImmutable $occurredAt, DateTimeImmutable $now): bool
    {
        if ($this->seenUntilAt !== null && $occurredAt <= $this->seenUntilAt) {
            return false;
        }

        $this->seenUntilAt = $occurredAt;
        $this->updatedAt = $now;

        return true;
    }

    public function changeNotifyReactions(bool $on, DateTimeImmutable $now): void
    {
        $this->notifyReactions = $on;
        $this->updatedAt = $now;
    }

    public function changeNotifyComments(bool $on, DateTimeImmutable $now): void
    {
        $this->notifyComments = $on;
        $this->updatedAt = $now;
    }

    public function changeNotifyCommentReplies(bool $on, DateTimeImmutable $now): void
    {
        $this->notifyCommentReplies = $on;
        $this->updatedAt = $now;
    }

    public function changeNotifyQuestionAnswers(bool $on, DateTimeImmutable $now): void
    {
        $this->notifyQuestionAnswers = $on;
        $this->updatedAt = $now;
    }

    public function changeNotifyFollowedTimes(bool $on, DateTimeImmutable $now): void
    {
        $this->notifyFollowedTimes = $on;
        $this->updatedAt = $now;
    }

    public function isKindOn(FeedCardKind $kind, bool $rankingOptedOut): bool
    {
        $stored = $this->kinds[$kind->value] ?? null;

        return is_bool($stored) ? $stored : $kind->enabledByDefault($rankingOptedOut);
    }

    /**
     * @return list<string>
     */
    public function dismissedBeatenIds(): array
    {
        return array_map('strval', array_keys($this->dismissedBeaten));
    }

    private function changed(DateTimeImmutable $now): void
    {
        $this->settingsVersion++;
        $this->updatedAt = $now;
    }
}
