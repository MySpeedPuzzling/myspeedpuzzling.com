<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Karma;

/**
 * Karma is derived, never collected (docs/features/karma.md): one statement over the records that already exist - the
 * puzzles, their change and merge requests, the merge audit and the moderation decision log. Every reader (the
 * player's history, the totals stored on player.karma, the public list's per-kind and last-12-months variants, the
 * review queues) builds on the `karma_items` CTE below, so there is one rule in one place.
 *
 * The rule (Jan, 2026-10-10) - 1 karma each, no caps, no weights:
 * - an approved change request → its reporter (an EAN linked by a scan approves itself - it counts too) - except the
 *   image pipeline's (source = image_pipeline): a machine's proposal filed in the reviewer player's name, no person's
 *   contribution, so no proposer karma (the moderator deciding it earns the decision as for any request)
 * - an approved merge request → its reporter - except a puzzle they had just added themselves and joined at once after a
 *   scanned barcode (MergeDecisionSource::JustAdded)
 * - an approved puzzle with an EAN → whoever added it, unless it is a copy: of the puzzles a merge joined, only the
 *   earliest added one keeps the credit (merged-away puzzles are known from puzzle_merge_audit, followed through
 *   later merges; before the audit existed the survivor's own adder keeps it). The later copies are listed in
 *   the history as not counted (KarmaKind::DuplicatePuzzle)
 * - a moderator's decision on a change request, a merge request or a new puzzle, and a direct edit → the moderator,
 *   made by a person in the admin UI. A decision on one's own proposal or puzzle counts once in total: the proposal
 *   when it counts (approved), the decision otherwise
 * - a moderator's decision in the time verification queue (since 2026-12-15) → the moderator: needs verification, looks
 *   fine, unmark, keep marked. A puzzle's slow threshold counts once per moderator and puzzle, an import decided
 *   by its card once per moderator. Nothing for one's own time, for what the app or SQL did, and for the internal API
 * - boxes with several puzzles (since 2026-12-28): the first person who suggested a box a moderator confirmed, whoever
 *   suggested a change of one a moderator approved - once per box, and only without karma for suggesting that box - and the
 *   moderator for confirming, editing or splitting one, for "separate boxes" and for declining a change. One press is one karma, though it can
 *   write two rows: the box and its picture, the answer and the duplicate report it closes. A box undone takes the
 *   suggester's karma back, and all the undoing moderator earned on it themselves; undoing earns nothing. Nothing for
 *   what the nightly job found
 * - outdated requests, brands, events: nothing. Admins count like everybody (Jan 2026-10-12 - including the proposals
 *   the internal API files in its reviewer's name, INTERNAL_API_REVIEWER_PLAYER_ID); the readers join the player
 *   through ELIGIBLE_PLAYER
 *
 * Columns of `karma_items`: player_id, kind (KarmaKind), at, puzzle_id (null = the puzzle is gone, or a box), puzzle_name,
 * action (PuzzleModerationAction of a decision), counted.
 */
final class KarmaDerivation
{
    /** "Has an EAN": at least 8 digits in a row - placeholders and catalogue numbers in the EAN field do not count */
    public const string HAS_EAN = "p.ean ~ '[0-9]{8,}'";

    /** Join condition for the player a karma item belongs to - everybody, admins too (Jan 2026-10-12) */
    public const string ELIGIBLE_PLAYER = 'pl.id = i.player_id';

