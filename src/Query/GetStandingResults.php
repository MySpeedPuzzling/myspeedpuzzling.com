<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Bracket\Bracket;
use SpeedPuzzling\Web\Results\CompetitionStandingOverview;
use SpeedPuzzling\Web\Results\PublicStandingRow;
use SpeedPuzzling\Web\Results\PublicStandingTable;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Results\RoundChallengeTime;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Results\RoundResultEntryMember;
use SpeedPuzzling\Web\Results\StandingRoundColumn;
use SpeedPuzzling\Web\Results\StandingRow;
use SpeedPuzzling\Web\Results\StandingTable;
use SpeedPuzzling\Web\Services\CompetitionToolkit\BracketLayout;
use SpeedPuzzling\Web\Services\CompetitionToolkit\StandingCalculator;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Value\CompetitionLineupId;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundPuzzleLabel;
use SpeedPuzzling\Web\Value\StandingEntrant;
use SpeedPuzzling\Web\Value\StandingEntryInput;
use SpeedPuzzling\Web\Value\StandingRoundInput;

/**
 * A standing computed for the organiser (competition toolkit A6, A-round-formats.md §3.4 "Organiser view"): over every
 * round of it, published or not - "provisional" until all are published. Entries and their in-round ranks are the
 * organiser tools' own (GetRoundResultEntries: people going to the event, the official ranking), so the preview agrees
 * with the desk. A round counts once anything is recorded in it (a result or did not start) - a round not played yet
 * makes nobody "missing".
 *
 * The public view (A7, publicView()) reads the entries only through OfficialEntrantsView: published rounds only, ranked
 * results only (did not start and no result are "missing" either way, like for the organiser), private players masked,
 * people removed from the event left out. It ranks every entrant with the same StandingCalculator::sum() and drops the
 * rows hidden from the viewer only after that, without renumbering - so with every round published its ranks are the
 * organiser's preview's.
 *
 * Statements: the event's rounds (with their piece totals), then GetRoundResultEntries per round of the standing
 * (organiser) or at most two for all its published rounds (public).
 *
 * A standing limited to one division (real events L2a, shared-puzzles-and-divisions.md D7) reads every round through
 * StandingRoundInput::forDivision(): only the entries carrying its division count (an entrant whose division differs
 * between rounds counts only where it is in it), a round counts once something of the division is recorded / ranked
 * there, and each cell shows the place within the division. No statement more - the entries carry their division.
 *
 * A `stages` standing (competition toolkit v2 S5, StandingCalculator::stages()) reads its rounds from the bracket of its
 * category - BracketLayout over the declared advancement steps and GetBracketRounds, the bracket page's own layout (+2
 * statements: the steps, the rounds in schedule order). No bracket (no valid step of the category, steps clashing) =
 * no rows and `stages: []`. Organiser: every bracket round, a stage classified once each of its rounds has somebody in
 * it. Public: published rounds only, a stage classified once all its rounds are published; the same entrants view, the
 * same hidden-after-ranking rule (after the numbering).
 *
 * @phpstan-type RoundRow array{id: string, name: string, slug: null|string, category: string, minutes_limit: null|int, published: bool, puzzle_format: string, puzzles_to_solve: null|int, puzzles_count: int, pieces_total: null|int, pieces_by_round_puzzle: array<string, int>, labels_by_round_puzzle: array<string, string>}
 */
