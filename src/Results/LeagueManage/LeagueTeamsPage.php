<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use SpeedPuzzling\Web\Results\League\LeagueUnlinkedEntry;
use SpeedPuzzling\Web\Results\League\LeagueWarning;
use SpeedPuzzling\Web\Value\League\LeaguePartnerLeftOut;

/**
 * The teams page's own facts next to the organiser view (LeagueTeamsOverview). Every id is lower case; names only of
 * people of events the viewer manages.
 *
 * @phpstan-type DerivedLink array{participantId: string, name: string, competitionName: string, via: string, ticket: null|string}
 * @phpstan-type OnePerson array{nights: int, competitionId: string}
 * `weeks` = the earlier weeks a make-up may count for (empty = not a make-up night - no week to choose);
 * `teamDivisionIds` = the divisions whose teams the entry may count for (the night's; [null] = no divisions).
 *
 * @phpstan-type EntryIssue array{warning: null|LeagueWarning, entryRef: null|string, names: list<string>, weeks: list<string>, weekId: null|string, roundId: null|string, entrantId: null|string, substitute: bool, teamDivisionIds: list<null|string>}
 * @phpstan-type ByHand array{override: LeagueEntryOverride, names: list<string>, own: bool, roundId: null|string, weeks: list<string>}
 * @phpstan-type Unlinked array{entry: LeagueUnlinkedEntry, divisionId: null|string, weeks: list<string>, teamDivisionIds: list<null|string>}
 * @phpstan-type BulkEntry array{entryRef: string, name: string, divisionId: null|string, also: list<string>}
 */
readonly final class LeagueTeamsPage
{
    // How a derived link came about
    public const string VIA_TICKET = 'ticket';
    public const string VIA_PLAYER = 'player';

    /**
     * @param array<string, list<LeagueTeamLink>> $storedLinks team id => its stored links (masked for others' events)
     * @param array<string, list<DerivedLink>> $derivedLinks team id => "Linked automatically"
     * @param array<string, int> $weeksPlayed team id => weeks with a score
     * @param list<LeagueUnlinkedPartner> $partners who plays with a team without being linked to it - one per person and team
     * @param array<string, OnePerson> $onePerson pairs leagues: team id => its nights with one person in the pair, and the event of the first
     * @param list<EntryIssue> $needsLook conflicts, wrong division, played twice, removed team; make-up results to place (`warning` null, `weekId` = where it counts now)
     * @param list<ByHand> $byHand the entries set by hand, oldest first
     * @param list<Unlinked> $unlinked "Not in the league yet", as the reader lists them
     * @param array<string, list<BulkEntry>> $bulk division id ('' = a league without divisions) => one per new team, with the entries grouped into it
     * @param array<string, array<string, ParticipantToConfirm>> $toConfirm team id => participant id => its player, who only picked the name themselves
     */
    public function __construct(
        public array $storedLinks,
        public array $derivedLinks,
        public array $weeksPlayed,
        public array $partners,
        public array $onePerson,
        public array $needsLook,
        public array $byHand,
        public array $unlinked,
        public array $bulk,
        public array $toConfirm = [],
    ) {
    }

    /**
     * Who "Link N partners to their teams" links (LinkLeaguePartners without a choice).
     *
     * @return list<LeagueUnlinkedPartner>
     */
    public function partnersToLink(): array
    {
        return array_values(array_filter($this->partners, static fn (LeagueUnlinkedPartner $partner): bool => $partner->leftOut === null));
    }

    /**
     * Whom it leaves out, each once - somebody of two teams is in `partners` for both, and here for the first.
     *
     * @return list<LeagueUnlinkedPartner>
     */
    public function partnersLeftOut(): array
    {
        $leftOut = [];

        foreach ($this->partners as $partner) {
            if ($partner->leftOut !== null) {
                $key = $partner->leftOut === LeaguePartnerLeftOut::TwoTeams ? '' : $partner->entrantId;
                $leftOut[$key . '|' . $partner->participantIds[0]] ??= $partner;
            }
        }

        return array_values($leftOut);
    }
}
