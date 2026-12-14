<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Record a pairing the player confirmed on our consent page; WJPF has just redeemed their single-use code.
 *
 * No outbound call is involved: WJPF already knows its own IdJugador, and by redeeming the code it has told us which
 * player it belongs to.
 */
readonly final class PairPlayerWithWjpf
{
    public function __construct(
        public string $playerId,
        /** Their `IdJugador`. */
        public string $wjpfId,
        /** Their `NombreURL`, when they send it. */
        public null|string $wjpfNameUrl,
    ) {
    }
}
