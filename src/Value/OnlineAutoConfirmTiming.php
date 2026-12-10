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
    // How long after a tap reached the server its AutoConfirmOnlineFinish is handled: the undo window plus a wide margin
    // for an undo still in a phone's outbox on bad Wi-Fi (a confirmed result is never undone automatically - the review
    // corrects it), so an undo up to ~20 s late still counts
    public const int DELAY_MS = 30_000;
}
