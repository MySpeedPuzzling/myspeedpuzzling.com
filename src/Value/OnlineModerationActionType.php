<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a host did in the lounge - one line of the moderation log (online_moderation_action, venue-parts.md §4
 * "Moderation", "What happened"). Kept 30 days.
 */
enum OnlineModerationActionType: string
{
    case LetSpeak = 'let_speak';
    case LowerHand = 'lower_hand';
    case Mute = 'mute';
    case MuteEveryone = 'mute_everyone';
    case HandsOnly = 'hands_only';
    case HandsFree = 'hands_free';
    case ChatOpen = 'chat_open';
    case ChatSlow = 'chat_slow';
    case ChatClosed = 'chat_closed';
    case CloseLounge = 'close_lounge';
    case ReopenLounge = 'reopen_lounge';
    case DeleteMessage = 'delete_message';
    case KeepMessage = 'keep_message';
    case TakeOut = 'take_out';
    case Ban = 'ban';
    case Reply = 'reply';
    case HostMessage = 'host_message';
    case StopCamera = 'stop_camera';
    case AllowCamera = 'allow_camera';
    case VisitTable = 'visit_table';
    case LeaveTable = 'leave_table';
    case CallTablesBack = 'call_tables_back';
    case CloseTable = 'close_table';
}
