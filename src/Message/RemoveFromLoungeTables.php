<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Takes people out of lounge tables' video rooms (F3, venue-parts.md §4 "As built: F3") - on the `async` transport: a
 * tidy runs inside whichever page's venue read comes first, and up to 25 × 8 RealtimeKit calls must never wait in a
 * phone's request. The handler dispatches RemoveFromLiveVideo per table (a RealtimeKit call per member). Until it ran, a
 * person no longer seated is already out of every page's voices and of the table's key (LoungeTables, the read rule) -
 * this only ends a connection a page did not end itself.
 */
readonly final class RemoveFromLoungeTables implements HandledOutsideTransaction
{
    public function __construct(
        public string $competitionId,
        /** @var array<string, list<string>> table id => participant ids who left it */
        public array $participantsByTable = [],
        /** @var list<string> tables closed - everybody in their room */
        public array $closedTables = [],
        /** @var array<string, list<string>> table id => host identities (`h:…`) who left it */
        public array $hostsByTable = [],
    ) {
    }
}
