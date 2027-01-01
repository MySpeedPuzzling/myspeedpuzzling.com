<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A merge deletes puzzles (ApprovePuzzleMergeRequestHandler, DeleteMergedPuzzlesOnMergeApproved). A table it forgets
 * either fails every merge of a puzzle with rows in it (no cascade) or loses those rows silently (cascade) - change
 * requests vanished that way until 2026-10 (docs/features/puzzle-approvals.md, "Outdated requests"). So every foreign
 * key to `puzzle` is listed here with what a merge does with its rows, and a new one fails until somebody decides.
 *
 * Puzzle ids kept without a foreign key on purpose (the decision log, merge audits, redirects, a merge request's
 * reported ids) outlive the puzzle by design - MergeRequestPuzzles follows the redirects.
 */
final class PuzzleMergeForeignKeyCoverageTest extends KernelTestCase
{
    private const array WHAT_A_MERGE_DOES = [
        'listing_request_item.puzzle_id' => 'moved onto the survivor (ListingRequestItem::puzzleMergedInto()) - an ask is one per listing, and the listing moves (a dropped duplicate listing closes its asks as unavailable first, ListingRequestCloser)',
        'listing_request_offer.puzzle_id' => 'moved onto the survivor (ListingRequestOffer::puzzleMergedInto()), no unique key to clash on',
        'borrow_request_item.puzzle_id' => 'moved onto the survivor (BorrowRequestItem::puzzleMergedInto()), one already in the same request or waiting at the same owner dropped',
        'box_text_mismatch.puzzle_id' => 'deleted with the puzzle - the next detection run compares the survivor\'s box with its merged record',
        'box_text_mismatch_decision.puzzle_id' => 'deleted with the puzzle - a dismissal is about that box; the survivor keeps its own',
        'collection_item.puzzle_id' => 'moved onto the survivor, one already there for the same collection dropped',
        'competition_round_puzzle.puzzle_id' => 'moved onto the survivor, one already in the same round dropped',
        'conversation.puzzle_id' => 'moved onto the survivor',
        'data_import_puzzle.puzzle_id' => 'moved onto the survivor (DataImportPuzzle::puzzleMergedInto()) - a player\'s import paired a puzzle of their file with it; one per import and puzzle key, no unique key on the puzzle to clash on',
        'duplicate_puzzle_signal.puzzle_a_id' => 'deleted with the puzzle - the daily detection finds a pair with the survivor again',
        'duplicate_puzzle_signal.puzzle_b_id' => 'deleted with the puzzle - the daily detection finds a pair with the survivor again',
        'event_collection_entry.puzzle_id' => 'moved onto the survivor (EventCollectionEntry::puzzleMergedInto()), one the same person already brings there dropped; recorded as eventCollectionEntries in the audit, the revert moves them back',
        'hidden_result.puzzle_id' => 'moved onto the survivor (HiddenResult::puzzleMergedInto()) - a result waiting to be shown, released onto the survivor; recorded as hiddenResults in the audit, the revert moves them back (docs/features/hidden-results.md)',
        'import_puzzle_decision.puzzle_id' => 'moved onto the survivor (ImportPuzzleDecision::puzzleMergedInto()) - a player\'s remembered pairing means the survivor now; one per player and puzzle key',
        'league_division_puzzle.puzzle_id' => 'deleted with the puzzle - an organiser\'s "Puzzles this season" choice for that puzzle; the round puzzles move onto the survivor, so the league decides its division automatically again (the organiser can choose again)',
        'league_planned_puzzle.puzzle_id' => 'moved onto the survivor (LeaguePlannedPuzzle::puzzleMergedInto()) - the league\'s plan means the survivor now, a team then planned for it twice shows as a conflict; recorded as leaguePlannedPuzzles in the audit, the revert moves them back',
        'league_puzzle_set_item.puzzle_id' => 'moved onto the survivor (LeaguePuzzleSetItem::puzzleMergedInto()), one already in the same set dropped; recorded as leaguePuzzleSetItems in the audit, the revert moves them back',
        'lent_puzzle.puzzle_id' => 'moved onto the survivor, one the owner lends already dropped',
        'lent_puzzle_transfer.puzzle_id' => 'moved onto the survivor (bulk, ids recorded in the audit first)',
        'previously_owned_puzzle.puzzle_id' => 'moved onto the survivor (PreviouslyOwnedPuzzle::puzzleMergedInto()) - the player\'s own history of a puzzle that left their home, no unique key to clash on; recorded as previouslyOwnedPuzzles in the audit, the revert moves them back',
        'puzzle_artist.puzzle_id' => 'deleted with the puzzle - its artists are added to the survivor\'s first (Puzzle::changeArtists(), each once, up to five; recorded as artistIds in the audit, the revert gives them back)',
        'puzzle_box_item.puzzle_id' => 'moved onto the survivor (PuzzleBoxItem::puzzleMergedInto()); a place in a box the survivor is in too is given up and written down whole as puzzleBoxItems.givenUp in the audit, the revert brings it back (docs/features/multi-box/README.md)',
        'puzzle_box_separation_item.puzzle_id' => 'moved onto the survivor (PuzzleBoxSeparationItem::puzzleMergedInto()), one in the same answer given up; the revert brings both back',
        'puzzle_picture.puzzle_id' => 'moved onto the survivor (MergedPuzzlePictures): its box picture stays the survivor\'s own, a merged one becomes a further picture, or the box when there was none; over the limit the row goes and stays whole as puzzlePictures.givenUp in the audit, the revert brings all of them back (docs/features/puzzle-pictures.md)',
        'puzzle_qa_entry.puzzle_id' => 'moved onto the survivor (bulk; the questions and tips recorded as puzzleQaEntries in the audit first, the revert moves them back by id and every answer follows its question - docs/features/home-feed/phase-5-puzzle-qa.md)',
        'puzzle_chess_game.puzzle_id' => 'moved onto the survivor (PuzzleChessGame::puzzleMergedInto()), no unique key to clash on; recorded as puzzleChessGames in the audit, the revert moves them back',
        'puzzle_change_request.puzzle_id' => 'moved onto the survivor (PuzzleChangeRequest::puzzleMergedInto()), then closed when already applied',
        'puzzle_difficulty.puzzle_id' => 'deleted with the puzzle - recomputed for the survivor by the insights batch',
        'puzzle_difficulty_estimate.puzzle_id' => 'deleted with the puzzle - an estimate of its picture; the survivor keeps its own (stale when it takes the merged puzzle\'s image, so the next derive run estimates it again)',
        'puzzle_image_analysis.puzzle_id' => 'deleted with the puzzle - they describe its picture; the survivor keeps its own analyses (stale when it takes the merged puzzle\'s image, so the pipeline analyses it again)',
        'puzzle_embedding.puzzle_id' => 'deleted with the puzzle - a copy of its picture\'s embedding analysis; the survivor keeps its own (stale when it takes the merged puzzle\'s image: readers compare the fingerprint, the next analysis replaces it)',
        'puzzle_image_analysis_claim.puzzle_id' => 'deleted with the puzzle - a worker\'s lease on its image; the survivor\'s own claims stay',
        'player_rating_entry.puzzle_id' => 'deleted with the puzzle - the next insights batch scores the survivor with the moved times',
        'puzzle_merge_request.source_puzzle_id' => 'set to null - the reported ids and the stored name stay (MergeRequestPuzzles)',
        'puzzle_rating_times.puzzle_id' => 'deleted with the puzzle - the next insights batch sorts the survivor\'s moved times',
        'puzzle_solving_time.puzzle_id' => 'moved onto the survivor',
        'puzzle_statistics.puzzle_id' => 'deleted with the puzzle - recomputed for the survivor from the moved times',
        'puzzle_tag.puzzle_id' => 'deleted with the puzzle - derived from its picture\'s analysis; the survivor keeps its own',
        'puzzle_tag_correction.puzzle_id' => 'deleted with the puzzle - a word on that picture; the survivor keeps its own corrections',
        'puzzle_tag_state.puzzle_id' => 'deleted with the puzzle - the tag writer\'s watermark of its tags',
        'sell_swap_list_item.puzzle_id' => 'moved onto the survivor, one the player offers already dropped - never the offer of a whole box (MergedPuzzlesInOffers)',
        'sell_swap_list_item_box_puzzle.puzzle_id' => 'moved onto the survivor, given up when the offer holds the survivor already (the revert brings the place back)',
        'sold_swapped_item.puzzle_id' => 'moved onto the survivor',
        'sold_swapped_item_box_puzzle.puzzle_id' => 'moved onto the survivor, given up when the sale holds the survivor already (the revert brings the place back)',
        'stopwatch.puzzle_id' => 'moved onto the survivor',
        'suspicious_time_puzzle_confirmation.puzzle_id' => 'deleted with the puzzle - bound to that puzzle\'s piece count, the queue asks about the survivor again',
        'tag_puzzle.puzzle_id' => 'moved onto the survivor, a tag it has already dropped',
        'wish_list_item.puzzle_id' => 'moved onto the survivor, one already on the player\'s list dropped',
    ];

    public function testEveryForeignKeyToPuzzleSaysWhatAMergeDoesWithIt(): void
    {
        self::bootKernel();

        $foreignKeys = self::getContainer()->get(Connection::class)->fetchFirstColumn(<<<SQL
SELECT c.conrelid::regclass::text || '.' || a.attname::text
FROM pg_constraint c
JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
WHERE c.confrelid = 'puzzle'::regclass AND c.contype = 'f'
ORDER BY 1
SQL);

        $listed = array_keys(self::WHAT_A_MERGE_DOES);
        sort($listed);

        self::assertSame(
            $listed,
            $foreignKeys,
            'A foreign key to puzzle appeared or went away - decide what a merge does with its rows (ApprovePuzzleMergeRequestHandler::migrateRecordsToSurvivor()) and list it here',
        );
    }
}
