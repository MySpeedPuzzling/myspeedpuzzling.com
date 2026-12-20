<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * "Their phone has played in this round" - whether a round entry (`competition_participant_round`) holds an online entry.
 * The online venue's one rule for it: who came already (GetVenueNameCandidates) and, through
 * OnlineEntryRepository::hasOnlineEntry(), who may still be paired, replaced or taken out again. A kind of online entry that
 * must not count there is left out here, and nowhere else.
 */
final readonly class HasOnlineEntry
{
    /**
     * @param string $entryId SQL for the id of the `competition_participant_round`
     */
    public static function condition(string $entryId): string
    {
        return "EXISTS (SELECT 1 FROM online_entry WHERE online_entry.entry_id = {$entryId})";
    }
}