    /**
     * @param bool $scoped Only the items of the players in the `:karmaPlayerIds` array parameter (fast: a player's
     *                     history, the recalculation after a decision). Unscoped = everybody (the full recalculation,
     *                     the public list's variants).
     */
    public static function itemsCte(bool $scoped): string
    {
        $hasEan = self::HAS_EAN;
        $playerFilter = static fn (string $column): string => $scoped ? "AND {$column} IN (:karmaPlayerIds)" : '';

        $scopePuzzles = $scoped ? <<<SQL
-- the puzzles whose credit concerns these players: their own, and the ones their merged-away copies live on in
scope_puzzles AS (
    SELECT p.id FROM puzzle p WHERE p.added_by_user_id IN (:karmaPlayerIds)
    UNION
    SELECT m.target FROM karma_merges m WHERE m.added_by IN (:karmaPlayerIds)
),
SQL : '';
        $ownScope = $scoped ? 'AND p.id IN (SELECT id FROM scope_puzzles)' : '';
        $mergedScope = $scoped ? 'AND m.target IN (SELECT id FROM scope_puzzles)' : '';
        $reporterFilter = $playerFilter('r.reporter_id');
        $mergeReporterFilter = $playerFilter('q.reporter_id');
        $deciderFilter = $playerFilter('d.decided_by_id');
        $timeDeciderFilter = $playerFilter('s.decided_by_id');
        $boxDeciderFilter = $playerFilter('l.decided_by_id');
        $boxSuggesterFilter = $playerFilter('s.player_id');
        $creditFilter = $scoped ? 'AND c.added_by IN (:karmaPlayerIds)' : '';

        return <<<SQL
WITH
-- every puzzle a merge deleted, with who added it and when (the audit's snapshot, since 2026-09-16), and the puzzle it
-- lives on in now: puzzle_redirect is kept one hop deep (a later merge rewrites the older redirects), the audit's
-- survivor until the merge's deletion wrote the redirect
karma_merges AS (
    SELECT (m->>'id')::uuid AS merged_id,
           COALESCE(rd.survivor_puzzle_id, a.survivor_puzzle_id) AS target,
           NULLIF(m->>'addedByUserId', '')::uuid AS added_by,
           NULLIF(m->>'addedAt', '')::timestamp AS added_at,
           m->>'name' AS name
    FROM puzzle_merge_audit a
    CROSS JOIN LATERAL jsonb_array_elements(a.snapshot_before::jsonb -> 'mergedPuzzles') m
    LEFT JOIN puzzle_redirect rd ON rd.old_puzzle_id = (m->>'id')::uuid
    -- a reverted merge's puzzles exist again, each with its own credit
    WHERE NOT EXISTS (SELECT 1 FROM puzzle_merge_request rq WHERE rq.id = a.merge_request_id AND rq.status = 'reverted')
),
{$scopePuzzles}
-- who could hold the credit of each puzzle: the puzzle itself and every copy merged into it
karma_candidates AS (
    SELECT p.id AS puzzle_id, p.added_by_user_id AS added_by, p.added_at, p.id AS source_id, p.name AS source_name
    FROM puzzle p
    -- a merged puzzle is deleted right after its merge commits - until then it is one of the survivor's copies only
    WHERE NOT EXISTS (SELECT 1 FROM karma_merges m WHERE m.merged_id = p.id)
      {$ownScope}
    UNION ALL
    SELECT m.target, m.added_by, m.added_at, m.merged_id, m.name
    FROM karma_merges m
    WHERE TRUE {$mergedScope}
),
-- the earliest add keeps the credit (an unknown date is older than the tracking of dates)
karma_puzzle_credits AS (
    SELECT c.*, ROW_NUMBER() OVER (PARTITION BY c.puzzle_id ORDER BY c.added_at ASC NULLS FIRST, c.source_id) AS position
    FROM karma_candidates c
),
karma_puzzle_items AS (
    SELECT c.added_by AS player_id,
           CASE WHEN c.position = 1 THEN 'puzzle_added' ELSE 'duplicate_puzzle' END AS kind,
           c.added_at AS at,
           p.id AS puzzle_id,
           CASE WHEN c.position = 1 THEN p.name ELSE c.source_name END AS puzzle_name,
           NULL::text AS action,
           c.position = 1 AS counted
    FROM karma_puzzle_credits c
    JOIN puzzle p ON p.id = c.puzzle_id
    WHERE c.added_by IS NOT NULL
      AND p.approved = true
      AND {$hasEan}
      {$creditFilter}
),
-- what a person decided in the time verification queue. An import decided by its card counts once per moderator: the card
-- logs a row per result (up to 200 a press). A threshold counts once per puzzle: it could be set and removed again and again
karma_time_decisions AS (
    SELECT DISTINCT ON (s.decided_by_id, s.press) s.decided_by_id, s.decided_at, s.puzzle_id, s.puzzle_name
    FROM (
        SELECT d.decided_by_id, d.decided_at, d.id,
               -- an import card is about many puzzles - its one line names none
               CASE WHEN d.snapshot->>'import_card' IS NULL THEN d.puzzle_id END AS puzzle_id,
               CASE WHEN d.snapshot->>'import_card' IS NULL THEN d.snapshot->>'puzzle_name' END AS puzzle_name,
               CASE WHEN d.decision = 'slow_threshold_set' THEN 'threshold-' || d.puzzle_id
                    ELSE COALESCE('import-' || (d.snapshot->>'import_card'), d.id::text)
               END AS press
        FROM suspicious_time_decision d
        WHERE d.decided_by_id IS NOT NULL
          AND d.decision IN ('marked', 'trusted', 'unmarked', 'kept_after_reply', 'slow_threshold_set')
          -- deciding about one's own time helps nobody else
          AND d.tracker_id IS DISTINCT FROM d.decided_by_id
          AND d.snapshot->>'via_internal_api' IS NULL
    ) s
    WHERE TRUE {$timeDeciderFilter}
    ORDER BY s.decided_by_id, s.press, s.decided_at, s.id
),
-- what a person answered about boxes with several puzzles; the whole box is in the details
karma_box_log AS (
    SELECT b.id, b.action, b.decided_by_id, b.decided_at,
           b.details->>'boxId' AS box_id,
           b.details->'newBox'->>'boxId' AS new_box_id,
           -- the suggested change it answers
           b.details->>'changeRequestId' AS change_request_id,
           -- "separate boxes" is about puzzles, not a box
           COALESCE(b.details->>'name', array_to_string(ARRAY(SELECT jsonb_array_elements_text(b.details->'puzzleNames')), ', ')) AS name,
           ARRAY(SELECT jsonb_array_elements_text(b.details->'puzzleIds')) AS puzzle_ids,
           -- the picture sent with the box is saved right after it, in a decision of its own
           COALESCE(b.action = 'box_edited'
               AND b.details - 'before' - 'puzzleIds' - 'image' = (b.details->'before') - 'image'
               AND LAG(b.decided_at) OVER (PARTITION BY b.decided_by_id, b.details->>'boxId' ORDER BY b.decided_at, b.id) >= b.decided_at - INTERVAL '30 seconds', false)
               AS same_press
    FROM (
        SELECT d.id, d.action, d.decided_by_id, d.decided_at, d.details::jsonb AS details
        FROM puzzle_moderation_decision d
        WHERE d.action IN ('box_confirmed', 'box_edited', 'box_split', 'box_deleted', 'boxes_separate', 'box_change_declined')
          AND d.source = 'admin_ui'
          AND d.decided_by_id IS NOT NULL
        -- keeps the cast to one per row, not one per use above
        OFFSET 0
    ) b
),
karma_undone_boxes AS (
    SELECT l.box_id, l.decided_by_id FROM karma_box_log l WHERE l.action = 'box_deleted'
),
-- the first person who suggested each confirmed box, with the decision that confirmed it (written in the same transaction;
-- none when the box was there already and nothing about it changed)
karma_suggested_boxes AS (
    SELECT DISTINCT ON (g.id) g.id, v.player_id, g.decided_at, l.id AS log_id, l.box_id, l.name
    FROM puzzle_box_suggestion g
    JOIN puzzle_box_suggestion_voice v ON v.suggestion_id = g.id
        AND v.source IN ('player', 'duplicate_report') AND v.player_id IS NOT NULL
    CROSS JOIN LATERAL jsonb_array_elements_text(g.puzzle_ids) suggested(puzzle_id)
    LEFT JOIN (
        SELECT l.id, l.action, l.decided_by_id, l.decided_at, l.box_id, l.name, l.same_press, l.change_request_id, unnest(l.puzzle_ids) AS puzzle_id
        FROM karma_box_log l
    ) l ON l.puzzle_id = suggested.puzzle_id
        AND l.action IN ('box_confirmed', 'box_edited')
        -- its picture may be saved in the same second, and is no answer
        AND NOT l.same_press
        -- nor is a suggested change of a box approved a moment before
        AND l.change_request_id IS NULL
        AND l.decided_by_id = g.decided_by_id
        AND l.decided_at BETWEEN g.decided_at - INTERVAL '10 seconds' AND g.decided_at
    WHERE g.status = 'one_box'
    ORDER BY g.id, v.said_at, v.id, l.decided_at DESC NULLS LAST, l.id DESC
),
-- every confirmed box, and the first approved change of a box for whoever has no karma for suggesting that box
karma_box_suggestions AS (
    SELECT s.player_id, s.decided_at, s.log_id, s.name
    FROM (
        SELECT b.player_id, b.decided_at, b.log_id, b.box_id, b.name
        FROM karma_suggested_boxes b
        UNION ALL
        (
            SELECT DISTINCT ON (r.reporter_id, r.puzzle_box_id)
                   r.reporter_id, r.decided_at, l.id, r.puzzle_box_id::text, COALESCE(l.name, r.box_name)
            FROM puzzle_box_change_request r
            LEFT JOIN karma_box_log l ON l.action = 'box_edited' AND l.change_request_id = r.id::text
            LEFT JOIN karma_suggested_boxes own_box ON own_box.player_id = r.reporter_id AND own_box.box_id = r.puzzle_box_id::text
            WHERE r.status = 'approved' AND r.reporter_id IS NOT NULL AND own_box.id IS NULL
            ORDER BY r.reporter_id, r.puzzle_box_id, r.decided_at, r.id
        )
    ) s
    LEFT JOIN karma_undone_boxes undone ON undone.box_id = s.box_id
    WHERE undone.box_id IS NULL {$boxSuggesterFilter}
),
-- duplicate reports closed by the answer about the box: one press, and the box is what was decided
karma_reports_closed_by_box AS (
    SELECT DISTINCT r.id
    FROM (
        SELECT d.id, d.decided_by_id, d.decided_at, reported.puzzle_id
        FROM puzzle_moderation_decision d
        CROSS JOIN LATERAL jsonb_array_elements_text(
            CASE WHEN json_typeof(d.details->'reportedDuplicatePuzzleIds') = 'array' THEN (d.details->'reportedDuplicatePuzzleIds')::jsonb END
        ) reported(puzzle_id)
        WHERE d.action = 'merge_request_rejected' AND d.source = 'admin_ui' {$deciderFilter}
    ) r
    JOIN (
        SELECT l.decided_by_id, l.decided_at, unnest(l.puzzle_ids) AS puzzle_id
        FROM karma_box_log l
        WHERE l.action IN ('box_confirmed', 'box_edited', 'boxes_separate')
    ) l ON l.puzzle_id = r.puzzle_id AND l.decided_by_id = r.decided_by_id
        AND r.decided_at BETWEEN l.decided_at AND l.decided_at + INTERVAL '10 seconds'
),
karma_items AS (
    SELECT * FROM karma_puzzle_items
    UNION ALL
    -- approved change requests (they move with a merge, so puzzle_id is the puzzle they are about now)
    SELECT r.reporter_id, 'change_request', COALESCE(r.reviewed_at, r.submitted_at), p.id, p.name, NULL, true
    FROM puzzle_change_request r
    LEFT JOIN puzzle p ON p.id = r.puzzle_id
    WHERE r.status = 'approved'
      -- the image pipeline's proposals are a machine's, filed in the reviewer player's name - nobody's contribution
      AND r.source IS DISTINCT FROM 'image_pipeline'
      {$reporterFilter}
    UNION ALL
    -- approved merge requests, linked to the puzzle the merge lives on in
    SELECT q.reporter_id, 'merge_request', COALESCE(q.reviewed_at, q.submitted_at), p.id,
           COALESCE(p.name, q.source_puzzle_name), NULL, true
    FROM puzzle_merge_request q
    LEFT JOIN puzzle_redirect rd ON rd.old_puzzle_id = q.survivor_puzzle_id
    LEFT JOIN puzzle p ON p.id = COALESCE(rd.survivor_puzzle_id, q.survivor_puzzle_id)
    -- a puzzle the player had just added and joined with the older one themselves: a mistake taken back, no work for others
    LEFT JOIN puzzle_merge_audit own_mistake ON own_mistake.merge_request_id = q.id AND own_mistake.decision_source = 'just_added'
    WHERE q.status = 'approved'
      AND own_mistake.id IS NULL
      AND q.reporter_id IS NOT NULL
      {$mergeReporterFilter}
    UNION ALL
    -- decisions and direct edits a person made in the admin UI (the application's own closings and the internal
    -- API are nobody's work); on one's own proposal or puzzle only when that does not count already
    SELECT d.decided_by_id,
           CASE WHEN d.action = 'puzzle_edited' THEN 'direct_edit' ELSE 'decision' END,
           d.decided_at, p.id, COALESCE(p.name, d.puzzle_name), d.action, true
    FROM puzzle_moderation_decision d
    LEFT JOIN puzzle p ON p.id = d.puzzle_id
    -- also drops the backfill's decision rows for EANs linked by a scan (approved by their own reporter)
    LEFT JOIN puzzle_change_request own_change ON d.action = 'change_request_approved'
        AND own_change.id = d.change_request_id AND own_change.reporter_id = d.decided_by_id
        -- an image pipeline proposal earns its reporter nothing, so deciding it is the decision's karma
        AND own_change.source IS DISTINCT FROM 'image_pipeline'
    LEFT JOIN puzzle_merge_request own_merge ON d.action = 'merge_request_approved'
        AND own_merge.id = d.merge_request_id AND own_merge.reporter_id = d.decided_by_id
    LEFT JOIN karma_puzzle_items own_puzzle ON d.action = 'puzzle_approved'
        AND own_puzzle.counted AND own_puzzle.puzzle_id = d.puzzle_id AND own_puzzle.player_id = d.decided_by_id
    LEFT JOIN karma_reports_closed_by_box box_answer ON box_answer.id = d.id
    WHERE d.decided_by_id IS NOT NULL
      AND d.source = 'admin_ui'
      AND d.action IN ('change_request_approved', 'change_request_rejected', 'merge_request_approved',
                       'merge_request_rejected', 'puzzle_approved', 'puzzle_edited')
      AND own_change.id IS NULL
      AND own_merge.id IS NULL
      AND own_puzzle.puzzle_id IS NULL
      AND box_answer.id IS NULL
      {$deciderFilter}
    UNION ALL
    SELECT t.decided_by_id, 'time_decision', t.decided_at, p.id, COALESCE(p.name, t.puzzle_name), NULL, true
    FROM karma_time_decisions t
    LEFT JOIN puzzle_redirect rd ON rd.old_puzzle_id = t.puzzle_id
    LEFT JOIN puzzle p ON p.id = COALESCE(rd.survivor_puzzle_id, t.puzzle_id)
    UNION ALL
    -- a box is several puzzles, so its lines name the box and link no puzzle
    SELECT s.player_id, 'box_suggestion', s.decided_at, NULL, s.name, NULL, true
    FROM karma_box_suggestions s
    UNION ALL
    SELECT l.decided_by_id, 'box_decision', l.decided_at, NULL, l.name, l.action, true
    FROM karma_box_log l
    LEFT JOIN karma_undone_boxes undone ON undone.decided_by_id = l.decided_by_id
        AND undone.box_id IN (l.box_id, l.new_box_id)
    LEFT JOIN karma_box_suggestions own ON own.log_id = l.id AND own.player_id = l.decided_by_id
    WHERE l.action <> 'box_deleted'
      AND NOT l.same_press
      AND undone.box_id IS NULL
      AND own.log_id IS NULL
      {$boxDeciderFilter}
)
SQL;
    }
}
