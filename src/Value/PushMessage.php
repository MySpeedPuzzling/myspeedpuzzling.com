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
        /** Where the tap opens when that is not the category's own tab */
        public null|string $ownTab = null,
    ) {
    }

    public const string OPEN_MARKER = 'pushed';

    /**
     * The same push with the id of its `sent_push` row in the path (`?pushed=<id>`, before any fragment, after any query
     * the path has): the page request a tap opens records the open (PushOpenedSubscriber). The shells compare paths
     * without the query (PushPresentation on iOS, PushNotifications.isOnScreen on Android) and the path configuration's
     * patterns allow any query, so a marked path routes like the bare one.
     */
    public function withOpenMarker(string $sentPushId): self
    {
        $fragment = '';
        $path = $this->path;
        $hash = strpos($path, '#');

        if ($hash !== false) {
            $fragment = substr($path, $hash);
            $path = substr($path, 0, $hash);
        }

        $separator = str_contains($path, '?') ? '&' : '?';

        return new self(
            category: $this->category,
            title: $this->title,
            body: $this->body,
            path: $path . $separator . self::OPEN_MARKER . '=' . rawurlencode($sentPushId) . $fragment,
            threadId: $this->threadId,
            // One that waited in the queue while this version came out has no such property yet: reading it would throw
            ownTab: isset($this->ownTab) ? $this->ownTab : null,
        );
    }

    public function tab(): string
    {
        return $this->ownTab ?? $this->category->tab();
    }
}
