<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig decision points of phase 4 (docs/features/home-feed/phase-4-comments.md "The decision points"):
 * `comments_shown()` / `reactions_shown()` = the viewer not opted out - every comments / applause surface asks these.
 */
final class ResultCommentsTwigExtension extends AbstractExtension
{
    public function __construct(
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
     * home-feed/phase-4-comments.md "On the profile") and the Recent activity page (100 rows): one statement per list,
     * no id cap, only while comments are shown to the viewer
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

        return $this->getResultComments->summariesFor($timeIds, $viewer?->playerId, $viewer->isAdmin ?? false, null);
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('comments_shown', $this->commentsVisibility->forViewer(...)),
            new TwigFunction('reactions_shown', $this->reactionsVisibility->forViewer(...)),
            new TwigFunction('result_comment_feed_summaries', $this->feedSummaries(...)),
            new TwigFunction('result_comment_summaries', $this->summariesFor(...)),
        ];
    }
}
