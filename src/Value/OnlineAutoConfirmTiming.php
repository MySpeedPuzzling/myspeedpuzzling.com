<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The timing of the automatic confirmation (docs/features/online-competitions/join-link.md §3.2) - shared by the
 * confirmation itself (Services\OnlineRounds\OnlineAutoConfirmation), the events that queue it and the round-end safety
 * net.
 */
final class OnlineAutoConfirmTiming
{
    // compete_flow.js UNDO_WINDOW_MS - "I tapped by mistake" is offered this long after the tap
    public const int UNDO_WINDOW_MS = 10_000;
    // How long after a tap its AutoConfirmOnlineFinish is handled: the undo window and a margin for the undo's way here
    public const int DELAY_MS = 12_000;
}
