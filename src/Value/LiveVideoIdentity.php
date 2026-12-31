<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The `customParticipantId` everybody in a RealtimeKit room sees (docs/features/online-competitions/venue.md §2.7) -
 * a number that says nothing, never an id of ours:
 * - `p:{random}` a participant of the event, one per person and event day (LiveVideoMember::$participant, $day) - every
 *   device of theirs in every room of that day;
 * - `h:{random}` a moderator or host, one per player and event (LiveVideoHost::$publicId);
 *   `h:{random}call` is the same host in the control room: their microphone there is a call, always heard (call(),
 *   assets/online/host_voices.js);
 * - `s:{random}` a hidden viewer of the public watch page (and of the public stage meeting, the program page);
 * - `l:{random}` a participant who only hears and sees the hosts (OnlineRound::puzzlersOnlyListen()): a hidden viewer of the
 *   hall, one per person and event day, kept beside their `p:` number and never told to anybody - not `s:`, whose people
 *   are nobody's and stay when a meeting is cleared (LiveVideoPeopleRemoval);
 * - `k:{random}` a commentator seat of the Broadcast in the hall (OnlineBroadcastSeat) - never `h:`: the pages play every
 *   `h:` id that is not a call as a stage voice.
 * Who a number is, our own read says (OnlinePeople).
 * assets/online/live_session.js reads them the same way.
 */
final readonly class LiveVideoIdentity
{
    public const string PARTICIPANT_PREFIX = 'p:';
    public const string HOST_PREFIX = 'h:';
    public const string VIEWER_PREFIX = 's:';
    public const string LISTENER_PREFIX = 'l:';
    public const string COMMENTATOR_PREFIX = 'k:';
    // Never the end of a random number (hexadecimal); pages of the release before read it as one more host
    public const string CALL_SUFFIX = 'call';

    public static function newParticipant(): string
    {
        return self::PARTICIPANT_PREFIX . bin2hex(random_bytes(8));
    }

    public static function newListener(): string
    {
        return self::LISTENER_PREFIX . bin2hex(random_bytes(8));
    }

    public static function host(string $publicId): string
    {
        return self::HOST_PREFIX . $publicId;
    }

    /**
     * The host's second id in the hall, for the page that calls (push-to-talk) - the pages tell the two microphones of one
     * host apart by it. Only our server gives it out, only to a host (OnlineVideoTokenController)
     */
    public static function call(string $hostIdentity): string
    {
        return $hostIdentity . self::CALL_SUFFIX;
    }

    public static function viewer(string $random): string
    {
        return self::VIEWER_PREFIX . $random;
    }

    public static function commentator(string $publicId): string
    {
        return self::COMMENTATOR_PREFIX . $publicId;
    }

    public static function isCommentator(string $identity): bool
    {
        return str_starts_with($identity, self::COMMENTATOR_PREFIX);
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
