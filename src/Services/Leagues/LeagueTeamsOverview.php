<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Query\GetLeagueEntryOverrides;
use SpeedPuzzling\Web\Query\GetLeagueLinkParticipants;
use SpeedPuzzling\Web\Query\GetLeagueTeamLinks;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueLinkParticipant;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueTeamLink;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueTeamsPage;
use SpeedPuzzling\Web\Results\LeagueManage\ParticipantToConfirm;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What the teams page shows around LeagueReader::organiserView() (plan v2 LINK, README "Who is which team"): the links
 * derived on every read (same ticket, same MSP player - the view's LeagueIdentity::teamsOf(), never re-implemented),
 * weeks played per team, the partners not linked yet (LeagueUnlinkedPartners), the pairs with one person, "Needs a
 * look" (conflicts, wrong division, played twice, removed team, make-up results that make up for nothing yet), the
 * entries set by hand (with Undo) and the entries not in the league yet grouped per division for "Add all as new teams".
 *
 * Make-ups follow the handler and the reader: a night is a make-up per (round, division) mapping, and a make-up counts
 * only for an EARLIER week than its own (J15) - the week choices offered are those.
 *
 * Privacy: people are named only from events the viewer may COMPETITION_EDIT (the rounds the reader reads as organiser);
 * a stored link of another event's participant is masked by the one rule both team pages use (maskLinks()). The
 * unlinked entries' names are the reader's (masked through the public gate there).
 *
 * Statements, after the reader: GetLeagueTeamLinks 1 + GetLeagueLinkParticipants 1 (none without an event of the
 * viewer) + GetLeagueEntryOverrides 1 + GetParticipantsToConfirm 1 (only with players who picked their own names); the permissions are the reader's, cached for the request (LeagueTeamsPageBudgetTest).
 */
readonly final class LeagueTeamsOverview
{
    public function __construct(
        private GetLeagueTeamLinks $getLeagueTeamLinks,
        private GetLeagueLinkParticipants $getLeagueLinkParticipants,
        private GetLeagueEntryOverrides $getLeagueEntryOverrides,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueRoundRights $leagueRoundRights,
        private LeagueNamesToConfirm $leagueNamesToConfirm,
    ) {
    }

    /**
     * The one masking rule of the teams page and the team page: a participant is named (and its event) only when the viewer
     * may COMPETITION_EDIT that event or manages its nights in this league (LeagueRoundRights).
     *
     * @param list<LeagueTeamLink> $links
     * @return list<LeagueTeamLink>
     */
    public function maskLinks(array $links, null|string $viewerPlayerId, string $leagueId): array
    {
        return array_map(
            fn (LeagueTeamLink $link): LeagueTeamLink => $viewerPlayerId !== null && $this->leagueRoundRights->mayNamePeopleOf($viewerPlayerId, $leagueId, $link->competitionId) ? $link : $link->masked(),
            $links,
        );
    }

    public function of(LeagueView $view, null|string $viewerPlayerId): LeagueTeamsPage
    {
        // The league's rounds as the view shows them; `own` = read as organiser (the viewer may work with its
        // results); `weekPosition` = the position of the week it is a make-up in (else its first week)
        /** @var array<string, array{weekId: string, weekPosition: int, competitionId: string, divisionIds: list<null|string>, makeUpDivisionIds: list<null|string>, own: bool}> $rounds */
        $rounds = [];

        foreach ($view->weeks as $week) {
            foreach ($week->rounds as $round) {
                $known = $rounds[$round->roundId] ?? null;

                if ($known !== null && ($known['makeUpDivisionIds'] !== [] || $round->makeUpDivisionIds === [])) {
                    continue;
                }

                $rounds[$round->roundId] = [
                    'weekId' => $week->id,
                    'weekPosition' => $week->position,
                    'competitionId' => $round->competitionId,
                    'divisionIds' => $round->divisionIds !== [] ? $round->divisionIds : [$round->divisionId],
                    'makeUpDivisionIds' => $round->makeUpDivisionIds,
                    'own' => $round->readAsOrganiser,
                ];
            }
        }

        $ownCompetitions = array_values(array_unique(array_column(array_filter($rounds, static fn (array $round): bool => $round['own']), 'competitionId')));
        $participants = $this->getLeagueLinkParticipants->ofCompetitions($ownCompetitions, array_keys($rounds));
        // A league manager works with who plays the league's nights - the rest of the event's list is its organisers'
        $participants = array_filter($participants, fn (LeagueLinkParticipant $participant): bool => $participant->entries !== [] || $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $participant->competitionId));

        /** @var array<string, list<string>> $peopleOfEntry entry ref => participant ids (events the viewer manages) */
        $peopleOfEntry = [];
        /** @var array<string, array{roundId: string, recorded: bool}> $entries */
        $entries = [];

        foreach ($participants as $participant) {
            foreach ($participant->entries as $ref => $entry) {
                $peopleOfEntry[$ref][] = $participant->participantId;
                $entries[$ref] = $entry;
            }
        }

        $identity = $view->identity ?? new LeagueIdentity([], [], [], [], []);
        $names = static fn (array $participantIds): array => array_values(array_filter(array_map(static fn (string $id): string => $participants[$id]->name ?? '', $participantIds), static fn (string $name): bool => $name !== ''));
        $divisionOf = static fn (null|string $entrantId): null|string => $entrantId !== null ? $view->teams[$entrantId]->divisionId ?? null : null;
        // The weeks a make-up of a round may count for (earlier than its own), only when it is a make-up for the division
        $earlierWeeks = static function (null|array $round, null|string $divisionId, bool $anyDivision = false) use ($view): array {
            if ($round === null || $round['makeUpDivisionIds'] === []) {
                return [];
            }

            if ($anyDivision === false && self::isMakeUpFor($round['makeUpDivisionIds'], $divisionId) === false) {
                return [];
            }

            $weeks = [];

            foreach ($view->weeks as $week) {
                if ($week->position < $round['weekPosition']) {
                    $weeks[] = $week->id;
                }
            }

            return $weeks;
        };

        // Stored links: a participant of an event the viewer does not manage is masked
        $storedLinks = [];

        foreach ($this->maskLinks($this->getLeagueTeamLinks->ofLeague($view->leagueId), $viewerPlayerId, $view->leagueId) as $link) {
            $storedLinks[$link->entrantId][] = $link;
        }

        /** @var array<string, array<string, true>> $storedOf participant id => team ids with a stored link (or refusal) */
        $storedOf = [];
        /** @var array<string, array<string, true>> $refusedOf the refusals alone ("Not this team") */
        $refusedOf = [];

        foreach ($storedLinks as $links) {
            foreach ($links as $link) {
                $storedOf[strtolower($link->participantId)][strtolower($link->entrantId)] = true;

                if ($link->refused) {
                    $refusedOf[strtolower($link->participantId)][strtolower($link->entrantId)] = true;
                }
            }
        }

        // Linked automatically: a team a participant resolves to (LeagueIdentity) without a stored link to it
        $derived = [];

        foreach ($participants as $participant) {
            foreach ($identity->teamsOf($participant->participantId) as $team) {
                $entrantId = $team['entrantId'];

                if (isset($storedOf[$participant->participantId][$entrantId]) || ($view->teams[$entrantId]->removed ?? true)) {
                    continue;
                }

                $byTicket = $participant->ticket !== null && in_array($participant->ticket, $view->tickets[$entrantId] ?? [], true);
                $derived[$entrantId][] = [
                    'participantId' => $participant->participantId,
                    'name' => $participant->name,
                    'competitionName' => $participant->competitionName,
                    'via' => $byTicket ? LeagueTeamsPage::VIA_TICKET : LeagueTeamsPage::VIA_PLAYER,
                    'ticket' => $byTicket ? $participant->ticket : null,
                ];
            }
        }

        $toConfirm = $viewerPlayerId !== null ? $this->toConfirm($storedLinks, $derived, $participants, $identity, $viewerPlayerId) : [];

        // Weeks played per team, and the rows (for where a make-up counts now)
        $weeksPlayed = [];
        $rows = [];

        foreach ($view->result->tables as $table) {
            foreach ($table->rows as $row) {
                // A team is in one table - or, with divisions from the event (`played_here`), in each division it played in
                $weeksPlayed[$row->entrantId] = ($weeksPlayed[$row->entrantId] ?? 0) + $row->played;
                $rows[$row->entrantId] = $row;
            }
        }

        // The warnings for "Needs a look" (the partners not linked yet: LeagueUnlinkedPartners)
        $needsLook = [];

        foreach ($view->result->warnings as $warning) {
            $round = $warning->roundId !== null ? $rounds[$warning->roundId] ?? null : null;
            $own = $round !== null && $round['own'];

            if (!in_array($warning->kind, [LeagueWarningKind::Conflict, LeagueWarningKind::WrongDivision, LeagueWarningKind::PlayedTwice, LeagueWarningKind::RemovedTeam], true)) {
                continue;
            }

            $needsLook[] = [
                'warning' => $warning,
                'entryRef' => $own ? self::entryOf($warning, $participants) : null,
                'names' => $own ? $names($warning->participantIds) : [],
                'weeks' => $earlierWeeks($round, null, anyDivision: true),
                'weekId' => $warning->weekId,
                'roundId' => $warning->roundId,
                'entrantId' => $warning->entrantId,
                'substitute' => false,
                'teamDivisionIds' => $round['divisionIds'] ?? [],
            ];
        }

        // Pairs with one person: the partner is missing on the participants sheet - nothing to link yet
        $onePerson = [];

        foreach ($view->category === RoundCategory::Duo ? $peopleOfEntry : [] as $ref => $people) {
            $round = $rounds[$entries[$ref]['roundId']] ?? null;

            if (count($people) !== 1 || $round === null || $round['own'] === false) {
                continue;
            }

            $resolution = $identity->resolve($ref, $people, $round['divisionIds']);

            if ($resolution->outcome === LeagueEntryResolution::TEAM) {
                $onePerson[(string) $resolution->entrantId] = [
                    'nights' => ($onePerson[(string) $resolution->entrantId]['nights'] ?? 0) + 1,
                    'competitionId' => $onePerson[(string) $resolution->entrantId]['competitionId'] ?? $round['competitionId'],
                ];
            }
        }

        // Set by hand: the overrides, named only for the viewer's events; a week only while its night is a make-up of
        // the team's division
        $overridden = [];
        $byHand = [];

        foreach ($this->getLeagueEntryOverrides->ofLeague($view->leagueId) as $override) {
            $overridden[$override->entryRef] = true;
            $round = $override->roundId !== null ? $rounds[$override->roundId] ?? null : null;
            $own = $round !== null && $round['own'];
            $weeks = $override->entrantId !== null ? $earlierWeeks($round, $divisionOf($override->entrantId)) : [];
            $byHand[] = [
                'override' => $override,
                'names' => $own ? $names($peopleOfEntry[$override->entryRef] ?? []) : [],
                'own' => $own,
                'roundId' => $round !== null ? $override->roundId : null,
                'weeks' => $weeks,
            ];
        }

        // Make-up results to place: a recorded entry of a make-up night of the viewer's events that counts for a team,
        // has no override, and makes up for nothing yet - it counts nowhere (another result of that week is better) or
        // next to a result of the same week ("played twice"). One filling a missed week is placed already.
        $unlinkedRefs = array_map(static fn ($entry): string => strtolower($entry->entryRef), $view->unlinked);

        foreach ($entries as $ref => $entry) {
            $round = $rounds[$entry['roundId']] ?? null;

            if ($round === null || $round['own'] === false || $round['makeUpDivisionIds'] === [] || $entry['recorded'] === false || isset($overridden[$ref]) || in_array($ref, $unlinkedRefs, true)) {
                continue;
            }

            $resolution = $identity->resolve($ref, $peopleOfEntry[$ref] ?? [], $round['divisionIds']);

            if ($resolution->outcome !== LeagueEntryResolution::TEAM) {
                continue;
            }

            // Not a make-up for the team's division, or nothing earlier to make up: nothing to place
            $weeks = $earlierWeeks($round, $divisionOf($resolution->entrantId));

            if ($weeks === []) {
                continue;
            }

            $countsIn = null;

            foreach ($rows[(string) $resolution->entrantId]->cells ?? [] as $weekId => $cell) {
                if ($cell->roundId === $entry['roundId']) {
                    $countsIn = ['weekId' => (string) $weekId, 'playedTwice' => $cell->playedTwice];
                }
            }

            if ($countsIn !== null && $countsIn['playedTwice'] === false) {
                continue;
            }

            $needsLook[] = [
                'warning' => null,
                'entryRef' => $ref,
                'names' => $names($peopleOfEntry[$ref] ?? []),
                'weeks' => $weeks,
                'weekId' => $countsIn['weekId'] ?? $round['weekId'],
                'roundId' => $entry['roundId'],
                'entrantId' => $resolution->entrantId,
                'substitute' => $resolution->withSubstitute,
                'teamDivisionIds' => $round['divisionIds'],
            ];
        }

        // Not in the league yet: the division to preselect (the night's, when it has exactly one) and the groups for
        // "Add all N as new teams" - one team per group of entries with the same people or the same name, carrying
        // every entry of the group; never a nameless entry
        $unlinked = [];
        /** @var array<string, list<array{entryRef: string, name: string, divisionId: null|string, also: list<string>}>> $bulk */
        $bulk = [];
        /** @var array<string, array<string, int>> $groupOf division => key => index in $bulk[division] */
        $groupOf = [];

        // Divisions from the event (moving-divisions.md Part 1): a person is one team for the whole league - their entries
        // of every division are one group, in the division of their latest entry
        $fromEvent = $view->rules->divisionsFromEvent() && $view->divisions !== [];
        $weekPosition = [];

        foreach ($view->weeks as $week) {
            $weekPosition[$week->id] = $week->position;
        }

        /** @var array<string, array<int, int>> $latestOf division => index in $bulk[division] => position of its latest week */
        $latestOf = [];

        foreach ($view->unlinked as $entry) {
            $ref = strtolower($entry->entryRef);
            $round = $rounds[$entry->roundId] ?? null;
            $divisions = array_values(array_filter($round['divisionIds'] ?? [], static fn (null|string $id): bool => $id !== null));
            $divisionId = $fromEvent ? $entry->divisionId : (count($divisions) === 1 ? $divisions[0] : null);
            $unlinked[] = [
                'entry' => $entry,
                'divisionId' => $divisionId,
                'weeks' => $earlierWeeks($round, $divisionId),
                'teamDivisionIds' => $round['divisionIds'] ?? [],
            ];

            $name = implode(' & ', $entry->names);

            if ($name === '' || ($view->divisions !== [] && $divisionId === null)) {
                continue;
            }

            $people = $peopleOfEntry[$ref] ?? [];
            sort($people);
            $division = $fromEvent ? '' : $divisionId ?? '';
            $position = $weekPosition[$entry->weekId] ?? 0;
            $keys = ['name:' . ParticipantNameKey::of($name)];

            if ($people !== []) {
                $keys[] = 'people:' . implode('|', $people);
            }

            $index = null;

            foreach ($keys as $key) {
                $index ??= $groupOf[$division][$key] ?? null;
            }

            if ($index === null) {
                $bulk[$division][] = ['entryRef' => $ref, 'name' => $name, 'divisionId' => $divisionId, 'also' => []];
                $index = count($bulk[$division]) - 1;
                $latestOf[$division][$index] = $position;
            } elseif (isset($bulk[$division][$index])) {
                $group = $bulk[$division][$index];
                $group['also'][] = $ref;

                if ($position >= ($latestOf[$division][$index] ?? 0)) {
                    $group['divisionId'] = $divisionId;
                    $latestOf[$division][$index] = $position;
                }

                $bulk[$division][$index] = $group;
            }

            foreach ($keys as $key) {
                $groupOf[$division][$key] = $index;
            }
        }

        return new LeagueTeamsPage(
            storedLinks: $storedLinks,
            derivedLinks: $derived,
            weeksPlayed: $weeksPlayed,
            partners: LeagueUnlinkedPartners::of($view, $identity, $participants, $refusedOf),
            onePerson: $onePerson,
            needsLook: $needsLook,
            byHand: $byHand,
            unlinked: $unlinked,
            bulk: $bulk,
            toConfirm: $toConfirm,
        );
    }

    /**
     * The linked players nobody but themselves vouches for, for "Confirm" beside them - unless the same player is
     * confirmed for the team at another event already.
     *
     * @param array<string, list<LeagueTeamLink>> $storedLinks
     * @param array<string, list<array{participantId: string, name: string, competitionName: string, via: string, ticket: null|string}>> $derived
     * @param array<string, LeagueLinkParticipant> $participants
     * @return array<string, array<string, ParticipantToConfirm>>
     */
    private function toConfirm(array $storedLinks, array $derived, array $participants, LeagueIdentity $identity, string $viewerPlayerId): array
    {
        $idsOf = [];

        foreach ($storedLinks as $entrantId => $links) {
            $idsOf[$entrantId] = array_column(array_filter($links, static fn (LeagueTeamLink $link): bool => $link->refused === false && $link->substitute === false), 'participantId');
        }

        foreach ($derived as $entrantId => $links) {
            $idsOf[$entrantId] = [...($idsOf[$entrantId] ?? []), ...array_column($links, 'participantId')];
        }

        $asked = [];

        foreach ($idsOf as $entrantId => $ids) {
            foreach ($ids as $id) {
                $participant = $participants[$id] ?? null;

                if ($participant !== null && $participant->playerId !== null && $participant->confirmed === false && in_array($entrantId, $identity->confirmedTeamsOfPlayer($participant->playerId), true) === false) {
                    $asked[$entrantId][] = $id;
                }
            }
        }

        $people = $this->leagueNamesToConfirm->ofParticipants(array_values(array_unique(array_merge(...array_values($asked)))), $viewerPlayerId);

        return array_map(static fn (array $ids): array => array_intersect_key($people, array_flip($ids)), $asked);
    }

    /**
     * A make-up night for the division: a mapping without a division covers every one; a team without a division any.
     *
     * @param list<null|string> $makeUpDivisionIds
     */
    private static function isMakeUpFor(array $makeUpDivisionIds, null|string $divisionId): bool
    {
        return in_array(null, $makeUpDivisionIds, true) || $divisionId === null || in_array($divisionId, $makeUpDivisionIds, true);
    }

    /**
     * The entry a warning names: the entry of its round that holds its people.
     *
     * @param array<string, LeagueLinkParticipant> $participants
     */
    private static function entryOf(LeagueWarning $warning, array $participants): null|string
    {
        foreach ($warning->participantIds as $participantId) {
            foreach ($participants[strtolower($participantId)]->entries ?? [] as $ref => $entry) {
                if ($entry['roundId'] === $warning->roundId) {
                    return (string) $ref;
                }
            }
        }

        return null;
    }
}
