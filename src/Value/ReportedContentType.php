<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a player can report with "Report" (ContentReport, docs/features/content-reports.md). Chats and feature-request
 * comments keep their own reports (ConversationReport, FeatureRequestCommentReport).
 */
enum ReportedContentType: string
{
    // The profile itself: public name, avatar, bio, links
    case Player = 'player';
    // A solving time and its comment (finish photos are shown only to whoever may edit the time)
    case Result = 'result';
    // A sell/swap listing on the marketplace
    case Listing = 'listing';
    // A player's gallery (album or photo wall): its words - title, description (docs/features/galleries.md §4.3); its
    // photos are reported as their results (`result`, ?photo=N)
    case Gallery = 'gallery';
    // A photo uploaded to an event's Photos page, Official or Community (docs/features/galleries.md §4.3)
    case EventPhoto = 'event_photo';
    // Another player's comment on a result (docs/features/home-feed/phase-4-comments.md) - by the comment id, so a masked
    // author ("Hidden Puzzler") can be reported too
    case ResultComment = 'result_comment';
    // A question, answer or tip about a puzzle (docs/features/home-feed/phase-5-puzzle-qa.md) - by the entry id, so a
    // masked author ("Hidden Puzzler") can be reported too
    case PuzzleQaEntry = 'puzzle_qa_entry';
    // A puzzle somebody added to an event's collection (docs/features/collections/event-collections.md) - by the entry id,
    // so a masked person's entry can be reported too
    case EventPuzzle = 'event_puzzle';
    // A line in an online event's lounge chat (docs/features/online-competitions/venue-parts.md §4 "Reports and the app
    // stores") - reported on the compete page through ReportOnlineMessage only, never through the report form: a signed-in
    // reporter's report at once, a guest's when no host answered it within a day (EscalateOnlineMessageReports)
    case OnlineMessage = 'online_message';
}
