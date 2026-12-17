<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;

/**
 * The name RealtimeKit shows every device in a room (docs/features/online-competitions/venue.md §7: "a private player's
 * name and picture are masked before the provider gets them") - the room is the same for everybody, so a private
 * player is masked for everybody, the way results show them. No picture is ever sent.
 */
final readonly class LiveVideoNames
{
    public const string HIDDEN_PUZZLER = 'Hidden Puzzler';
    public const string PUZZLER = 'Puzzler';
    public const string HOST = 'Host';
    public const string VIEWER = 'Viewer';
    public const int MAX_LENGTH = 60;

    public static function participant(CompetitionParticipant $participant): string
    {
        if ($participant->player?->isPrivate === true) {
            return self::HIDDEN_PUZZLER;
        }

        return self::clean($participant->name, self::PUZZLER);
    }

    public static function host(null|string $displayName, bool $isPrivate): string
    {
        return $isPrivate ? self::HOST : self::clean($displayName ?? '', self::HOST);
    }

    private static function clean(string $name, string $fallback): string
    {
        $name = trim($name);

        return $name === '' ? $fallback : mb_substr($name, 0, self::MAX_LENGTH);
    }
}
