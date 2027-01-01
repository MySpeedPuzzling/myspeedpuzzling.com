<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\DeletedNames\NamePlace;
use SpeedPuzzling\Web\Results\DeletedNames\PlacesOfName;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNameKey;
use SpeedPuzzling\Web\Services\DeletedNames\DeletedNamesInResultsSheet;
use SpeedPuzzling\Web\Value\ParticipantNames\NameInText;
use SpeedPuzzling\Web\Value\ParticipantNames\NamePlaceKind;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Everywhere the name of a participant is stored (docs/features/competitions-management/hidden-names.md "Deleting a
 * name"), for the admin who deletes it on the person's formal request. The names are compared here and not in SQL: one
 * rule for a name written alone, in another order or among others, and the page is opened a few times a year.
 *
 * Not looked at, on purpose: what players keep for themselves (messages, files they import, notes, whom they lent a puzzle to).
 */
readonly final class GetPlacesOfName
{
    public function __construct(
        private Connection $database,
        private DeletedNameKey $deletedNameKey,
    ) {
    }

    /**
     * @param string $deletedNameKey DeletedNameKey::of() of the name - of a name deleted before, the one the row keeps
     */
    public function ofParticipant(string $participantId, string $deletedNameKey): PlacesOfName
    {
        $participantId = strtolower($participantId);
        $name = $this->deletedNameKey->finder($deletedNameKey);

        return $this->places($this->participants($participantId, $name), [$participantId], $name);
    }

    /**
     * Of a name somebody asks about, without a participant to start from. Nobody here knows who of that name it is, so a
     * participant is never "certainly theirs"; what is tied to one of them by id is, even when it is spelled differently there.
     */
    public function ofName(string $deletedNameKey): PlacesOfName
    {
        $name = $this->deletedNameKey->finder($deletedNameKey);
        $participants = $this->participants(null, $name);

        return $this->places($participants, array_column($participants, 'id'), $name);
    }

    /**
     * The events where the name was deleted before: their rows have only its hash, so ofName() does not find them
     *
     * @return list<array{participantId: string, event: string, deletedAt: string}>
     */
    public function deletedBefore(string $deletedNameKey): array
    {
        /** @var list<array{participantId: string, event: string, deletedAt: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cp.id AS "participantId", CASE WHEN cs.id IS NULL THEN c.name ELSE cs.name || ' - ' || c.name END AS event, cp.name_deleted_at AS "deletedAt"
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE cp.name_deleted_at IS NOT NULL AND cp.deleted_name_key = :key
ORDER BY cp.name_deleted_at, cp.id
SQL, ['key' => $deletedNameKey]);

        return $rows;
    }

    /**
     * @param list<NamePlace> $participants
     * @param list<string> $participantIds whose ties count as certainly theirs
     */
    private function places(array $participants, array $participantIds, NameInText $name): PlacesOfName
    {
        $places = [
            ...$participants,
            ...$this->teams($participantIds, $name),
            ...$this->waitingTeams($participantIds, $name),
            ...$this->writtenDownByUnconfirmedGuests($participantIds, $name),
            ...$this->importedResults($name),
            ...$this->partnersOnResults($name),
            ...$this->unofficialResults($participantIds, $name),
            ...$this->rankings($participantIds, $name),
            ...$this->checkIns($participantIds, $name),
            ...$this->others($participantIds, $name),
        ];

        return new PlacesOfName(
            $places,
            $this->accounts($name),
            array_any($participantIds, fn (string $participantId): bool => $this->isInPageText($participantId, $name)),
            $this->isOneWord($places, $name),
        );
    }

    /**
     * Read from the places: of a name deleted before, the row itself has only its hash. A single letter is no word.
     *
     * @param list<NamePlace> $places
     */
    private function isOneWord(array $places, NameInText $name): bool
    {
        foreach ($places as $place) {
            $written = $name->foundIn($place->name);

            if ($written !== null) {
                return preg_match_all('/\p{L}[\p{L}\p{M}\'’-]+/u', $written) < 2;
            }
        }

        return false;
    }

    /**
     * @return list<NamePlace>
     */
    private function participants(null|string $participantId, NameInText $name): array
    {
        /** @var list<array{id: string, name: string, competition_id: string, event: string, is_hidden: bool, is_removed: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cp.id, cp.name, cp.competition_id, cp.name_hidden_at IS NOT NULL AS is_hidden, cp.deleted_at IS NOT NULL AS is_removed, CASE WHEN cs.id IS NULL THEN c.name ELSE cs.name || ' - ' || c.name END AS event
FROM competition_participant cp
INNER JOIN competition c ON c.id = cp.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
ORDER BY cp.id IS DISTINCT FROM :participantId, c.date_from DESC NULLS LAST, cp.id
SQL, ['participantId' => $participantId]);

        $places = [];
        foreach ($rows as $row) {
            $isTheirs = strtolower($row['id']) === $participantId;

            if ($isTheirs || $name->isIn($row['name'])) {
                $places[] = new NamePlace(NamePlaceKind::Participant, strtolower($row['id']), $row['name'], $row['event'], $isTheirs, strtolower($row['competition_id']), isHidden: $row['is_hidden'], isRemoved: $row['is_removed']);
            }
        }

        return $places;
    }

    /**
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function teams(array $participantIds, NameInText $name): array
    {
        /** @var list<array{id: string, name: string, competition_id: string, event: string, has_them: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT ct.id, ct.name, cr.competition_id, c.name || ', ' || cr.name AS event,
    EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.team_id = ct.id AND cpr.participant_id IN (:participantIds)) AS has_them
FROM competition_team ct
INNER JOIN competition_round cr ON cr.id = ct.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE ct.name IS NOT NULL
ORDER BY ct.id
SQL, ...self::idsParameter($participantIds));

        $places = [];
        foreach ($rows as $row) {
            if ($name->isIn($row['name'])) {
                $places[] = new NamePlace(NamePlaceKind::Team, strtolower($row['id']), $row['name'], $row['event'], $row['has_them'], strtolower($row['competition_id']));
            }
        }

        return $places;
    }

    /**
     * What one person wrote down of a pair or team that waits for its places: nobody of it is on the event's list yet
     *
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function waitingTeams(array $participantIds, NameInText $name): array
    {
        /** @var list<array{id: string, team_name: null|string, teammates: string, captain_id: null|string, competition_id: string, event: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT ctr.id, ctr.team_name, ctr.teammates, ctr.captain_id, cr.competition_id, c.name || ', ' || cr.name AS event
FROM competition_team_registration ctr
INNER JOIN competition_round cr ON cr.id = ctr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE ctr.team_name IS NOT NULL OR ctr.teammates <> '[]'
ORDER BY ctr.id
SQL);

        $places = [];
        foreach ($rows as $row) {
            /** @var list<array{name: string}> $teammates */
            $teammates = Json::decode($row['teammates'], forceArrays: true);
            $found = array_find([...array_column($teammates, 'name'), $row['team_name']], $name->isIn(...));

            if ($found !== null) {
                $places[] = new NamePlace(NamePlaceKind::WaitingTeam, strtolower($row['id']), $found, $row['event'], $row['captain_id'] !== null && in_array(strtolower($row['captain_id']), $participantIds, true), strtolower($row['competition_id']));
            }
        }

        return $places;
    }

    /**
     * Whom somebody without an account wrote down, in a pair or team or as an answer, and has not confirmed yet: the confirmation would
     * take the name along. Their own registration goes as a whole (NamePlaceKind::GuestRegistration)
     *
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function writtenDownByUnconfirmedGuests(array $participantIds, NameInText $name): array
    {
        /** @var list<array{id: string, name: string, teams: null|string, own_answers: null|string, competition_id: string, event: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT g.id, g.name, g.teams, g.own_answers, g.competition_id, c.name AS event
FROM guest_registration g
INNER JOIN competition c ON c.id = g.competition_id
WHERE (g.teams IS NOT NULL OR g.own_answers IS NOT NULL) AND (g.participant_id IS NULL OR g.participant_id NOT IN (:participantIds))
ORDER BY g.id
SQL, ...self::idsParameter($participantIds));

        $places = [];
        foreach ($rows as $row) {
            if ($name->isIn($row['name'])) {
                continue;
            }

            /** @var array<string, array{text: string, people: list<string>}> $teams */
            $teams = Json::decode($row['teams'] ?? '[]', forceArrays: true);
            /** @var array<string, array{people: list<string>}> $answers */
            $answers = Json::decode($row['own_answers'] ?? '[]', forceArrays: true);
            $texts = array_column($teams, 'text');

            foreach ([...array_values($teams), ...array_values($answers)] as $written) {
                $texts = [...$texts, ...$written['people']];
            }

            $found = array_find($texts, $name->isIn(...));

            if ($found !== null) {
                $places[] = new NamePlace(NamePlaceKind::NamedInGuestRegistration, strtolower($row['id']), $found, $row['event'], false, strtolower($row['competition_id']));
            }
        }

        return $places;
    }

    /**
     * @return list<NamePlace>
     */
    private function importedResults(NameInText $name): array
    {
        // A relay has a row per puzzle: the first one stands for all of them
        /** @var list<array{id: string, team_key: string, name: null|string, team_name: null|string, event: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT eir.id, eir.team_key, eir.name, pt.name AS team_name, COALESCE(c.name, t.title) AS event
FROM event_imported_result eir
INNER JOIN event_results_sheet_tab t ON t.id = eir.tab_id
INNER JOIN puzzle_solving_time pst ON pst.id = eir.solving_time_id
LEFT JOIN puzzling_team pt ON pt.id = pst.puzzling_team_id
LEFT JOIN competition c ON c.id = t.competition_id
WHERE eir.leg = 0
ORDER BY eir.id
SQL);

        $places = [];
        foreach ($rows as $row) {
            $texts = [$row['name'], $row['team_name'], DeletedNamesInResultsSheet::isDeleted($row['team_key']) ? null : $row['team_key']];

            foreach ($texts as $text) {
                if ($name->isIn($text)) {
                    $places[] = new NamePlace(NamePlaceKind::ImportedResult, strtolower($row['id']), (string) $text, $row['event']);

                    break;
                }
            }
        }

        return $places;
    }

    /**
     * @return list<NamePlace>
     */
    private function partnersOnResults(NameInText $name): array
    {
        /** @var list<array{id: string, guest_name: string, team_id: string}> $guests */
        $guests = $this->database->fetchAllAssociative('SELECT id, guest_name, team_id FROM puzzling_team_member WHERE guest_name IS NOT NULL ORDER BY id');
        $guests = array_values(array_filter($guests, static fn (array $guest): bool => $name->isIn($guest['guest_name'])));

        $places = [];
        foreach ($guests as $guest) {
            /** @var array{results: int, players: string} $team */
            $team = $this->database->fetchAssociative(<<<SQL
SELECT
    (SELECT COUNT(*) FROM puzzle_solving_time pst WHERE pst.puzzling_team_id = :teamId) AS results,
    (
        SELECT COALESCE(json_agg(json_build_object('name', p.name, 'code', p.code) ORDER BY m.position), '[]')
        FROM puzzling_team_member m INNER JOIN player p ON p.id = m.player_id WHERE m.team_id = :teamId
    ) AS players
SQL, ['teamId' => $guest['team_id']]);
            /** @var list<array{name: null|string, code: string}> $players */
            $players = Json::decode($team['players'], forceArrays: true);

            $places[] = new NamePlace(
                NamePlaceKind::PartnerOnResults,
                strtolower($guest['id']),
                $guest['guest_name'],
                $players === [] ? '-' : implode(', ', array_map(static fn (array $player): string => PlayerDisplayName::of($player['name'], $player['code']), $players)),
                count: $team['results'],
            );
        }

        return $places;
    }

    /**
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function unofficialResults(array $participantIds, NameInText $name): array
    {
        /** @var list<array{id: string, names: string, participant_id: null|string, competition_id: string, event: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT u.id, u.names, u.participant_id, u.competition_id, c.name || ', ' || cr.name AS event
FROM round_unofficial_result u
INNER JOIN competition c ON c.id = u.competition_id
INNER JOIN competition_round cr ON cr.id = u.round_id
ORDER BY u.id
SQL);

        $places = [];
        foreach ($rows as $row) {
            /** @var list<string> $names */
            $names = Json::decode($row['names'], forceArrays: true);

            if (array_any($names, $name->isIn(...))) {
                $places[] = new NamePlace(NamePlaceKind::UnofficialResult, strtolower($row['id']), implode(', ', $names), $row['event'], $row['participant_id'] !== null && in_array(strtolower($row['participant_id']), $participantIds, true), strtolower($row['competition_id']));
            }
        }

        return $places;
    }

    /**
     * A ranking over time is one place: its lines, its people and what the organiser said about them
     *
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function rankings(array $participantIds, NameInText $name): array
    {
        /** @var list<array{league_id: string, league: string, name: null|string, is_theirs: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT named.league_id, l.name AS league, named.name, named.is_theirs
FROM (
    SELECT rp.league_id, rp.name, COALESCE(cpr.participant_id IN (:participantIds), false) AS is_theirs
    FROM league_ranking_point rp LEFT JOIN competition_participant_round cpr ON cpr.id = rp.entry_id
    UNION ALL SELECT league_id, name, false FROM league_ranking_person
    UNION ALL SELECT league_id, shown_name, false FROM league_ranking_person WHERE shown_name IS NOT NULL
    UNION ALL SELECT league_id, name, false FROM league_ranking_taken_out
    UNION ALL SELECT league_id, name_key, false FROM league_ranking_shared_name
) named
INNER JOIN league l ON l.id = named.league_id
ORDER BY l.id, named.is_theirs DESC, named.name
SQL, ...self::idsParameter($participantIds));

        $places = [];
        foreach ($rows as $row) {
            $leagueId = strtolower($row['league_id']);

            if (isset($places[$leagueId]) === false && $name->isIn($row['name'])) {
                $places[$leagueId] = new NamePlace(NamePlaceKind::Ranking, $leagueId, (string) $row['name'], $row['league'], $row['is_theirs'], leagueId: $leagueId);
            }
        }

        return array_values($places);
    }

    /**
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function checkIns(array $participantIds, NameInText $name): array
    {
        /** @var list<array{id: string, typed_name: string, instead_of_name: null|string, teams: string, participant_id: null|string, competition_id: string, event: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT r.id, r.typed_name, r.instead_of_name, r.teams, r.participant_id, r.competition_id, c.name AS event
FROM online_check_in_request r
INNER JOIN competition c ON c.id = r.competition_id
ORDER BY r.id
SQL);

        $places = [];
        foreach ($rows as $row) {
            $isTheirs = $row['participant_id'] !== null && in_array(strtolower($row['participant_id']), $participantIds, true);
            /** @var list<array{name?: null|string, members?: list<array{name?: null|string}>}> $teams */
            $teams = Json::decode($row['teams'], forceArrays: true);
            $texts = [$row['typed_name'], $row['instead_of_name']];

            foreach ($teams as $team) {
                $texts = [...$texts, $team['name'] ?? null, ...array_column($team['members'] ?? [], 'name')];
            }

            if ($isTheirs || array_any($texts, $name->isIn(...))) {
                $places[] = new NamePlace(NamePlaceKind::CheckIn, strtolower($row['id']), array_find($texts, $name->isIn(...)) ?? $row['typed_name'], $row['event'], $isTheirs, strtolower($row['competition_id']));
            }
        }

        return $places;
    }

    /**
     * Places of one name each
     *
     * @param list<string> $participantIds
     *
     * @return list<NamePlace>
     */
    private function others(array $participantIds, NameInText $name): array
    {
        $statements = [
            NamePlaceKind::LeagueEntrant->value => <<<SQL
SELECT e.id, e.name, l.name AS place, NULL AS competition_id, e.league_id, false AS is_theirs
FROM league_entrant e INNER JOIN league l ON l.id = e.league_id ORDER BY e.id
SQL,
            NamePlaceKind::GuestRegistration->value => <<<SQL
SELECT g.id, g.name, c.name AS place, g.competition_id, NULL AS league_id, COALESCE(g.participant_id IN (:participantIds), false) AS is_theirs
FROM guest_registration g INNER JOIN competition c ON c.id = g.competition_id ORDER BY g.id
SQL,
            NamePlaceKind::NamedAtRegistration->value => <<<SQL
SELECT n.id, n.name, c.name AS place, c.id AS competition_id, NULL AS league_id, false AS is_theirs
FROM competition_registration_named_puzzler n
INNER JOIN competition_registration_answer a ON a.id = n.answer_id
INNER JOIN competition_participant cp ON cp.id = a.participant_id
INNER JOIN competition c ON c.id = cp.competition_id ORDER BY n.id
SQL,
            NamePlaceKind::AskedForInTeam->value => <<<SQL
SELECT w.id, w.name, c.name AS place, c.id AS competition_id, NULL AS league_id, COALESCE(w.added_as_id IN (:participantIds), false) AS is_theirs
FROM competition_team_wish w
INNER JOIN competition_team ct ON ct.id = w.team_id
INNER JOIN competition_round cr ON cr.id = ct.round_id
INNER JOIN competition c ON c.id = cr.competition_id ORDER BY w.id
SQL,
            NamePlaceKind::AdvanceRequest->value => <<<SQL
SELECT r.id, r.typed_name AS name, c.name AS place, c.id AS competition_id, NULL AS league_id, COALESCE(r.participant_id IN (:participantIds), false) AS is_theirs
FROM online_advance_request r
INNER JOIN competition_round cr ON cr.id = r.round_id
INNER JOIN competition c ON c.id = cr.competition_id ORDER BY r.id
SQL,
            NamePlaceKind::TableSpot->value => <<<SQL
SELECT s.id, s.player_name AS name, c.name AS place, c.id AS competition_id, NULL AS league_id, false AS is_theirs
FROM table_spot s
INNER JOIN round_table t ON t.id = s.table_id
INNER JOIN table_row tr ON tr.id = t.row_id
INNER JOIN competition_round cr ON cr.id = tr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
WHERE s.player_name IS NOT NULL ORDER BY s.id
SQL,
            NamePlaceKind::GuestLinkRequest->value => <<<SQL
SELECT r.id, r.guest_name AS name, COALESCE(p.name, '#' || UPPER(p.code)) AS place, NULL AS competition_id, NULL AS league_id, false AS is_theirs
FROM guest_link_request r INNER JOIN player p ON p.id = r.requester_id ORDER BY r.id
SQL,
            NamePlaceKind::Stopwatch->value => <<<SQL
SELECT sp.id, sp.guest_name AS name, COALESCE(p.name, '#' || UPPER(p.code)) AS place, NULL AS competition_id, NULL AS league_id, false AS is_theirs
FROM stopwatch_person sp
INNER JOIN stopwatch s ON s.id = sp.stopwatch_id
INNER JOIN player p ON p.id = s.player_id
/* Whoever is gone from it as well - their row keeps the name: gone_at IS NULL or not */
WHERE sp.guest_name IS NOT NULL ORDER BY sp.id
SQL,
            NamePlaceKind::PuzzleChess->value => <<<SQL
SELECT played.id, played.guest_name AS name, COALESCE(p.name, '#' || UPPER(p.code), '-') AS place, NULL AS competition_id, NULL AS league_id, false AS is_theirs
FROM puzzle_chess_player played
INNER JOIN puzzle_chess_game g ON g.id = played.game_id
LEFT JOIN player p ON p.id = g.saved_by_id
WHERE played.guest_name IS NOT NULL ORDER BY played.id
SQL,
            NamePlaceKind::ChampionshipList->value => <<<SQL
SELECT w.id, w.name, '' AS place, NULL AS competition_id, NULL AS league_id, false AS is_theirs
FROM wjpc_participant w ORDER BY w.id
SQL,
        ];

        $places = [];
        foreach ($statements as $kind => $statement) {
            /** @var list<array{id: string, name: string, place: string, competition_id: null|string, league_id: null|string, is_theirs: bool}> $rows */
            $rows = str_contains($statement, ':participantIds')
                ? $this->database->fetchAllAssociative($statement, ...self::idsParameter($participantIds))
                : $this->database->fetchAllAssociative($statement);

            foreach ($rows as $row) {
                if ($row['is_theirs'] || $name->isIn($row['name'])) {
                    $places[] = new NamePlace(
                        NamePlaceKind::from($kind),
                        strtolower($row['id']),
                        $row['name'],
                        $row['place'],
                        $row['is_theirs'],
                        $row['competition_id'] !== null ? strtolower($row['competition_id']) : null,
                        $row['league_id'] !== null ? strtolower($row['league_id']) : null,
                    );
                }
            }
        }

        return $places;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function accounts(NameInText $name): array
    {
        /** @var list<array{id: string, name: string}> $players */
        $players = $this->database->fetchAllAssociative('SELECT id, name FROM player WHERE name IS NOT NULL ORDER BY id');

        return array_values(array_filter($players, static fn (array $player): bool => $name->isIn($player['name'])));
    }

    private function isInPageText(string $participantId, NameInText $name): bool
    {
        /** @var array{name: string, texts: null|string}|false $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT cp.name, CONCAT_WS(' ', c.description, (
    SELECT string_agg(CONCAT_WS(' ', s.title, s.content::text), ' ') FROM competition_page_section s
    WHERE s.competition_id = c.id OR s.series_id = c.series_id
)) AS texts
FROM competition_participant cp INNER JOIN competition c ON c.id = cp.competition_id
WHERE cp.id = :participantId
SQL, ['participantId' => $participantId]);

        return is_array($row) && $name->isIn($row['name']) && mb_stripos((string) $row['texts'], $row['name']) !== false;
    }

    /**
     * @param list<string> $participantIds
     *
     * @return array{array{participantIds: non-empty-list<string>}, array{participantIds: ArrayParameterType::STRING}}
     */
    private static function idsParameter(array $participantIds): array
    {
        // IN () is no SQL: nobody has the nil id
        return [['participantIds' => $participantIds === [] ? [Uuid::NIL] : $participantIds], ['participantIds' => ArrayParameterType::STRING]];
    }
}
