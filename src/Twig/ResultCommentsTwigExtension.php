<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig decision points of phase 4 (docs/features/home-feed/phase-4-comments.md "The decision points"):
 * `comments_shown()` / `reactions_shown()` = the flag AND the viewer not opted out - every comments / applause surface
 * asks these; `comments_visible()` = the FEED_COMMENTS flag alone (the "Hide comments" switch, "Your comments").
 * `reactions_visible()` (ResultSocialTwigExtension) keeps meaning the FEED_REACTIONS flag (Share, og tags, "faster").
 */
final class ResultCommentsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private CommentsFeature $commentsFeature,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private GetResultComments $getResultComments,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * The comment summaries of a feed page's finish cards - one statement per page, only while comments are shown to the
     * viewer; the guest feed's cached rows never carry them (docs/features/home-feed/phase-4-comments.md "Caching")
     *
     * @param list<FeedCard> $cards
     * @return array<string, CommentSummary>
     */
    public function feedSummaries(array $cards): array
    {
        if ($this->commentsVisibility->forViewer() === false) {
            return [];
        }

        $timeIds = [];

        foreach ($cards as $card) {
            if ($card->type === FeedCard::FINISH && $card->row !== null && $card->row->timeId !== null) {
                $timeIds[] = $card->row->timeId;
            }
        }

        return $this->summariesFor($timeIds);
    }

    /**
     * The comment summaries of a list of results that is no feed page - the profile's Recent activity (docs/features/
     * home-feed/phase-4-comments.md "On the profile"): one statement per list (≤ GetResultComments::MAX_IDS results),
     * only while comments are shown to the viewer
     *
     * @param list<string> $timeIds
     * @return array<string, CommentSummary>
     */
    public function summariesFor(array $timeIds): array
    {
        if ($timeIds === [] || $this->commentsVisibility->forViewer() === false) {
            return [];
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $this->getResultComments->summariesFor($timeIds, $viewer?->playerId, $viewer->isAdmin ?? false);
    }

    /**
     * The comment counts of a list that shows counts only - the profile's Solved puzzles (phase-4-comments.md "On the
     * profile"): one statement per list whatever its length, only while comments are shown to the viewer; results
     * without a comment the viewer is shown are left out
     *
     * @param list<string> $timeIds
     * @return array<string, int>
     */
    public function shownTotals(array $timeIds): array
    {
        if ($timeIds === [] || $this->commentsVisibility->forViewer() === false) {
            return [];
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return $this->getResultComments->shownTotals($timeIds, $viewer?->playerId, $viewer->isAdmin ?? false);
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('comments_visible', $this->commentsFeature->isVisible(...)),
            new TwigFunction('comments_shown', $this->commentsVisibility->forViewer(...)),
            new TwigFunction('reactions_shown', $this->reactionsVisibility->forViewer(...)),
            new TwigFunction('result_comment_feed_summaries', $this->feedSummaries(...)),
            new TwigFunction('result_comment_summaries', $this->summariesFor(...)),
            new TwigFunction('result_comment_totals', $this->shownTotals(...)),
        ];
    }
}
