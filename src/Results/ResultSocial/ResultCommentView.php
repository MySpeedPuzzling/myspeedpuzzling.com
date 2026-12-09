<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * One comment of a thread as one viewer sees it (GetResultComments, docs/features/home-feed/phase-4-comments.md "The
 * thread"). A masked author ("Hidden Puzzler") carries no id, name, code, avatar or country. A tombstone - "Comment
 * deleted" / "Hidden comment" kept so its replies keep their context - carries no author and no text.
 */
readonly final class ResultCommentView
{
    public const string LIVE = 'live';
    public const string DELETED = 'deleted';
    public const string HIDDEN = 'hidden';

    /**
     * @param list<ResultCommentView> $replies
     */
    public function __construct(
        public string $id,
        public null|string $parentId,
        public string $state,
        public null|string $authorId,
        public null|string $authorName,
        public null|string $authorCode,
        public null|string $authorAvatar,
        public null|string $authorCountry,
        public bool $authorMasked,
        public null|string $content,
        public DateTimeImmutable $createdAt,
        public null|DateTimeImmutable $editedAt,
        // The viewer wrote it (the shadow rule shows a shadowed comment to its author only)
        public bool $isOwn,
        public array $replies = [],
    ) {
    }

    public function isLive(): bool
    {
        return $this->state === self::LIVE;
    }

    public function authorDisplayName(): null|string
    {
        if ($this->authorMasked || $this->authorCode === null) {
            return null;
        }

        return PlayerDisplayName::of($this->authorName, $this->authorCode);
    }

    public function isEditableBy(null|string $viewerId, DateTimeImmutable $now): bool
    {
        return $this->isOwn
            && $viewerId !== null
            && $this->isLive()
            && $now < $this->createdAt->modify('+15 minutes');
    }

    /**
     * @param list<ResultCommentView> $replies
     */
    public function withReplies(array $replies): self
    {
        return new self(
            $this->id,
            $this->parentId,
            $this->state,
            $this->authorId,
            $this->authorName,
            $this->authorCode,
            $this->authorAvatar,
            $this->authorCountry,
            $this->authorMasked,
            $this->content,
            $this->createdAt,
            $this->editedAt,
            $this->isOwn,
            $replies,
        );
    }
}
