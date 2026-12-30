<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetCoPuzzlers;
use SpeedPuzzling\Web\Query\GetViewerLineUps;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\ViewerLineUpChoices;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;
use SpeedPuzzling\Web\Value\LineUpMember;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The line-ups a viewer may see pair/team estimates for (docs/features/pair-team-predictions/README.md D2, D3, D7):
 * - their own pairs and teams in the co-puzzler picker's order (GetViewerLineUps - GetCoPuzzlers' rule), without the
 *   ones with a member blocked either way and without the ones they archived (the picker's shortcuts rule);
 * - the default pair / team = the first of its kind; the tab the puzzle page opens on = their habit of the last 30 days;
 * - "Choose people…": a new line-up only from visible, registered co-puzzlers with a solo pace (no guest - no pace of
 *   their own), never one blocked either way; the same people as an existing team = that team, an archived one too:
 *   archived means "not among my shortcuts", its history stays theirs.
 *
 * Memoised per request (one statement on the puzzle page however often it is asked) - ResetInterface for worker mode.
 */
final class ViewerLineUps implements ResetInterface
{
    /** "Choose people…" builds a team of at most this many people, the viewer included */
    public const int MAX_NEW_LINE_UP_SIZE = 6;

    /** @var array<string, ViewerLineUpChoices> */
    private array $choices = [];

    public function __construct(
        readonly private GetViewerLineUps $getViewerLineUps,
        readonly private GetCoPuzzlers $getCoPuzzlers,
    ) {
    }

    public function forViewer(PlayerProfile $viewer): ViewerLineUpChoices
    {
        return $this->choices[$viewer->playerId] ??= $this->load($viewer);
    }

    /**
     * Who "Choose people…" offers: the viewer's co-puzzlers and favourites (GetCoPuzzlers' people, its order) who are
     * registered, visible to the viewer (PrivateProfileAccess), not blocked either way and have a solo pace.
     * Two statements (the add form's suggestions + one check) - the chooser only.
     *
     * @return list<LineUpMember>
     */
    public function peopleToChoose(PlayerProfile $viewer): array
    {
        $candidates = [];

        foreach ($this->getCoPuzzlers->forPlayer($viewer->playerId)->people as $person) {
            if ($person->playerId === null || $person->playerCode === null || $person->isHidden) {
                continue;
            }

            $candidates[strtolower($person->playerId)] = $person;
        }

        if ($candidates === []) {
            return [];
        }

        $allowed = array_flip(array_map(strtolower(...), $this->getViewerLineUps->choosable($viewer->playerId, array_keys($candidates))));
        $people = [];

        foreach ($candidates as $playerId => $person) {
            if (isset($allowed[$playerId]) && $person->playerCode !== null) {
                $people[] = LineUpMember::player($playerId, $person->playerCode, $person->label === '#' . $person->playerCode ? null : $person->label, $person->avatar, $person->country);
            }
        }

        return $people;
    }

    /**
     * A line-up from the codes "Choose people…" submitted: every code must be one of peopleToChoose() - else null. The
     * same people as one of the viewer's teams give that team (its history, its name).
     *
     * @param list<string> $codes "#CODE" or "CODE"
     */
    public function newLineUp(PlayerProfile $viewer, array $codes): null|LineUp
    {
        $codes = array_values(array_unique(array_map(static fn (string $code): string => '#' . strtoupper(ltrim(trim($code), '#')), $codes)));

        if ($codes === [] || count($codes) + 1 > self::MAX_NEW_LINE_UP_SIZE) {
            return null;
        }

        $byCode = [];

        foreach ($this->peopleToChoose($viewer) as $person) {
            if ($person->code !== null) {
                $byCode[$person->code] = $person;
            }
        }

        $members = [];
        $playerIds = [$viewer->playerId];

        foreach ($codes as $code) {
            $person = $byCode[$code] ?? null;

            if ($person === null || $person->playerId === null) {
                return null;
            }

            $members[] = $person;
            $playerIds[] = $person->playerId;
        }

        $lineUp = LineUp::create(teamId: null, playerIds: $playerIds, guestCount: 0, name: null, members: $members);

        $choices = $this->forViewer($viewer);

        foreach ([...$choices->lineUps, ...$choices->archived] as $existing) {
            if ($existing->guestCount === 0 && $existing->playerIds === $lineUp->playerIds) {
                return $existing;
            }
        }

        return $lineUp;
    }

    /**
     * "Choose people…" on the Pair tab: every person to choose as a pair with the viewer - the existing pair when they
     * puzzled together (its history), else a new one. Same order as peopleToChoose(). Each person is a pair of its own:
     * the Pair tab never builds a team (Jan 2026-12-12).
     *
     * @param list<LineUpMember> $people peopleToChoose()
     * @return list<LineUp>
     */
    public function pairsWith(PlayerProfile $viewer, array $people): array
    {
        $existing = [];

        $choices = $this->forViewer($viewer);

        foreach ([...$choices->lineUps, ...$choices->archived] as $pair) {
            if ($pair->kind() === LineUpKind::Pair && $pair->guestCount === 0) {
                $existing[implode('|', $pair->playerIds)] = $pair;
            }
        }

        $pairs = [];

        foreach ($people as $person) {
            if ($person->playerId === null) {
                continue;
            }

            $pair = LineUp::create(teamId: null, playerIds: [$viewer->playerId, $person->playerId], guestCount: 0, name: null, members: [$person]);
            $pairs[] = $existing[implode('|', $pair->playerIds)] ?? $pair;
        }

        return $pairs;
    }

    public function reset(): void
    {
        $this->choices = [];
    }

    private function load(PlayerProfile $viewer): ViewerLineUpChoices
    {
        $rows = $this->getViewerLineUps->forPlayer($viewer->playerId);

        if ($rows === []) {
            return ViewerLineUpChoices::none();
        }

        /** @var array<string, array{name: null|string, count: int, last: null|string, archived: bool, playerIds: list<string>, guests: int, members: list<LineUpMember>}> $teams */
        $teams = [];

        foreach ($rows as $row) {
            $teamId = $row['team_id'];

            $teams[$teamId] ??= [
                'name' => $row['team_name'],
                'count' => $row['results_together'],
                'last' => $row['last_together_at'],
                'archived' => $row['archived'],
                'playerIds' => [$viewer->playerId],
                'guests' => 0,
                'members' => [],
            ];

            if ($row['player_id'] === null) {
                $teams[$teamId]['guests']++;
                $teams[$teamId]['members'][] = LineUpMember::guest((string) $row['guest_name']);

                continue;
            }

            $teams[$teamId]['playerIds'][] = $row['player_id'];
            $code = (string) $row['player_code'];
            $teams[$teamId]['members'][] = $row['player_hidden']
                ? LineUpMember::masked($code)
                : LineUpMember::player($row['player_id'], $code, $row['player_name'], $row['player_avatar'], CountryCode::fromCode($row['player_country']));
        }

        $lineUps = [];
        $archived = [];

        foreach ($teams as $teamId => $team) {
            $lineUp = LineUp::create(
                teamId: $teamId,
                playerIds: $team['playerIds'],
                guestCount: $team['guests'],
                name: $team['name'],
                members: $team['members'],
                resultsTogether: $team['count'],
                lastTogetherAt: $team['last'] !== null ? new DateTimeImmutable($team['last']) : null,
                archived: $team['archived'],
            );

            // Kept out of the viewer's shortcuts (PuzzlingTeamArchive) - the picker's rule
            if ($team['archived']) {
                $archived[] = $lineUp;
            } else {
                $lineUps[] = $lineUp;
            }
        }

        $defaultPair = null;
        $defaultTeam = null;

        foreach ($lineUps as $lineUp) {
            if ($lineUp->kind() === LineUpKind::Pair) {
                $defaultPair ??= $lineUp;
            } else {
                $defaultTeam ??= $lineUp;
            }
        }

        $tab = self::habit($rows[0]['habit']);

        if (($tab === LineUpKind::Pair && $defaultPair === null) || ($tab === LineUpKind::Team && $defaultTeam === null)) {
            $tab = LineUpKind::Solo;
        }

        return new ViewerLineUpChoices($lineUps, $defaultPair, $defaultTeam, $tab->value, self::kinds($rows[0]['habit']), $archived);
    }

    /**
     * The kinds the viewer is in, whether offered here or left out
     *
     * @return list<LineUpKind>
     */
    private static function kinds(null|string $json): array
    {
        $known = is_string($json) ? json_decode($json, true) : null;

        return array_values(array_filter(
            [LineUpKind::Pair, LineUpKind::Team],
            static fn (LineUpKind $kind): bool => is_array($known) && ($known['in_' . $kind->value] ?? false) === true,
        ));
    }

    /**
     * D3: the kind of most of the last 30 days' results - solo on a tie and without results
     */
    public static function habit(null|string $json): LineUpKind
    {
        $counts = is_string($json) ? json_decode($json, true) : null;

        if (!is_array($counts)) {
            return LineUpKind::Solo;
        }

        $solo = is_int($counts['solo'] ?? null) ? $counts['solo'] : 0;
        $pair = is_int($counts['pair'] ?? null) ? $counts['pair'] : 0;
        $team = is_int($counts['team'] ?? null) ? $counts['team'] : 0;

        if ($pair > $solo && $pair > $team) {
            return LineUpKind::Pair;
        }

        if ($team > $solo && $team > $pair) {
            return LineUpKind::Team;
        }

        return LineUpKind::Solo;
    }
}
