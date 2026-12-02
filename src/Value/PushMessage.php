<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One push as the phone shows it, already in the reader's language. `path` is a path on our site (the shells refuse
 * anything else), `threadId` groups and collapses pushes about the same thing (a conversation's messages replace each
 * other on the lock screen).
 */
readonly final class PushMessage
{
    public function __construct(
        public PushCategory $category,
        public string $title,
        public string $body,
        public string $path,
        public string $threadId,
    ) {
    }

    public function tab(): string
    {
        return $this->category->tab();
    }
}
