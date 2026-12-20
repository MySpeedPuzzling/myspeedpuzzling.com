<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * "Their phone has played in this round" - whether a round entry (`competition_participant_round`) holds an online entry.
 * The online venue's one rule for it: who came already (GetVenueNameCandidates) and, through
 * OnlineEntryRepository::hasOnlineEntry(), who may still be paired. An entry that exists only for a solve recorded in advance
 * is none here (LiveOnlineEntry): it is the hosts' secret, and neither "clear", "to confirm" nor "refused" may differ by it
 * (venue-parts.md §7). Whether a round entry may *go* is another question - a recording hangs on it:
 * OnlineEntryRepository::ofEntry().
 */
final readonly class HasOnlineEntry
{
    /**
     * @param string $entryId SQL for the id of the `competition_participant_round`
     */
    public static function condition(string $entryId): string
    {
        return "EXISTS (SELECT 1 FROM online_entry WHERE online_entry.entry_id = {$entryId} AND " . LiveOnlineEntry::condition('online_entry') . ')';
    }
}
