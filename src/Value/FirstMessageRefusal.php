<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a first message to somebody cannot be sent (docs/features/marketplace/02-messaging.md "A first message that cannot
 * be sent"). WaitingForAnswer also stands for a request that was ignored, and for a writer who was blocked: they must
 * not be able to tell.
 */
enum FirstMessageRefusal
{
    case TheyWroteFirst;
    case WaitingForAnswer;
    case Paused;
    case DirectMessagesOff;
    case Empty;
    case OfferGone;
    case PlayerGone;
    case NotReserved;
    case Failed;

    /**
     * @param bool $sent words were typed: they go along to the conversation, where a request has no field before "Accept"
     */
    public function text(bool $sent): string
    {
        return match ($this) {
            self::TheyWroteFirst => $sent ? 'messaging.refused.they_wrote_first_sent' : 'messaging.refused.they_wrote_first',
            self::WaitingForAnswer => 'messaging.refused.waiting_for_answer',
            self::Paused => 'messaging.refused.paused',
            self::DirectMessagesOff => 'messaging.direct_messages_disabled',
            self::Empty => 'messaging.message_empty',
            self::OfferGone => 'messaging.refused.offer_gone',
            self::PlayerGone => 'messaging.refused.player_gone',
            self::NotReserved => 'messaging.refused.not_reserved',
            self::Failed => 'messaging.send_failed',
        };
    }

    /**
     * There is still somebody to write to: the form stays open with what was typed. Otherwise only the words stay, to copy
     */
    public function keepsTheForm(): bool
    {
        return match ($this) {
            self::OfferGone, self::PlayerGone, self::NotReserved => false,
            default => true,
        };
    }

    /**
     * Nothing went wrong, the two have a conversation to go on with
     */
    public function hasConversation(): bool
    {
        return $this === self::TheyWroteFirst || $this === self::WaitingForAnswer;
    }
}
