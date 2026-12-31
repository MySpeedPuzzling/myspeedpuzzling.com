<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A card on the phone's lock screen, version 1 of the format both apps and the page know
 * (docs/features/mobile-apps/lock-screen.md "The card"). Every moment is whole milliseconds since 1970.
 */
final readonly class LiveCard implements \JsonSerializable
{
    public const string STOPWATCH = 'stopwatch';
    public const string ROUND = 'round';

    public function __construct(
        public string $id,
        public string $kind,
        public int $rev,
        public string $title,
        public LiveCardSide $left,
        public null|LiveCardSide $right,
        // A bar from the first moment to the second
        public null|int $progressFromMs,
        public null|int $progressToMs,
        public string $button,
        // `open` or `continue`
        public string $action,
        public string $path,
        // The two lines of Android's notification
        public string $lineTitle,
        public string $lineText,
        public null|int $goneAtMs,
        public null|string $note = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'v' => 1,
            'id' => $this->id,
            'kind' => $this->kind,
            'rev' => $this->rev,
            'title' => $this->title,
            'left' => $this->left,
            'right' => $this->right,
            'progress' => $this->progressFromMs !== null && $this->progressToMs !== null
                ? ['fromMs' => $this->progressFromMs, 'toMs' => $this->progressToMs]
                : null,
            'note' => $this->note,
            'button' => $this->button,
            'action' => $this->action,
            'path' => $this->path,
            'line' => ['title' => $this->lineTitle, 'text' => $this->lineText],
            'goneAtMs' => $this->goneAtMs,
        ];
    }
}
