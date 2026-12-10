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
        // The viewer's own live comment inside its 15-minute edit window
        public bool $editable = false,
        // A reply to a reply: the reply it answers, only while the viewer is shown it (null otherwise - nothing hints at
        // a hidden one). Its author's name comes from that view, so masking and blocks apply as everywhere
        public null|ResultCommentView $replyTo = null,
    ) {
    }

    public function withReplyTo(null|ResultCommentView $replyTo): self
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
            $this->replies,
            $this->editable,
            $replyTo,
        );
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
            $this->editable,
            $this->replyTo,
        );
    }
}
