<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a moderator can pass to the team with "Not sure" (docs/features/moderation-escalation.md) - every review a
 * moderator decides. Values are stored in moderation_escalation.subject - never rename one.
 */
enum EscalationSubject: string
{
    case ChangeRequest = 'change_request';
    case MergeRequest = 'merge_request';
    // A newly added puzzle waiting in the approval queue - the subject id is the puzzle's
    case PuzzleApproval = 'puzzle_approval';
    // "Is this one box?" (PuzzleBoxSuggestion)
    case PuzzleBox = 'puzzle_box';
    // A suggested change of a box (PuzzleBoxChangeRequest)
    case PuzzleBoxChange = 'puzzle_box_change';
    // A pending case of the time verification queue
    case TimeCase = 'time_case';

    public function label(): string
    {
        return match ($this) {
            self::ChangeRequest => 'Change request',
            self::MergeRequest => 'Merge request',
            self::PuzzleApproval => 'New puzzle',
            self::PuzzleBox => 'Box',
            self::PuzzleBoxChange => 'Change of a box',
            self::TimeCase => 'Time verification',
        };
    }
}
