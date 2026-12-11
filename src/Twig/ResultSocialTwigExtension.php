<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Results\ResultSocial\ReactionCounts;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCardRenderer;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryUrls;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `reactions_visible()` - the single Twig decision point of FEED_REACTIONS (ReactionsFeature); the story card URLs for
 * the tracker's Share (docs/features/home-feed/phase-3-reactions-share.md)
 */
final class ResultSocialTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ReactionsFeature $reactionsFeature,
        readonly private ResultStoryUrls $resultStoryUrls,
        readonly private GetResultReactions $getResultReactions,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResultStoryCardRenderer $resultStoryCardRenderer,
        readonly private RequestStack $requestStack,
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private GetResultComments $getResultComments,
    ) {
    }

    /**
     * The counts of a feed page's finish cards - one statement per page, only while the feature is visible; the guest
     * feed's cached rows never carry counts or a viewer's flags (docs/features/home-feed/phase-3-reactions-share.md
     * "Caching")
     *
     * @param list<FeedCard> $cards
     * @return array<string, ReactionCounts>
     */
    public function feedCounts(array $cards): array
    {
        if ($this->reactionsFeature->isVisible() === false) {
            return [];
        }

        $timeIds = [];

        foreach ($cards as $card) {
            if ($card->type === FeedCard::FINISH && $card->row !== null && $card->row->timeId !== null) {
                $timeIds[] = $card->row->timeId;
            }
        }

        return $this->countsFor($timeIds);
    }

    /**
     * The counts of a list of results that is no feed page - the profile's Recent activity (docs/features/home-feed/
     * phase-3-reactions-share.md "On the profile"): one statement per list, only while the feature is visible; each
     * ReactionCounts says whether its result may be applauded at all (`reactable`)
     *
     * @param list<string> $timeIds
     * @return array<string, ReactionCounts>
     */
    public function countsFor(array $timeIds): array
    {
        if ($timeIds === [] || $this->reactionsFeature->isVisible() === false) {
            return [];
        }

        return $this->getResultReactions->countsFor($timeIds, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
    }

    /**
     * The compact social control of a list of results (result_social/_compact_social.html.twig - docs/features/home-feed/
     * phase-3-reactions-share.md "Everywhere", Jan 2026-12-11: the puzzle page's leaderboard and relax board, the times
     * boards and their "Show more" rows, the profile's Solved puzzles, the feed's group rows): ONE applause statement
     * (counts, the viewer's own applause and whether each result may be applauded at all - `reactable`) and ONE
     * comments statement (counts + "N new", no id cap) for the whole list, never one per row. Nothing - and no
     * statement - while neither applause nor comments are shown to the viewer; the comments statement only while
     * comments are. Ids may be null (rows without a result) - they are left out.
     *
     * @param array<null|string> $timeIds
     * @return array{rx: array<string, ReactionCounts>, rc: array<string, CommentSummary>}
     */
    public function listSocial(array $timeIds): array
    {
        $timeIds = array_values(array_filter($timeIds, static fn (null|string $id): bool => $id !== null && $id !== ''));
        $applause = $this->reactionsVisibility->forViewer();
        $comments = $this->commentsVisibility->forViewer();

        // The applause statement also says which results may be applauded or commented here at all: no applause
        // feature (the flag off), no control
        if ($timeIds === [] || $this->reactionsFeature->isVisible() === false || ($applause === false && $comments === false)) {
            return ['rx' => [], 'rc' => []];
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return [
            'rx' => $this->getResultReactions->countsFor($timeIds, $viewer?->playerId),
            'rc' => $comments ? $this->getResultComments->summariesFor($timeIds, $viewer?->playerId, $viewer->isAdmin ?? false, null) : [],
        ];
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('reactions_visible', $this->reactionsFeature->isVisible(...)),
            new TwigFunction('result_story_card_url', $this->resultStoryUrls->cardUrl(...)),
            new TwigFunction('result_story_share_url', $this->resultStoryUrls->sharePageUrl(...)),
            new TwigFunction('result_reaction_feed_counts', $this->feedCounts(...)),
            new TwigFunction('result_reaction_counts', $this->countsFor(...)),
            new TwigFunction('result_social_for', $this->listSocial(...)),
            // The story card's rank words, as drawn ("12th of 214")
            new TwigFunction('result_story_rank', fn (int $rank, int $total): string => $this->resultStoryCardRenderer->rankText($rank, $total, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en')),
        ];
    }
}
