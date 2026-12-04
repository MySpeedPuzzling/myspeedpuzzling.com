<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Query\GetLeagueEntryOverrides;
use SpeedPuzzling\Web\Query\GetLeagueLinkParticipants;
use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeagueTeamLinks;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueLinkParticipant;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueTeamsPage;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * What the teams page shows around LeagueReader::organiserView() (plan v2 LINK, README "Who is which team"): the links
 * derived on every read (same ticket, same MSP player - LeagueIdentity::teamsOf(), never re-implemented), weeks played
 * and "partner not linked yet" per team, "Needs a look" (conflicts, wrong division, played twice, removed team, make-up
 * results to place), the entries set by hand (with Undo) and the entries not in the league yet grouped per division for
 * "Add all as new teams".
 *
 * Privacy: people are named only from events the viewer may COMPETITION_EDIT (the rounds the reader reads as organiser);
 * a stored link or an override of another event's participant is shown without a name or event. The unlinked entries'
 * names are the reader's (masked through the public gate there).
 *
 * Statements: GetLeagueTeamLinks 1 + GetLeagueParticipantEntrants 1 + GetLeagueLinkParticipants 1 (none without an
 * event of the viewer) + GetLeagueEntryOverrides 1.
 */
readonly final class LeagueTeamsOverview
{
    public function __construct(
        private GetLeagueTeamLinks $getLeagueTeamLinks,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
        private GetLeagueLinkParticipants $getLeagueLinkParticipants,
        private GetLeagueEntryOverrides $getLeagueEntryOverrides,
    ) {
    }

    public function of(LeagueView $view): LeagueTeamsPage
    {
        // The league's rounds as the view shows them; `own` = read as organiser (the viewer may COMPETITION_EDIT its event)
        /** @var array<string, array{weekId: string, competitionId: string, makeUp: bool, divisionIds: list<null|string>, own: bool}> $rounds */
        $rounds = [];

        foreach ($view->weeks as $week) {
            foreach ($week->rounds as $round) {
                $rounds[$round->roundId] ??= [
                    'weekId' => $week->id,
                    'competitionId' => $round->competitionId,
                    'makeUp' => $round->makeUp,
                    'divisionIds' => $round->divisionIds !== [] ? $round->divisionIds : [$round->divisionId],
                    'own' => $round->readAsOrganiser,
                ];
            }
        }

        $ownCompetitions = array_values(array_unique(array_column(array_filter($rounds, static fn (array $round): bool => $round['own']), 'competitionId')));
        $participants = $this->getLeagueLinkParticipants->ofCompetitions($ownCompetitions, array_keys($rounds));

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

        $read = $this->getLeagueParticipantEntrants->read($view->leagueId);
        $identity = $read['identity'];
        $names = static fn (array $participantIds): array => array_values(array_filter(array_map(static fn (string $id): string => $participants[$id]->name ?? '', $participantIds), static fn (string $name): bool => $name !== ''));

        // Stored links: a participant of an event the viewer does not manage is masked
        $storedLinks = [];

        foreach ($this->getLeagueTeamLinks->ofLeague($view->leagueId) as $link) {
            $storedLinks[$link->entrantId][] = in_array($link->competitionId, $ownCompetitions, true) ? $link : $link->masked();
        }

        /** @var array<string, array<string, true>> $storedOf participant id => team ids with a stored link (or refusal) */
        $storedOf = [];

        foreach ($storedLinks as $links) {
            foreach ($links as $link) {
                $storedOf[strtolower($link->participantId)][strtolower($link->entrantId)] = true;
            }
        }

        // Linked automatically: a team a participant resolves to (LeagueIdentity) without a stored link to it
        $derived = [];

        foreach ($participants as $participant) {
            foreach ($identity->teamsOf($participant->participantId) as $team) {
                $entrantId = $team['entrantId'];

                if (isset($storedOf[$participant->participantId][$entrantId]) || ($read['teams'][$entrantId]['removed'] ?? true)) {
                    continue;
                }

                $byTicket = $participant->ticket !== null && in_array($participant->ticket, $read['tickets'][$entrantId] ?? [], true);
                $derived[$entrantId][] = [
                    'participantId' => $participant->participantId,
                    'name' => $participant->name,
                    'competitionName' => $participant->competitionName,
                    'via' => $byTicket ? LeagueTeamsPage::VIA_TICKET : LeagueTeamsPage::VIA_PLAYER,
                    'ticket' => $byTicket ? $participant->ticket : null,
                ];
            }
        }

        // Weeks played per team (all divisions' tables)
        $weeksPlayed = [];

        foreach ($view->result->tables as $table) {
            foreach ($table->rows as $row) {
                $weeksPlayed[$row->entrantId] = $row->played;
            }
        }

        // The warnings: "partner not linked yet" on the team, the rest in "Needs a look"
        $partners = [];
        $needsLook = [];

        foreach ($view->result->warnings as $warning) {
            $round = $warning->roundId !== null ? $rounds[$warning->roundId] ?? null : null;
            $own = $round !== null && $round['own'];

            if ($warning->kind === LeagueWarningKind::PartnerNotLinked && $warning->entrantId !== null) {
                $ids = $warning->participantIds;
                sort($ids);
                $partners[$warning->entrantId][implode('|', $ids)] = [
                    'names' => $own ? $names($warning->participantIds) : [],
                    'competitionId' => $own ? $round['competitionId'] : null,
                ];

                continue;
            }

            if (!in_array($warning->kind, [LeagueWarningKind::Conflict, LeagueWarningKind::WrongDivision, LeagueWarningKind::PlayedTwice, LeagueWarningKind::RemovedTeam], true)) {
                continue;
            }

            $entryRef = $own ? self::entryOf($warning, $participants) : null;
            $needsLook[] = [
                'warning' => $warning,
                'entryRef' => $entryRef,
                'names' => $own ? $names($warning->participantIds) : [],
                'makeUp' => $round !== null && $round['makeUp'],
                'weekId' => $warning->weekId,
                'roundId' => $warning->roundId,
                'entrantId' => $warning->entrantId,
                'substitute' => false,
            ];
        }

        // Set by hand: the overrides, named only for the viewer's events
        $overrides = $this->getLeagueEntryOverrides->ofLeague($view->leagueId);
        $overridden = [];
        $byHand = [];

        foreach ($overrides as $override) {
            $overridden[$override->entryRef] = true;
            $round = $override->roundId !== null ? $rounds[$override->roundId] ?? null : null;
            $own = $round !== null && $round['own'];
            $byHand[] = [
                'override' => $override,
                'names' => $own ? $names($peopleOfEntry[$override->entryRef] ?? []) : [],
                'own' => $own,
                'roundId' => $round !== null ? $override->roundId : null,
                'makeUp' => $round !== null && $round['makeUp'],
            ];
        }

        // Make-up results to place: a recorded entry of a make-up night of the viewer's events, counted for a team, no
        // override yet - "Counts for week …" pins its team and week
        $unlinkedRefs = array_map(static fn ($entry): string => strtolower($entry->entryRef), $view->unlinked);

        foreach ($entries as $ref => $entry) {
            $round = $rounds[$entry['roundId']] ?? null;

            if ($round === null || $round['own'] === false || $round['makeUp'] === false || $entry['recorded'] === false || isset($overridden[$ref]) || in_array($ref, $unlinkedRefs, true)) {
                continue;
            }

            $resolution = $identity->resolve($ref, $peopleOfEntry[$ref] ?? [], $round['divisionIds']);

            if ($resolution->outcome !== LeagueEntryResolution::TEAM) {
                continue;
            }

            $needsLook[] = [
                'warning' => null,
                'entryRef' => $ref,
                'names' => $names($peopleOfEntry[$ref] ?? []),
                'makeUp' => true,
                'weekId' => $round['weekId'],
                'roundId' => $entry['roundId'],
                'entrantId' => $resolution->entrantId,
                'substitute' => $resolution->withSubstitute,
            ];
        }

        // Not in the league yet: the division to preselect (the night's, when it has exactly one) and the groups for
        // "Add all N as new teams" - one team per pair (the same people, or the same name), never a nameless one
        $unlinked = [];
        $bulk = [];
        $seen = [];

        foreach ($view->unlinked as $entry) {
            $ref = strtolower($entry->entryRef);
            $round = $rounds[$entry->roundId] ?? null;
            $divisions = array_values(array_filter($round['divisionIds'] ?? [], static fn (null|string $id): bool => $id !== null));
            $divisionId = count($divisions) === 1 ? $divisions[0] : null;
            $unlinked[] = ['entry' => $entry, 'divisionId' => $divisionId, 'makeUp' => $round !== null && $round['makeUp']];

            $name = implode(' & ', $entry->names);

            if ($name === '' || ($view->divisions !== [] && $divisionId === null)) {
                continue;
            }

            $people = $peopleOfEntry[$ref] ?? [];
            sort($people);
            $group = $divisionId ?? '';
            $keys = ['name:' . ParticipantNameKey::of($name)];

            if ($people !== []) {
                $keys[] = 'people:' . implode('|', $people);
            }

            if (array_any($keys, static fn (string $key): bool => isset($seen[$group][$key]))) {
                continue;
            }

            foreach ($keys as $key) {
                $seen[$group][$key] = true;
            }

            $bulk[$group][] = ['entryRef' => $ref, 'name' => $name, 'divisionId' => $divisionId];
        }

        return new LeagueTeamsPage(
            storedLinks: $storedLinks,
            derivedLinks: $derived,
            weeksPlayed: $weeksPlayed,
            partnersNotLinked: array_map(array_values(...), $partners),
            needsLook: $needsLook,
            byHand: $byHand,
            unlinked: $unlinked,
            bulk: $bulk,
            makeUpRounds: array_keys(array_filter($rounds, static fn (array $round): bool => $round['makeUp'])),
        );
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
