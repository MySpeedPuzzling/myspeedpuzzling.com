<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The `customParticipantId` everybody in a RealtimeKit room sees (docs/features/online-competitions/venue.md §2.3) -
 * never a player's id:
 * - `p:{participantId}` a participant of the event - every device of theirs (one participant per person and room);
 * - `h:{random}` a moderator or host (LiveVideoHost::$publicId);
 * - `s:{random}` a hidden viewer of the public watch page.
 * assets/online/realtimekit_session.js reads them the same way.
 */
final readonly class LiveVideoIdentity
{
    public const string PARTICIPANT_PREFIX = 'p:';
    public const string HOST_PREFIX = 'h:';
    public const string VIEWER_PREFIX = 's:';

    public static function participant(string $participantId): string
    {
        return self::PARTICIPANT_PREFIX . strtolower($participantId);
    }

    public static function host(string $publicId): string
    {
        return self::HOST_PREFIX . $publicId;
    }

    public static function viewer(string $random): string
    {
        return self::VIEWER_PREFIX . $random;
    }

    public static function isHost(string $identity): bool
    {
        return str_starts_with($identity, self::HOST_PREFIX);
    }

    public static function isViewer(string $identity): bool
    {
        return str_starts_with($identity, self::VIEWER_PREFIX);
    }
}
