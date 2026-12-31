<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantImport\Plan;

use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;

/**
 * What ParticipantImportApplier writes - made by the import's planner (ParticipantImportPlan::$operations) or the
 * participants sheet's (SheetChangesPlanner), opaque to everybody else.
 *
 * The import references new participants by "new:<row number>", new teams by "n:<round id>:<team name key>" and
 * existing teams by "t:<team id>": nothing there is generated at plan time, so the same file on the same data plans the
 * same. The sheet's new rows come with the page's own ids (`id`, keys "new:<id>" / "n:<id>"), so a change set sent
 * twice can never create anything twice.
 *
 * The optional keys exist for the sheet only - the import never sets them, so its writes stay as they were:
 * `id` / `source` of a new participant, `reserve` (a new participant of an event managing registration holds a spot -
 * reserved, registered now), `disconnect` (the player link cleared), `organizerNote` (present = set to that value, null
 * clears), `leaveWaitlist` (a restored row of an event that does not manage registration), `id` of a new team,
 * `notThem` (the cleared link is the organiser's "Not this person", participant-linking.md D11), `givesUpPaid` (removed or
 * unlinked by the claim of its own player, who said yes to losing what they paid - registration.md) and `declinedRequests`
 * (link requests the organiser declined, §5.3). `email` (present = set to that address, null clears) is the import's too
 * (its Email column) and the sheet's (participant-linking.md §7.1, §7.3). `ownAnswers` the sheet's corrected answers to the
 * organiser's own questions by question id, an empty one takes it away (registration.md "Own questions").
 *
 * Divisions (shared-puzzles-and-divisions.md §3) - both planners, only for rounds that use divisions, so nothing changes
 * for an event without them: `entryDivisions` a solo entry's own (an existing entry by `entryId`, one these operations
 * create by `participantKey` + `roundId`), `teamDivisions` a pair's/team's (team key "t:…" / "n:…"); `division` null =
 * none.
 */
readonly final class ParticipantImportOperations
{
    /**
     * @param list<array{key: string, name: string, country: null|string, externalId: null|string, connectPlayerId: null|string, markAsImported: bool, restore: bool, softDelete: bool, changed: bool, id?: string, source?: string, reserve?: bool, disconnect?: bool, notThem?: bool, givesUpPaid?: bool, organizerNote?: null|string, email?: null|string, phone?: null|string, nameHidden?: bool, ownAnswers?: array<string, RegistrationOwnAnswer>, leaveWaitlist?: bool}> $participants
     *        created (key "new:…") or changed (key = participant id) participants; values are the state after the write,
     *        `changed` = a value the organiser sees changes (not only markAsImported())
     * @param list<array{key: string, roundId: string, name: null|string, id?: string}> $newTeams
     * @param list<array{participantKey: string, roundId: string, team: null|string}> $newEntries
     * @param list<array{entryId: string, team: null|string}> $entryTeams an existing entry gets another team (null = none)
     * @param list<string> $deletedEntries entry ids (full sync, a person taken out of a round in the sheet)
     * @param list<string> $deletedTeams team ids (full sync - teams the import empties; the sheet's deleted pairs/teams)
     * @param list<array{teamId: string, name: null|string}> $renamedTeams existing teams with another name (the sheet)
     * @param list<string> $declinedRequests ids of pending link requests the organiser declined (the sheet)
     * @param list<array{entryId?: string, participantKey?: string, roundId: string, division: null|string}> $entryDivisions
     * @param list<array{team: string, division: null|string}> $teamDivisions
     * @param list<array{entryId: string, from: string, to: string}> $movedEntries places in rounds that have begun, going
     *        along to the name whose claim the organiser approved (the sheet, RoundsGoingAlong) - by participant ids
     * @param list<string> $declinedWishes ids of those asked for on a free place whom the organiser did not add (the sheet)
     * @param list<array{wishId: string, participantKey: string}> $addedWishes and who was put in for the others
     */
    public function __construct(
        public array $participants = [],
        public array $newTeams = [],
        public array $newEntries = [],
        public array $entryTeams = [],
        public array $deletedEntries = [],
        public array $deletedTeams = [],
        public int $added = 0,
        public int $updated = 0,
        public int $unchanged = 0,
        public int $softDeleted = 0,
        public int $restored = 0,
        public int $removed = 0,
        public array $renamedTeams = [],
        public array $declinedRequests = [],
        public array $entryDivisions = [],
        public array $teamDivisions = [],
        public array $movedEntries = [],
        public array $declinedWishes = [],
        public array $addedWishes = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->participants === []
            && $this->newTeams === []
            && $this->newEntries === []
            && $this->entryTeams === []
            && $this->deletedEntries === []
            && $this->deletedTeams === []
            && $this->renamedTeams === []
            && $this->declinedRequests === []
            && $this->entryDivisions === []
            && $this->teamDivisions === []
            && $this->movedEntries === []
            && $this->declinedWishes === []
            && $this->addedWishes === [];
    }

    /**
     * Nothing the organiser would see: at most self-joined players found on their list become theirs (markAsImported(),
     * bookkeeping - an export imported back does that and nothing else).
     */
    public function changesNothingVisible(): bool
    {
        foreach ($this->participants as $participant) {
            if ($participant['changed']) {
                return false;
            }
        }

        return $this->newTeams === []
            && $this->newEntries === []
            && $this->entryTeams === []
            && $this->deletedEntries === []
            && $this->deletedTeams === []
            && $this->renamedTeams === []
            && $this->declinedRequests === []
            && $this->entryDivisions === []
            && $this->teamDivisions === []
            && $this->movedEntries === []
            && $this->declinedWishes === []
            && $this->addedWishes === [];
    }
}
