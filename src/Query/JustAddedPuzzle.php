<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\Ean;

/**
 * May the player who just added a puzzle say themselves that it is one that was here already ("Yes, the same" after a
 * scanned barcode, docs/features/puzzles-needing-improvement.md "Is it the same puzzle?") - so that the two are merged at
 * once, without a moderator? Only when nobody can lose anything by it (Jan, 2026-12-30): they added it a moment ago, the
 * barcode names exactly one other puzzle, a confirmed one with the same brand and pieces, and everything on the new one is
 * their own. In every other case a moderator decides.
 *
 * What may be on the new puzzle is a list of what is allowed: every column of the database that names a puzzle is in
 * ATTACHED with the rows that call for a moderator, and JustAddedPuzzleCoverageTest fails for a column that is not. When in
 * doubt a new one is ANYTHING.
 *
 * Read in the merge's transaction, after its rows are locked (ApprovePuzzleMergeRequestHandler), and before that for the
 * words of the card. Never shown: it counts hidden puzzles and other people's rows.
 */
readonly final class JustAddedPuzzle
{
    /** How long after adding a puzzle it counts as just added */
    public const string JUST_ADDED = '48 hours';

    /** Any row calls for a moderator, the player's own as well: somebody else has a part in it, or a moderator worked on it */
    private const string ANYTHING = 'TRUE';

    /**
     * Column => the condition of the rows (x) that call for a moderator, for the new puzzle's rows. False: none does, for the
     * reason beside it.
     */
    public const array ATTACHED = [
        // The player's own things: only somebody else's call for a moderator
        'puzzle_solving_time.puzzle_id' => 'x.player_id IS DISTINCT FROM :playerId OR EXISTS (SELECT 1 FROM puzzling_team_member member WHERE member.team_id = x.puzzling_team_id AND member.player_id IS NOT NULL AND member.player_id <> :playerId)',
        'hidden_result.puzzle_id' => 'x.player_id <> :playerId OR EXISTS (SELECT 1 FROM jsonb_array_elements_text(x.member_player_ids) member(player_id) WHERE lower(member.player_id) <> CAST(:playerId AS text))',
        // A club's collection, or one other people add to (without an id: the player's main one)
        'collection_item.puzzle_id' => "x.player_id <> :playerId OR EXISTS (SELECT 1 FROM collection c WHERE c.id = x.collection_id AND (c.organization_id IS NOT NULL OR c.player_id <> :playerId)) OR EXISTS (SELECT 1 FROM collection_viewer v WHERE v.owner_id = x.player_id AND v.collection_id IS NOT DISTINCT FROM x.collection_id AND v.level <> 'see') OR EXISTS (SELECT 1 FROM collection_librarian l WHERE l.collection_id = x.collection_id)",
        'wish_list_item.puzzle_id' => 'x.player_id <> :playerId',
        'previously_owned_puzzle.puzzle_id' => 'x.player_id <> :playerId',
        'stopwatch.puzzle_id' => 'x.player_id <> :playerId',

        // Somebody else has a part in it
        'borrow_request_item.puzzle_id' => self::ANYTHING,
        'competition_round_puzzle.puzzle_id' => self::ANYTHING,
        'conversation.puzzle_id' => self::ANYTHING,
        'event_collection_entry.puzzle_id' => self::ANYTHING,
        'league_division_puzzle.puzzle_id' => self::ANYTHING,
        'league_planned_puzzle.puzzle_id' => self::ANYTHING,
        'league_puzzle_set_item.puzzle_id' => self::ANYTHING,
        'lent_puzzle.puzzle_id' => self::ANYTHING,
        'lent_puzzle_transfer.puzzle_id' => self::ANYTHING,
        'listing_request_item.puzzle_id' => self::ANYTHING,
        'listing_request_offer.puzzle_id' => self::ANYTHING,
        // A game of two, kept
        'puzzle_chess_game.puzzle_id' => self::ANYTHING,
        'puzzle_qa_entry.puzzle_id' => self::ANYTHING,
        'sell_swap_list_item.puzzle_id' => self::ANYTHING,
        'sell_swap_list_item_box_puzzle.puzzle_id' => self::ANYTHING,
        'sold_swapped_item.puzzle_id' => self::ANYTHING,
        'sold_swapped_item_box_puzzle.puzzle_id' => self::ANYTHING,

        // An import paired a puzzle of somebody's file with it
        'data_import_puzzle.puzzle_id' => self::ANYTHING,
        'import_puzzle_decision.puzzle_id' => self::ANYTHING,
        'unlisted_pairing.puzzle_id' => self::ANYTHING,
        'unlisted_puzzle.paired_puzzle_id' => self::ANYTHING,

        // A moderator worked on it, or is asked to
        'box_text_mismatch_decision.puzzle_id' => self::ANYTHING,
        'puzzle_box_change_request.puzzles_to_add' => self::ANYTHING,
        'puzzle_box_change_request.puzzles_to_remove' => self::ANYTHING,
        'puzzle_box_item.puzzle_id' => self::ANYTHING,
        'puzzle_box_separation_item.puzzle_id' => self::ANYTHING,
        'puzzle_box_suggestion.puzzle_ids' => self::ANYTHING,
        'puzzle_change_request.puzzle_id' => self::ANYTHING,
        'puzzle_change_request.merged_from_puzzle_id' => self::ANYTHING,
        // Whoever reported it, whatever was decided - only the player's own "Yes, the same" being answered now is no other one
        'puzzle_merge_request.reported_duplicate_puzzle_ids' => 'x.id <> :mergeRequestId',
        'puzzle_merge_request.source_puzzle_id' => 'x.id <> :mergeRequestId',
        'puzzle_merge_request.survivor_puzzle_id' => 'x.id <> :mergeRequestId',
        'puzzle_merge_request.merged_puzzle_ids' => 'x.id <> :mergeRequestId',
        // Approving a new puzzle says it is a good record, not that it is no copy
        'puzzle_moderation_decision.puzzle_id' => "x.action <> 'puzzle_approved'",
        'puzzle_picture.puzzle_id' => self::ANYTHING,
        'puzzle_tag_correction.puzzle_id' => self::ANYTHING,
        'suspicious_time_decision.puzzle_id' => self::ANYTHING,
        'suspicious_time_puzzle_confirmation.puzzle_id' => self::ANYTHING,
        'tag_puzzle.puzzle_id' => self::ANYTHING,

        // Another puzzle became this one
        'puzzle_merge_audit.survivor_puzzle_id' => self::ANYTHING,
        'puzzle_redirect.old_puzzle_id' => self::ANYTHING,
        'puzzle_redirect.survivor_puzzle_id' => self::ANYTHING,

        // Worked out by the system from the picture, the names and the results - worked out again for the older puzzle
        'box_text_mismatch.puzzle_id' => false,
        'candidate_picture_projection.puzzle_id' => false,
        'candidate_puzzle_evidence.puzzle_id' => false,
        'candidate_puzzle_prior.puzzle_id' => false,
        'difficulty_prior_puzzle.puzzle_id' => false,
        'duplicate_puzzle_signal.puzzle_a_id' => false,
        'duplicate_puzzle_signal.puzzle_b_id' => false,
        'group_prediction_puzzle_state.puzzle_id' => false,
        'player_rating_entry.puzzle_id' => false,
        'puzzle_difficulty.puzzle_id' => false,
        'puzzle_difficulty_estimate.puzzle_id' => false,
        'puzzle_embedding.puzzle_id' => false,
        'puzzle_image_analysis.puzzle_id' => false,
        'puzzle_image_analysis_claim.puzzle_id' => false,
        'puzzle_rating_times.puzzle_id' => false,
        'puzzle_statistics.puzzle_id' => false,
        'puzzle_tag.puzzle_id' => false,
        'puzzle_tag_state.puzzle_id' => false,
        'xp_solve_tier.puzzle_id' => false,
        // A note that a result was not saved twice
        'result_duplicate_prevention.puzzle_id' => false,
        // Only a suggestion the system made to somebody - read through the redirect, like after every merge
        'unlisted_puzzle.refused_suggestion_puzzle_id' => false,
        'unlisted_puzzle.suggested_puzzle_id' => false,
        // Only that a wish and an offer met - both are counted themselves
        'told_wishlist_offer.puzzle_id' => false,
        // Compared with the older puzzle's artists (record())
        'puzzle_artist.puzzle_id' => false,
        // Only ever a puzzle of the round (competition_round_puzzle)
        'competition_participant_round.result_puzzles' => false,
        'competition_team.result_puzzles' => false,
        'competition_time_proposal.puzzle_choice' => false,
        // No puzzle of the catalogue: a row of an import, an id as a file had it, a box, a photo's data
        'data_import_pile_answer.last_puzzle_id' => false,
        'data_import_puzzle.own_puzzle_id' => false,
        'data_import_row.import_puzzle_id' => false,
        'puzzle_box_change_request.puzzle_box_id' => false,
        'puzzle_solving_time.finished_puzzle_photo_upload_metadata' => false,
    ];

    /** The columns that hold a list of ids */
    private const array LISTS = [
        'puzzle_box_change_request.puzzles_to_add',
        'puzzle_box_change_request.puzzles_to_remove',
        'puzzle_box_suggestion.puzzle_ids',
        'puzzle_merge_request.reported_duplicate_puzzle_ids',
        'puzzle_merge_request.merged_puzzle_ids',
    ];

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private FindPuzzlesByExactEan $findPuzzlesByExactEan,
    ) {
    }

    /**
     * @param null|string $mergeRequestId The player's own report being answered now - no report by somebody else
     *
     * @return list<string> What calls for a moderator - empty: the player may join the two themselves
     */
    public function needsModeratorBecause(string $newPuzzleId, string $olderPuzzleId, string $playerId, string $scannedEan, null|string $mergeRequestId = null): array
    {
        [$newPuzzleId, $olderPuzzleId, $playerId] = [strtolower($newPuzzleId), strtolower($olderPuzzleId), strtolower($playerId)];
        $ean = Ean::tryFrom($scannedEan);

        if (Uuid::isValid($newPuzzleId) === false || Uuid::isValid($olderPuzzleId) === false || Uuid::isValid($playerId) === false || $newPuzzleId === $olderPuzzleId || $ean === null) {
            return ['not two puzzles and a barcode'];
        }

        $reasons = $this->record($newPuzzleId, $olderPuzzleId, $playerId);

        // Hidden puzzles count: which of them it is, only a moderator can tell
        if ($this->findPuzzlesByExactEan->ids($ean) !== [$olderPuzzleId]) {
            $reasons[] = 'the barcode is not on exactly this one puzzle';
        }

        return $reasons !== [] ? $reasons : $this->attached($newPuzzleId, $olderPuzzleId, $playerId, $mergeRequestId ?? Uuid::NIL);
    }

    /**
     * The two records themselves.
     *
     * @return list<string>
     */
    private function record(string $newPuzzleId, string $olderPuzzleId, string $playerId): array
    {
        $justAdded = self::JUST_ADDED;
        $hasEan = "ean ~ '[0-9]{8,}'";
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT
    COALESCE(added.added_by_user_id = :playerId AND added.added_at >= CAST(:now AS timestamp) - INTERVAL '{$justAdded}', false) AS just_added,
    COALESCE(older.added_at < added.added_at, true) AS older_is_older,
    older.approved AS older_approved,
    COALESCE(added.{$hasEan}, false) AS new_has_ean,
    COALESCE(added.manufacturer_id = older.manufacturer_id, false) AS same_brand,
    added.pieces_count = older.pieces_count AS same_pieces,
    added.image IS NULL OR older.image IS NOT NULL AS no_picture_lost,
    NOT EXISTS (
        SELECT 1 FROM puzzle_artist mine
        WHERE mine.puzzle_id = added.id
            AND NOT EXISTS (SELECT 1 FROM puzzle_artist theirs WHERE theirs.puzzle_id = older.id AND theirs.artist_id = mine.artist_id)
    ) AS no_artist_lost,
    COALESCE(GREATEST(added.hide_until, added.hide_image_until, older.hide_until, older.hide_image_until) > :now, false) AS hidden,
    EXISTS (SELECT 1 FROM puzzle_box_item box WHERE box.puzzle_id = older.id) AS older_in_box,
    added.identification_number AS new_codes,
    older.identification_number AS older_codes
FROM puzzle added, puzzle older
WHERE added.id = :newPuzzleId AND older.id = :olderPuzzleId
SQL,
            [
                'newPuzzleId' => $newPuzzleId,
                'olderPuzzleId' => $olderPuzzleId,
                'playerId' => $playerId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );

        if ($row === false) {
            return ['one of the puzzles is gone'];
        }

        $lostCodes = BrandCodeList::fromStored(is_string($row['new_codes']) ? $row['new_codes'] : null)
            ->without(BrandCodeList::fromStored(is_string($row['older_codes']) ? $row['older_codes'] : null));

        return array_keys(array_filter([
            'not just added by this player' => $row['just_added'] !== true,
            'the other puzzle is not the older one' => $row['older_is_older'] !== true,
            'the older puzzle is not approved' => $row['older_approved'] !== true,
            'the new puzzle has a barcode' => $row['new_has_ean'] !== false,
            'another brand' => $row['same_brand'] !== true,
            'another number of pieces' => $row['same_pieces'] !== true,
            'only the new puzzle has a picture' => $row['no_picture_lost'] !== true,
            'only the new puzzle has an artist' => $row['no_artist_lost'] !== true,
            'only the new puzzle has a brand code' => $lostCodes->isEmpty() === false,
            'a puzzle or its picture is hidden' => $row['hidden'] !== false,
            'the older puzzle is in a box with several puzzles' => $row['older_in_box'] !== false,
        ]));
    }

    /**
     * What is on the new puzzle and is not the player's own, and what the player has on both - of those a merge would drop
     * one, or leave two first tries.
     *
     * @return list<string>
     */
    private function attached(string $newPuzzleId, string $olderPuzzleId, string $playerId, string $mergeRequestId): array
    {
        $checks = [];

        foreach (self::ATTACHED as $column => $condition) {
            if ($condition === false) {
                continue;
            }

            [$table, $name] = explode('.', $column);
            $isNewPuzzle = in_array($column, self::LISTS, true)
                ? "EXISTS (SELECT 1 FROM jsonb_array_elements_text(x.{$name}::jsonb) listed(id) WHERE lower(listed.id) = CAST(:newPuzzleId AS text))"
                : "x.{$name} = :newPuzzleId";
            $checks[] = "SELECT '{$column}' AS reason WHERE EXISTS (SELECT 1 FROM {$table} x WHERE {$isNewPuzzle} AND ({$condition}))";
        }

        $checks[] = "SELECT 'passed to the team' WHERE EXISTS (SELECT 1 FROM moderation_escalation x WHERE x.subject_id = :newPuzzleId)";
        $checks[] = <<<SQL
SELECT 'a result on the older puzzle' WHERE EXISTS (
    SELECT 1 FROM puzzle_solving_time x WHERE x.puzzle_id = :olderPuzzleId AND (
        x.player_id = :playerId
        OR EXISTS (SELECT 1 FROM puzzling_team_member member WHERE member.team_id = x.puzzling_team_id AND member.player_id = :playerId)
    )
)
SQL;
        $checks[] = <<<SQL
SELECT 'a hidden result on the older puzzle' WHERE EXISTS (
    SELECT 1 FROM hidden_result x WHERE x.puzzle_id = :olderPuzzleId AND (
        x.player_id = :playerId
        OR EXISTS (SELECT 1 FROM jsonb_array_elements_text(x.member_player_ids) member(player_id) WHERE lower(member.player_id) = CAST(:playerId AS text))
    )
)
SQL;
        $checks[] = <<<SQL
SELECT 'both puzzles in one collection' WHERE EXISTS (
    SELECT 1 FROM collection_item mine
    JOIN collection_item other ON other.player_id = mine.player_id AND other.collection_id IS NOT DISTINCT FROM mine.collection_id
    WHERE mine.puzzle_id = :newPuzzleId AND mine.player_id = :playerId AND other.puzzle_id = :olderPuzzleId
)
SQL;
        $checks[] = <<<SQL
SELECT 'both puzzles on the wishlist' WHERE (
    SELECT COUNT(*) FROM wish_list_item x WHERE x.puzzle_id IN (:newPuzzleId, :olderPuzzleId) AND x.player_id = :playerId
) > 1
SQL;

        /** @var list<string> $reasons */
        $reasons = $this->database->fetchFirstColumn(strtr(implode("\nUNION ALL\n", $checks), [
            // One placeholder is compared with a uuid here and with a text in a list there
            ':newPuzzleId' => 'CAST(:newPuzzleId AS uuid)',
            ':olderPuzzleId' => 'CAST(:olderPuzzleId AS uuid)',
            ':playerId' => 'CAST(:playerId AS uuid)',
            ':mergeRequestId' => 'CAST(:mergeRequestId AS uuid)',
        ]), [
            'newPuzzleId' => $newPuzzleId,
            'olderPuzzleId' => $olderPuzzleId,
            'playerId' => $playerId,
            'mergeRequestId' => $mergeRequestId,
        ]);

        return $reasons;
    }
}
