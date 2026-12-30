<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Every decision a moderator or admin makes about the puzzle catalogue, as
 * recorded in puzzle_moderation_decision. Values are stored - never rename one.
 */
enum PuzzleModerationAction: string
{
    case ChangeRequestApproved = 'change_request_approved';
    case ChangeRequestRejected = 'change_request_rejected';
    case MergeRequestApproved = 'merge_request_approved';
    case MergeRequestRejected = 'merge_request_rejected';
    // An admin undid an approved merge from its audit (the merged puzzles exist again)
    case MergeRequestReverted = 'merge_request_reverted';
    // Closed by the application, nothing left to do (PuzzleReportStatus::Outdated) - no decider
    case ChangeRequestOutdated = 'change_request_outdated';
    case MergeRequestOutdated = 'merge_request_outdated';
    case PuzzleApproved = 'puzzle_approved';
    case BrandApproved = 'brand_approved';
    case BrandMerged = 'brand_merged';
    case BrandDeleted = 'brand_deleted';
    // Its first logo or a better one - `details.logo` / `details.previousLogo`; earns no karma
    case BrandLogoChanged = 'brand_logo_changed';
    // A moderator changed the puzzle directly, without a change request
    case PuzzleEdited = 'puzzle_edited';
    // A moderator found the picture the image pipeline marks as maybe not the puzzle's fine ("Picture is fine" on
    // "Puzzles needing improvement") - `details.image` is the picture; earns no karma (one click, KarmaDerivation)
    case PictureConfirmed = 'picture_confirmed';
    // The same for a picture marked as too small ("Low resolution" / "Small in the photo")
    case PictureResolutionConfirmed = 'picture_resolution_confirmed';
    // A moderator's artist tools (docs/features/artists/README.md) - no puzzle, the artist is in `details`; outside any
    // puzzle's history and earning no karma (KarmaDerivation lists its actions)
    case ArtistRenamed = 'artist_renamed';
    case ArtistOtherNamesChanged = 'artist_other_names_changed';
    case ArtistMerged = 'artist_merged';
    case ArtistDeleted = 'artist_deleted';
    // Boxes with several puzzles (docs/features/multi-box/README.md) - about a group, so no puzzle: `details.puzzleIds`
    // names them all. Undoing one earns no karma, the others do (KarmaDerivation)
    case BoxConfirmed = 'box_confirmed';
    case BoxEdited = 'box_edited';
    case BoxSplit = 'box_split';
    case BoxDeleted = 'box_deleted';
    case BoxesSeparate = 'boxes_separate';
    // A suggested change of a box (PuzzleBoxChangeRequest) turned down - an approved one is the BoxEdited it led to, with
    // `details.changeRequestId`
    case BoxChangeDeclined = 'box_change_declined';
}
