<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetModerationItemDecision;
use SpeedPuzzling\Web\Results\ModerationItemDecision;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;

/**
 * What a reviewer reads when somebody decided the item before them - who, what and when, in one sentence: "Anna
 * approved this 3 minutes ago." English only, like the review pages (docs/features/moderation-presence.md). Used for
 * the refused decision (the later reviewer's save) and by the presence heartbeat of a page still open.
 */
readonly final class DecidedMeanwhile
{
    public function __construct(
        private GetModerationItemDecision $getModerationItemDecision,
        private RelativeTimeFormatter $relativeTimeFormatter,
    ) {
    }

    /**
     * For a refused decision - the item as it is now.
     */
    public function sentenceFor(EscalationSubject $subject, string $subjectId, string $viewerId, bool $includeSecret): string
    {
        $decision = $this->getModerationItemDecision->of($subject, $subjectId, $includeSecret);

        if ($decision === null) {
            return 'This is no longer in the queue.';
        }

        // Still waiting - the refusal had another cause than a decision (not expected)
        return $decision->waiting ? 'Somebody decided this meanwhile.' : $this->sentence($decision, $viewerId);
    }

    public function sentence(ModerationItemDecision $decision, string $viewerId): string
    {
        $when = $decision->decidedAt !== null ? ' ' . $this->relativeTimeFormatter->formatDiff($decision->decidedAt, null, 'en') : '';

        if ($decision->status === ModerationItemDecision::GONE) {
            return 'This puzzle is no longer in the queue - merged into another puzzle or removed.';
        }

        if ($decision->status === PuzzleReportStatus::Outdated->value) {
            // Nobody reviewed it - another merge or edit gave the puzzle what it asked for
            return 'This was closed as already done' . $when . ' - other changes made it unnecessary.';
        }

        $verb = match ($decision->status) {
            PuzzleReportStatus::Approved->value => 'approved',
            PuzzleReportStatus::Rejected->value => 'rejected',
            default => 'decided',
        };

        $who = match (true) {
            $decision->deciderId !== null && strtolower($decision->deciderId) === strtolower($viewerId) => 'You',
            default => $decision->deciderLabel() ?? 'Somebody',
        };

        return $who . ' ' . $verb . ' this' . $when . '.';
    }
}
