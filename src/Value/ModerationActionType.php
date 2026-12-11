<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum ModerationActionType: string
{
    case Warning = 'warning';
    case TemporaryMute = 'temporary_mute';
    case MarketplaceBan = 'marketplace_ban';
    case ListingRemoved = 'listing_removed';
    // A photo of a result taken off by the moderators ("Report photo", docs/features/result-photos.md §5)
    case ResultPhotoRemoved = 'result_photo_removed';
    // A gallery hidden by the moderators and shown again (docs/features/galleries.md §4.3) - the owner keeps it
    case GalleryHidden = 'gallery_hidden';
    case GalleryShownAgain = 'gallery_shown_again';
    // A photo uploaded to an event removed by the moderators (docs/features/galleries.md §4.2) - row and object go
    case EventPhotoRemoved = 'event_photo_removed';
    // A comment on a result removed by an admin (docs/features/home-feed/phase-4-comments.md) - soft, kept 30 days
    case ResultCommentRemoved = 'result_comment_removed';
    // A question, answer or tip about a puzzle removed by an admin (docs/features/home-feed/phase-5-puzzle-qa.md) - soft,
    // kept 30 days
    case PuzzleQaEntryRemoved = 'puzzle_qa_entry_removed';
    case MuteLifted = 'mute_lifted';
    case BanLifted = 'ban_lifted';
}
