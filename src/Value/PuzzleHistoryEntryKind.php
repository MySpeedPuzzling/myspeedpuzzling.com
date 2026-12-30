<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One line of a puzzle's history (GetPuzzleHistory) - read from the decision log, never stored.
 */
enum PuzzleHistoryEntryKind: string
{
    case Edited = 'edited';
    // A moderator put an earlier picture back from the history (a direct edit, details.restoredFromDecisionId)
    case ImageRestored = 'image_restored';
    // A moderator found the picture fine although the image pipeline marked it as maybe not the puzzle's
    case PictureConfirmed = 'picture_confirmed';
    // … or marked it as too small
    case PictureResolutionConfirmed = 'picture_resolution_confirmed';
    case ChangeRequestApproved = 'change_request_approved';
    case ChangeRequestRejected = 'change_request_rejected';
    // An EAN a player scanned for a puzzle without one - written at once, the approved change request is its record
    case EanLinked = 'ean_linked';
    // Duplicates were merged into this puzzle
    case MergeApproved = 'merge_approved';
    // This puzzle was merged into another one and deleted
    case MergedAway = 'merged_away';
    case MergeRejected = 'merge_rejected';
    // An admin undid a merge: the merged puzzle exists again (RevertPuzzleMergeRequestHandler) - on both puzzles
    case MergeReverted = 'merge_reverted';
    // Closed by the application, nothing left to do (OutdatedPuzzleRequests) - nobody decided
    case ChangeRequestOutdated = 'change_request_outdated';
    // Taken back by the player who suggested it
    case ChangeRequestWithdrawn = 'change_request_withdrawn';
    case MergeOutdated = 'merge_outdated';
    case Approved = 'approved';
    case BrandApproved = 'brand_approved';
    case BrandMerged = 'brand_merged';
    // Boxes with several puzzles (docs/features/multi-box/README.md) - on every puzzle the answer was about
    case BoxConfirmed = 'box_confirmed';
    case BoxEdited = 'box_edited';
    case BoxSplit = 'box_split';
    case BoxDeleted = 'box_deleted';
    case BoxesSeparate = 'boxes_separate';
    case BoxChangeDeclined = 'box_change_declined';
}