readonly final class GetStandingResults
{
    public function __construct(
        private Connection $database,
        private GetRoundResultEntries $getRoundResultEntries,
        private OfficialEntrantsView $officialEntrantsView,
        private GetCompetitionAdvancementSteps $getCompetitionAdvancementSteps,
        private GetBracketRounds $getBracketRounds,
    ) {
    }

    /**
     * @param bool $organiser false = a referee: no profile codes of private players
     */
    public function organiserView(CompetitionStandingOverview $standing, bool $organiser = true): StandingTable
    {
        if ($standing->isStages()) {
            return $this->organiserStagesView($standing, $organiser);
        }

        $roundsById = $this->rounds($standing->competitionId);
        $columns = [];
        $inputs = [];
        $skipped = 0;

        foreach ($standing->roundIds as $roundId) {
            $round = $roundsById[$roundId] ?? null;

            if ($round === null || $round['category'] !== $standing->category->value) {
                $skipped++;

                continue;
            }

            $isPick = $round['puzzle_format'] === RoundPuzzleFormat::Pick->value;
            $entries = array_map(
                fn (RoundResultEntry $entry): StandingEntryInput => $this->input($standing->competitionId, $entry, $isPick ? $entry->piecesCount : $round['pieces_total'], $organiser, $isPick ? RoundChallengeTime::listOf($entry->puzzles, $round['puzzles_to_solve'], $round['labels_by_round_puzzle']) : [], $standing->division !== null),
                $this->getRoundResultEntries->forRound($roundId),
            );
            // as_zero_pieces: an entrant without a result is a no-show once the round's results are published
            $input = new StandingRoundInput($roundId, $round['minutes_limit'], StandingCalculator::anyRecorded($entries), $entries, final: $round['published'], noShowPiecesCount: self::noShowPiecesCount($round));

            // A standing of one division (real events L2a): only the division's entries
            if ($standing->division !== null) {
                $input = $input->forDivision($standing->division->id);
            }

            $columns[] = self::column($round, $input->counted, array_any($input->entries, static fn (StandingEntryInput $entry): bool => $entry->result->isUnfinished()));
            $inputs[] = $input;
        }

        return new StandingTable(
            standing: $standing,
            rounds: $columns,
            rows: StandingCalculator::sum($standing->rules, $inputs),
            skippedRounds: $skipped,
            includesUnpublished: true,
        );
    }

    /**
     * The standing as the public page shows it to one viewer (competition toolkit A7, A-round-formats.md §3.4). Whether
     * the standing is published and the event public is the caller's business; this counts only the rounds whose
     * official results are published and have something ranked - the others show "–" and make nobody "missing".
     *
     * @param bool $asGuest the viewer-independent guest view (competition toolkit v2 S1, PublicStandingSnapshots - cached
     *     and shared by the public JSON and the displays): the blocklist and the allow list of whoever is signed in are
     *     ignored explicitly - HiddenPlayers / PrivateProfileAccess read the signed-in user, not $viewerPlayerId
     */
    public function publicView(CompetitionStandingOverview $standing, null|string $viewerPlayerId, bool $asGuest = false): PublicStandingTable
    {
        if ($standing->isStages()) {
            return $this->publicStagesView($standing, $viewerPlayerId, $asGuest);
        }

        $roundsById = $this->rounds($standing->competitionId);

        /** @var array<string, RoundRow> $included */
        $included = [];
        $skipped = 0;

        foreach ($standing->roundIds as $roundId) {
            $round = $roundsById[$roundId] ?? null;

            if ($round === null || $round['category'] !== $standing->category->value) {
                $skipped++;

                continue;
            }

            $included[$roundId] = $round;
        }

        $published = array_filter($included, static fn (array $round): bool => $round['published']);
        $officialByRound = $published !== []
            ? $this->officialEntrantsView->forRounds(
                array_map(static fn (array $round): RoundCategory => RoundCategory::from($round['category']), $published),
                $asGuest ? null : $viewerPlayerId,
                keepHidden: true,
                asGuest: $asGuest,
            )
            : [];

        $columns = [];
        $inputs = [];
        /** @var array<string, PublishedRoundEntry> $latest key => the entry of the latest round it is in */
        $latest = [];
        /** @var array<string, bool> $hidden */
        $hidden = [];

        foreach ($included as $roundId => $round) {
            $roundId = (string) $roundId;
            $official = $officialByRound[$roundId] ?? null;
            $counted = $official !== null && $official->isEmpty() === false;
            $entries = [];

            foreach ($official->entries ?? [] as $entry) {
                $key = self::publicKey($standing->competitionId, $entry);
                $entryInput = self::publicInput($round, $key, $entry, $standing->division !== null);
                $entries[] = $entryInput;

                // A standing of one division (real events L2a): name, people and the hidden flag come from its entries only
                if ($standing->division === null || $entryInput->divisionId === strtolower($standing->division->id)) {
                    $latest[$key] = $entry;
                    $hidden[$key] = ($hidden[$key] ?? false) || $entry->hiddenFromViewer;
                }
            }

            $input = new StandingRoundInput($roundId, $round['minutes_limit'], $counted, $entries, noShowPiecesCount: self::noShowPiecesCount($round));

            if ($standing->division !== null) {
                $input = $input->forDivision($standing->division->id);
            }

            $columns[] = self::column($round, $input->counted, array_any($input->entries, static fn (StandingEntryInput $entry): bool => $entry->result->isUnfinished()));
            $inputs[] = $input;
        }

        $rows = StandingCalculator::sum($standing->rules, $inputs);

        // Hidden AFTER ranking - everybody else keeps the standing's places (docs/features/player-blocklist.md)
        $visible = array_values(array_filter($rows, static fn (StandingRow $row): bool => ($hidden[$row->key] ?? false) === false));

        return new PublicStandingTable(
            table: new StandingTable(
                standing: $standing,
                rounds: $columns,
                rows: $visible,
                skippedRounds: $skipped,
                includesUnpublished: false,
            ),
            rows: array_map(static function (StandingRow $row) use ($latest): PublicStandingRow {
                $entry = $latest[$row->key];

                return new PublicStandingRow(
                    row: $row,
                    entrants: $entry->entrants,
                    isTeam: $entry->isTeam,
                    teamName: $entry->teamName,
                    isViewers: $entry->isViewers,
                );
            }, $visible),
        );
    }

    /**
     * The organiser's `stages` standing: every round of the category's bracket, published or not (GetRoundResultEntries
     * per round, like the sum preview); a round counts once somebody is in it.
     */
    private function organiserStagesView(CompetitionStandingOverview $standing, bool $organiser): StandingTable
    {
        $bracket = $this->bracketOf($standing);

        if ($bracket === null) {
            return new StandingTable(standing: $standing, rounds: [], rows: [], skippedRounds: 0, includesUnpublished: true, stages: []);
        }

        $roundsById = $this->rounds($standing->competitionId);

        $columns = [];
        $inputs = [];

        foreach ($bracket->rounds() as $bracketRound) {
            $roundId = strtolower($bracketRound->id);
            $round = $roundsById[$roundId] ?? null;

            if ($round === null) {
                continue;
            }

            $isPick = $round['puzzle_format'] === RoundPuzzleFormat::Pick->value;
            $entries = array_map(
                fn (RoundResultEntry $entry): StandingEntryInput => $this->input($standing->competitionId, $entry, $isPick ? $entry->piecesCount : $round['pieces_total'], $organiser, $isPick ? RoundChallengeTime::listOf($entry->puzzles, $round['puzzles_to_solve'], $round['labels_by_round_puzzle']) : []),
                $this->getRoundResultEntries->forRound($roundId),
            );
            $counted = $entries !== [];

            $columns[] = self::column($round, $counted, array_any($entries, static fn (StandingEntryInput $entry): bool => $entry->result->isUnfinished()));
            $inputs[$roundId] = new StandingRoundInput($roundId, $round['minutes_limit'], $counted, $entries);
        }

        return new StandingTable(
            standing: $standing,
            rounds: $columns,
            rows: StandingCalculator::stages($bracket, $inputs, $standing->numberedAcrossStages),
            skippedRounds: 0,
            includesUnpublished: true,
            stages: StandingCalculator::stageList($bracket, $inputs),
        );
    }

    /**
     * The public `stages` standing for one viewer: the bracket's published rounds only (OfficialEntrantsView - ranked
     * results, private players masked, removed people left out), a stage classified once all its rounds are published;
     * the rows hidden from the viewer dropped after the numbering, without renumbering.
     */
    private function publicStagesView(CompetitionStandingOverview $standing, null|string $viewerPlayerId, bool $asGuest): PublicStandingTable
    {
        $bracket = $this->bracketOf($standing);

        if ($bracket === null) {
            return new PublicStandingTable(
                table: new StandingTable(standing: $standing, rounds: [], rows: [], skippedRounds: 0, includesUnpublished: false, stages: []),
                rows: [],
            );
        }

        $roundsById = $this->rounds($standing->competitionId);

        /** @var array<string, RoundRow> $included */
        $included = [];
        foreach ($bracket->rounds() as $bracketRound) {
            $roundId = strtolower($bracketRound->id);

            if (isset($roundsById[$roundId])) {
                $included[$roundId] = $roundsById[$roundId];
            }
        }

        $published = array_filter($included, static fn (array $round): bool => $round['published']);
        $officialByRound = $published !== []
            ? $this->officialEntrantsView->forRounds(
                array_map(static fn (array $round): RoundCategory => RoundCategory::from($round['category']), $published),
                $asGuest ? null : $viewerPlayerId,
                keepHidden: true,
                asGuest: $asGuest,
            )
            : [];

        $columns = [];
        $inputs = [];
        /** @var array<string, array<string, PublishedRoundEntry>> $byRound round id => key => its entry there */
        $byRound = [];
        /** @var array<string, bool> $hidden */
        $hidden = [];

        foreach ($included as $roundId => $round) {
            $roundId = (string) $roundId;
            $entries = [];

            foreach ($officialByRound[$roundId]->entries ?? [] as $entry) {
                $key = self::publicKey($standing->competitionId, $entry);
                $entries[] = self::publicInput($round, $key, $entry);
                $current = $byRound[$roundId][$key] ?? null;

                if ($current === null || OfficialResultsRanking::compare($entry->result, $current->result) < 0) {
                    $byRound[$roundId][$key] = $entry;
                }

                $hidden[$key] = ($hidden[$key] ?? false) || $entry->hiddenFromViewer;
            }

            $columns[] = self::column($round, $round['published'], array_any($entries, static fn (StandingEntryInput $entry): bool => $entry->result->isUnfinished()));
            $inputs[$roundId] = new StandingRoundInput($roundId, $round['minutes_limit'], $round['published'], $entries);
        }

        $rows = StandingCalculator::stages($bracket, $inputs, $standing->numberedAcrossStages);

        // Hidden AFTER the numbering - everybody else keeps the classification's places
        $visible = array_values(array_filter($rows, static fn (StandingRow $row): bool => ($hidden[$row->key] ?? false) === false));

        return new PublicStandingTable(
            table: new StandingTable(
                standing: $standing,
                rounds: $columns,
                rows: $visible,
                skippedRounds: 0,
                includesUnpublished: false,
                stages: StandingCalculator::stageList($bracket, $inputs),
            ),
            rows: array_map(static function (StandingRow $row) use ($byRound): PublicStandingRow {
                // The row's people as its stage round (the one round of its perRound) shows them
                $entry = $byRound[(string) array_key_first($row->perRound)][$row->key];

                return new PublicStandingRow(
                    row: $row,
                    entrants: $entry->entrants,
                    isTeam: $entry->isTeam,
                    teamName: $entry->teamName,
                    isViewers: $entry->isViewers,
                );
            }, $visible),
        );
    }

    /**
     * The bracket of the standing's category - the public bracket page's own layout (BracketLayout); null without one.
     */
    private function bracketOf(CompetitionStandingOverview $standing): null|Bracket
    {
        $steps = $this->getCompetitionAdvancementSteps->ofCompetition($standing->competitionId);

        if ($steps === []) {
            return null;
        }

        $brackets = BracketLayout::of($steps, $this->getBracketRounds->ofCompetition($standing->competitionId));

        return array_find($brackets, static fn (Bracket $bracket): bool => $bracket->category === $standing->category);
    }

    /**
     * @param RoundRow $round
     */
    private static function publicInput(array $round, string $key, PublishedRoundEntry $entry, bool $ofDivision = false): StandingEntryInput
    {
        return new StandingEntryInput(
            key: $key,
            result: $entry->result,
            // A standing of one division (real events L2a) shows the place within the division
            rank: $ofDivision ? $entry->divisionRank : $entry->rank,
            piecesCount: self::publicPiecesCount($round, $entry),
            name: $entry->teamName ?? implode(', ', array_map(static fn (PublishedRoundEntrant $entrant): string => $entrant->playerName, $entry->entrants)),
            countries: self::countries($entry->entrants),
            entrants: array_map(static fn (PublishedRoundEntrant $entrant): StandingEntrant => new StandingEntrant(
                name: $entrant->playerName,
                country: $entrant->playerCountry?->name,
                playerId: $entrant->playerId,
                playerCode: $entrant->playerId !== null ? $entrant->linkedPlayerCode : null,
            ), $entry->entrants),
            missingPieces: $entry->missingPieces,
            challengeTimes: $round['puzzle_format'] === RoundPuzzleFormat::Pick->value
                ? RoundChallengeTime::listOf($entry->puzzles, $round['puzzles_to_solve'], $round['labels_by_round_puzzle'])
                : [],
            qualified: $entry->qualified,
            divisionId: $entry->division !== null ? strtolower($entry->division->id) : null,
        );
    }

    /**
     * @return array<string, RoundRow>
     */
    private function rounds(string $competitionId): array
    {
        $roundsById = [];

        $labelOrder = $this->labelOrder();
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    r.id,
    r.name,
    r.slug,
    r.category,
    r.minutes_limit,
    r.results_published_at IS NOT NULL AS published,
    r.puzzle_format,
    r.puzzles_to_solve,
    (SELECT COUNT(*) FROM competition_round_puzzle crp WHERE crp.round_id = r.id) AS puzzles_count,
    (SELECT CASE WHEN bool_and(p.pieces_count > 0) THEN SUM(p.pieces_count) END FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = r.id) AS pieces_total,
    (SELECT json_object_agg(crp.id, p.pieces_count) FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = r.id) AS pieces_by_round_puzzle,
    CASE WHEN r.puzzle_format = 'pick' AND r.puzzles_to_solve >= 2 THEN (
        SELECT json_object_agg(placed.id, json_build_array(placed.place, placed.label))
        FROM (
            SELECT crp.id, crp.label, ROW_NUMBER() OVER (ORDER BY {$labelOrder}) AS place
            FROM competition_round_puzzle crp
            WHERE crp.round_id = r.id
        ) placed
    ) END AS labels_by_round_puzzle
FROM competition_round r
WHERE r.competition_id = :competitionId
SQL, ['competitionId' => $competitionId]);

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, slug: null|string, category: string, minutes_limit: null|int, published: bool, puzzle_format: string, puzzles_to_solve: null|int, puzzles_count: int|string, pieces_total: null|int|string, pieces_by_round_puzzle: null|string, labels_by_round_puzzle: null|string} $row */
            $pieces = $row['pieces_by_round_puzzle'] !== null ? json_decode($row['pieces_by_round_puzzle'], true, flags: JSON_THROW_ON_ERROR) : [];
            $places = $row['labels_by_round_puzzle'] !== null ? json_decode($row['labels_by_round_puzzle'], true, flags: JSON_THROW_ON_ERROR) : [];
            $labels = [];

            // A solve-all block's challenge labels (real events W4): the organiser's label, or the letter of its place
            foreach (is_array($places) ? $places : [] as $roundPuzzleId => $place) {
                if (is_array($place) && is_numeric($place[0] ?? null)) {
                    $labels[strtolower((string) $roundPuzzleId)] = RoundPuzzleLabel::effective(is_string($place[1] ?? null) ? $place[1] : null, (int) $place[0]);
                }
            }

            $roundsById[strtolower($row['id'])] = [
                ...$row,
                'puzzles_count' => (int) $row['puzzles_count'],
                'pieces_total' => $row['pieces_total'] !== null ? (int) $row['pieces_total'] : null,
                'pieces_by_round_puzzle' => is_array($pieces) ? array_map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0, $pieces) : [],
                'labels_by_round_puzzle' => $labels,
            ];
        }

        /** @var array<string, RoundRow> $roundsById */
            return $roundsById;
    }

    /**
     * The order of a round's puzzles (RoundPuzzleLabel::sqlOrder()) - their places, the letters of unlabelled ones
     */
    private function labelOrder(): string
    {
        return RoundPuzzleLabel::sqlOrder('crp');
    }

    /**
     * @param RoundRow $round
     */
    private static function column(array $round, bool $counted, bool $hasUnfinished): StandingRoundColumn
    {
        return new StandingRoundColumn(
            id: strtolower($round['id']),
            name: $round['name'],
            slug: $round['slug'],
            minutesLimit: $round['minutes_limit'],
            published: $round['published'],
            counted: $counted,
            piecesUnknown: $round['pieces_total'] === null,
            hasUnfinished: $hasUnfinished,
        );
    }

    /**
     * The entrant across rounds - the same keys as the organiser's input(): the participant (solo), the exact set of
     * members (pair/team), else the pair/team row itself.
     */
    private static function publicKey(string $competitionId, PublishedRoundEntry $entry): string
    {
        if ($entry->isTeam === false && count($entry->participantIds) === 1) {
            return 'p:' . $entry->participantIds[0];
        }

        return $entry->participantIds !== []
            ? 'l:' . CompetitionLineupId::of($competitionId, $entry->participantIds)
            : 't:' . $entry->ref->id;
    }

    /**
     * What the entry places when it finishes - like GetRoundResultEntries: a `pick` entry with all K chosen its puzzles,
     * else the round's K biggest; every other round all its puzzles.
     *
     * @param RoundRow $round
     */
    private static function publicPiecesCount(array $round, PublishedRoundEntry $entry): null|int
    {
        if ($round['puzzle_format'] !== RoundPuzzleFormat::Pick->value || $round['puzzles_to_solve'] === null) {
            return $round['pieces_total'];
        }

        $pieces = $round['pieces_by_round_puzzle'];

        return $entry->puzzles !== null && count($entry->puzzles->items) === $round['puzzles_to_solve']
            ? $entry->puzzles->piecesCount($pieces)
            : RoundEntryPuzzles::roundPiecesBound($round['puzzles_to_solve'], $pieces);
    }

    /**
     * The pieces of a no-show (as_zero_pieces, world-series-rules.md §4.2): the round's pieces; a `pick` round's K largest
     * puzzles - a no-show is never better off than anybody who sat down. null = unknown (no penalty part).
     *
     * @param RoundRow $round
     */
    private static function noShowPiecesCount(array $round): null|int
    {
        if ($round['puzzle_format'] !== RoundPuzzleFormat::Pick->value || $round['puzzles_to_solve'] === null || $round['pieces_by_round_puzzle'] === []) {
            return $round['pieces_total'];
        }

        return RoundEntryPuzzles::roundPiecesBound($round['puzzles_to_solve'], $round['pieces_by_round_puzzle']);
    }

    /**
     * @param list<PublishedRoundEntrant> $entrants
     * @return list<string>
     */
    private static function countries(array $entrants): array
    {
        $countries = [];

        foreach ($entrants as $entrant) {
            if ($entrant->playerCountry !== null && !in_array($entrant->playerCountry->name, $countries, true)) {
                $countries[] = $entrant->playerCountry->name;
            }
        }

        return $countries;
    }

    /**
     * @param list<RoundChallengeTime> $challengeTimes
     */
    private function input(string $competitionId, RoundResultEntry $entry, null|int $piecesCount, bool $organiser, array $challengeTimes = [], bool $ofDivision = false): StandingEntryInput
    {
        // A standing of one division (real events L2a) shows the place within the division
        $rank = $ofDivision ? $entry->divisionRank : $entry->rank;
        $divisionId = $entry->division !== null ? strtolower($entry->division->id) : null;

        if ($entry->participantId !== null) {
            return new StandingEntryInput(
                key: 'p:' . strtolower($entry->participantId),
                result: $entry->result,
                rank: $rank,
                piecesCount: $piecesCount,
                name: $entry->displayName(),
                countries: $entry->countries,
                entrants: [new StandingEntrant(
                    name: $entry->name ?? $entry->displayName(),
                    country: $entry->country,
                    playerId: $entry->playerId,
                    playerCode: $organiser || $entry->playerIsPrivate === false ? $entry->playerCode : null,
                )],
                missingPieces: $entry->missingPieces,
                challengeTimes: $challengeTimes,
                qualified: $entry->isQualified(),
                divisionId: $divisionId,
            );
        }

        $participantIds = $entry->participantIds();

        return new StandingEntryInput(
            // The exact set of people - a substitute makes another line-up; a pair/team without people is its own
            key: $participantIds !== [] ? 'l:' . CompetitionLineupId::of($competitionId, $participantIds) : 't:' . $entry->ref->id,
            result: $entry->result,
            rank: $rank,
            piecesCount: $piecesCount,
            name: $entry->displayName(),
            countries: $entry->countries,
            entrants: array_map(static fn (RoundResultEntryMember $member): StandingEntrant => new StandingEntrant(
                name: $member->name,
                country: $member->country,
                playerId: $member->playerId,
                playerCode: $organiser || $member->playerIsPrivate === false ? $member->playerCode : null,
            ), $entry->members),
            missingPieces: $entry->missingPieces,
            challengeTimes: $challengeTimes,
            qualified: $entry->isQualified(),
            divisionId: $divisionId,
        );
    }
}
