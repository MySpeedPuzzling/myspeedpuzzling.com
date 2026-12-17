<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The `customParticipantId` everybody in a RealtimeKit room sees (docs/features/online-competitions/venue.md §2.7) -
 * a number that says nothing, never an id of ours:
 * - `p:{random}` a participant of the event, one per person and event day (LiveVideoMember::$participant, $day) - every
 *   device of theirs in every room of that day;
 * - `h:{random}` a moderator or host, one per player and event (LiveVideoHost::$publicId);
 * - `s:{random}` a hidden viewer of the public watch page.
 * Who a number is, our own read says (OnlinePeople). LiveKit's ids are its own (LiveKitTokens).
 * assets/online/live_session.js reads them the same way.
 */
final readonly class LiveVideoIdentity
{
    public const string PARTICIPANT_PREFIX = 'p:';
    public const string HOST_PREFIX = 'h:';
    public const string VIEWER_PREFIX = 's:';

    public static function newParticipant(): string
    {
        return self::PARTICIPANT_PREFIX . bin2hex(random_bytes(8));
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
