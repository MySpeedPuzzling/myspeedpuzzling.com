<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\League\LeagueParticipantPerson;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;

/**
 * Everything "who is which team" needs (plan §3.3), in one statement: the teams (removed ones marked - the plan's
 * GetLeagueEntrants folded in, one statement less), their tickets,
 * the participants of every event holding a round of the league (only `deleted_at IS NULL` - #24) with their MSP player
 * and ticket key, the links and the entry overrides, and the league's `divisionsFrom` setting (event = one team per person
 * for the whole league). Built into a LeagueIdentity.
 *
 * Reads ids and team names only - results come from the round reads (OfficialEntrantsView / GetLeagueRoundEntries).
 * `withPeople` (the public view only) adds, to the same statement, the people a public page may name - exactly the
 * event page's public participant list (GetCompetitionParticipants): participants going (CompetitionParticipantGoing)
 * of a publicly visible event (IsCompetitionPubliclyVisible), a player the viewer hid (HiddenPlayers) left out, the
 * private setting through PrivateProfileAccess - for the shared guest view (`asGuest`) the raw setting and no blocklist,
 * as OfficialEntrantsView::forRounds(asGuest: true). The caller masks them through OfficialEntrantsView::entrant().
 * Never an e-mail, phone, ticket or order number - those columns are not read.
 */
