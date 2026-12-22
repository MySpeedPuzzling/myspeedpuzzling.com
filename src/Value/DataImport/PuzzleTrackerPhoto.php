<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/**
 * A photo the player uploaded to Puzzle Tracker, as its exports link to it (docs/features/data-import/photos.md) - never one
 * of the app's catalogue pictures, which live at another address (`storage.googleapis.com/…/puzzle-images/…`).
 *
 * **The link carries its own key** (`token`): whoever has it sees the photo. It is never logged, shown or put into an
 * exception - a parameter that carries it is a #[\SensitiveParameter], so no stack trace holds it either. What is requested is built here from the checked parts - one host, one bucket, one kind of path.
 */
readonly final class PuzzleTrackerPhoto
{
    public const string HOST = 'firebasestorage.googleapis.com';

    /** For SQL too: which rows link to a photo of the player's own (Postgres `~`: no look-around; no counts like {1,250} - they made it cost half a millisecond a row) */
    public const string PATTERN = '^https://firebasestorage[.]googleapis[.]com(:443)?/v0/b/puzzletracker-96482[.]appspot[.]com/o/user%2F[A-Za-z0-9]+%2Fimage%2F[A-Za-z0-9._-]+[?][A-Za-z0-9=&_.-]+$';

    private function __construct(
        public string $url,
    ) {
    }

    public static function tryFrom(#[\SensitiveParameter] string $link): null|self
    {
        if (preg_match('~' . self::PATTERN . '~D', $link) !== 1) {
            return null;
        }

        return new self(str_replace(self::HOST . ':443/', self::HOST . '/', $link));
    }

    /** The same photo is stored once on a result, however often it is brought (AddPhotoToResult) */
    public function token(): string
    {
        return md5($this->url);
    }
}