readonly final class GetLeagueParticipantEntrants
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    /**
     * @return array{identity: LeagueIdentity, teams: array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}>, tickets: array<string, list<string>>, people: array<string, LeagueParticipantPerson>}
     *     teams in name order; tickets = team id => its ticket keys; people = participant id => what a public page may
     *     show of them (only with `withPeople`, in name order)
     */
    public function read(string $leagueId, bool $withPeople = false, bool $asGuest = false): array
    {
        if (Uuid::isValid($leagueId) === false) {
            return ['identity' => new LeagueIdentity([], [], [], [], []), 'teams' => [], 'tickets' => [], 'people' => []];
        }

        if ($withPeople) {
            $going = CompetitionParticipantGoing::sql('cp');
            $public = IsCompetitionPubliclyVisible::SQL_CONDITION;
            // The shared guest view: the raw setting, no viewer's blocklist (OfficialEntrantsView::forRounds(asGuest: true))
            $isPrivate = $asGuest ? 'p.is_private' : $this->privateProfileAccess->sqlIsPrivate('p');
            $notHidden = $asGuest ? '' : $this->hiddenPlayers->sqlExclude('cp.player_id');
            $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');
            $person = <<<SQL
CASE WHEN {$going} AND {$public}{$notHidden} THEN json_build_object('name', cp.name, 'name_hidden', {$nameHidden}, 'country', cp.country, 'competition_id', cp.competition_id, 'names_shown', c.participant_names, 'player_name', p.name, 'player_code', p.code, 'player_country', p.country, 'player_is_private', COALESCE({$isPrivate}, false))::text END
SQL;
            $personJoins = <<<SQL
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN player p ON p.id = cp.player_id
SQL;
        } else {
            $person = 'NULL::text';
            $personJoins = '';
        }

        /** @var list<array{kind: string, a: null|string, b: null|string, c: null|string, d: null|string, e: null|bool, f: null|bool, g: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT 'league' AS kind, l.rules->>'divisionsFrom' AS a, NULL::text AS b, NULL::text AS c, NULL::text AS d, NULL::boolean AS e, NULL::boolean AS f, NULL::text AS g
FROM league l
WHERE l.id = :leagueId
UNION ALL
SELECT 'team', le.id::text, le.division_id::text AS b, le.name AS c, le.group_id::text AS d, le.removed_at IS NOT NULL AS e, NULL::boolean AS f, NULL::text AS g
FROM league_entrant le
WHERE le.league_id = :leagueId
UNION ALL
SELECT 'ticket', t.entrant_id::text, lower(trim(t.external_id)), NULL, NULL, NULL, NULL, NULL
FROM league_entrant_ticket t
WHERE t.league_id = :leagueId
UNION ALL
SELECT 'participant', cp.id::text, cp.player_id::text, NULLIF(lower(trim(cp.external_id)), ''), cp.connected_via, NULL, NULL, {$person}
FROM competition_participant cp
{$personJoins}
WHERE cp.deleted_at IS NULL
    AND cp.competition_id IN (
        SELECT r.competition_id
        FROM league_week_round lwr
        INNER JOIN league_week w ON w.id = lwr.week_id
        INNER JOIN competition_round r ON r.id = lwr.round_id
        WHERE w.league_id = :leagueId
    )
UNION ALL
SELECT 'link', l.participant_id::text, l.entrant_id::text, l.kind, NULL, l.substitute, NULL, NULL
FROM league_entrant_link l
WHERE l.league_id = :leagueId
UNION ALL
SELECT 'entry', COALESCE('participant_round:' || el.participant_round_id::text, 'team:' || el.team_id::text), el.entrant_id::text, el.week_id::text, NULL, el.substitute, NULL, NULL
FROM league_entry_link el
WHERE el.league_id = :leagueId
SQL, [
            'leagueId' => $leagueId,
        ]);

        $teams = [];
        $teamsShown = [];
        $tickets = [];
        $ticketsOf = [];
        $participants = [];
        $links = [];
        $entryLinks = [];
        $people = [];
        // Divisions from the event (moving-divisions.md Part 1): one team per person for the whole league
        $oneTeamPerLeague = false;

        foreach ($rows as $row) {
            if ($row['kind'] === 'league') {
                $oneTeamPerLeague = $row['a'] === LeagueDivisionsFrom::Event->value;

                continue;
            }

            $a = strtolower((string) $row['a']);

            match ($row['kind']) {
                'team' => $teamsShown[$a] = ['name' => (string) $row['c'], 'divisionId' => $row['b'] !== null ? strtolower($row['b']) : null, 'groupId' => $row['d'] !== null ? strtolower($row['d']) : null, 'removed' => $row['e'] === true],
                'ticket' => $ticketsOf[$a][] = (string) $row['b'],
                'participant' => $participants[$a] = ['playerId' => $row['b'] !== null ? strtolower($row['b']) : null, 'ticket' => $row['c'], 'confirmed' => $row['d'] !== null && ParticipantLinkMethod::tryFrom($row['d'])?->isConfirmed() === true],
                'link' => $links[] = ['participantId' => $a, 'entrantId' => strtolower((string) $row['b']), 'linked' => $row['c'] === 'linked', 'substitute' => $row['e'] === true],
                'entry' => $entryLinks[$a] = ['entrantId' => $row['b'] !== null ? strtolower($row['b']) : null, 'substitute' => $row['e'] === true, 'weekId' => $row['c'] !== null ? strtolower($row['c']) : null],
                default => null,
            };

            if ($row['kind'] === 'participant' && $row['g'] !== null) {
                /** @var array{name: string, name_hidden: bool, country: null|string, competition_id: string, names_shown: null|string, player_name: null|string, player_code: null|string, player_country: null|string, player_is_private: bool} $facts */
                $facts = json_decode($row['g'], true, flags: JSON_THROW_ON_ERROR);
                $people[$a] = new LeagueParticipantPerson(
                    $facts['name'],
                    $facts['country'],
                    $row['b'] !== null ? strtolower($row['b']) : null,
                    $facts['player_code'],
                    $facts['player_country'],
                    $facts['player_is_private'],
                    $this->getPublicParticipantNames->forEvent($facts['competition_id'], $facts['names_shown']),
                    $facts['player_name'],
                    $facts['name_hidden'],
                );
            }
        }

        uasort($people, static fn (LeagueParticipantPerson $one, LeagueParticipantPerson $other): int => [$one->isNameHidden, ...($one->isNameHidden ? [] : [mb_strtolower($one->name), $one->name])] <=> [$other->isNameHidden, ...($other->isNameHidden ? [] : [mb_strtolower($other->name), $other->name])]);

        // Deterministic whatever order the statement returns: teams by name then id, links by participant then team
        uksort($teamsShown, static fn (int|string $one, int|string $other): int => [mb_strtolower($teamsShown[$one]['name']), $teamsShown[$one]['name'], (string) $one] <=> [mb_strtolower($teamsShown[$other]['name']), $teamsShown[$other]['name'], (string) $other]);
        usort($links, static fn (array $one, array $other): int => [$one['participantId'], $one['entrantId']] <=> [$other['participantId'], $other['entrantId']]);

        foreach ($teamsShown as $id => $team) {
            $teams[$id] = ['divisionId' => $team['divisionId'], 'removed' => $team['removed']];
        }

        foreach ($ticketsOf as $entrantId => $keys) {
            sort($keys);
            $ticketsOf[$entrantId] = $keys;

            foreach ($keys as $key) {
                $tickets[$key] = (string) $entrantId;
            }
        }

        return [
            'identity' => new LeagueIdentity($participants, $links, $tickets, $entryLinks, $teams, $oneTeamPerLeague),
            'teams' => $teamsShown,
            'tickets' => $ticketsOf,
            'people' => $people,
        ];
    }
}
