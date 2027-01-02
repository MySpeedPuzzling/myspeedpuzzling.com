<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Results\ResultSocial\ReactionCounts;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCardRenderer;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryUrls;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Applause counts for lists of results and the story card URLs for the tracker's Share
 * (docs/features/home-feed/phase-3-reactions-share.md)
 */
final class ResultSocialTwigExtension extends AbstractExtension
{
    public function __construct(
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
     * The counts of a feed page's finish cards - one statement per page; the guest feed's cached rows never carry
     * counts or a viewer's flags (docs/features/home-feed/phase-3-reactions-share.md "Caching")
     *
     * @param list<FeedCard> $cards
     * @return array<string, ReactionCounts>
     */
    public function feedCounts(array $cards): array
    {
        $timeIds = [];

        foreach ($cards as $card) {
            $timeId = $card->result()?->timeId;

            if ($timeId !== null) {
                $timeIds[] = $timeId;
            }
        }

        if ($timeIds === []) {
            return [];
        }

        return $this->getResultReactions->countsFor($timeIds, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
    }

    /**
     * The compact social control of a list of results (result_social/_compact_social.html.twig - docs/features/home-feed/
     * phase-3-reactions-share.md "Everywhere", Jan 2026-12-11: the puzzle page's leaderboard and relax board, the times
     * boards and their "Show more" rows, the profile's Solved puzzles, Recent activity, the feed's group rows): ONE applause statement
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

        // The applause statement also says which results may be applauded or commented here at all
        if ($timeIds === [] || ($applause === false && $comments === false)) {
            return ['rx' => [], 'rc' => []];
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        return [
            'rx' => $this->getResultReactions->countsFor($timeIds, $viewer?->playerId),
            'rc' => $comments ? $this->getResultComments->summariesFor($timeIds, $viewer?->playerId, $viewer->isAdmin ?? false, null) : [],
        ];
    }

    /**
     * How many digits the compact control of one result shows this viewer, as the style of its row; empty without a number.
     * Applause and comments apart: the hands keep the room of three digits, the bubble does not. A list with large letters gives long
     * numbers more room (_times.scss). Nothing the viewer is not shown is counted
     *
     * @param array{rx?: array<string, ReactionCounts>, rc?: array<string, CommentSummary>} $social listSocial()
     */
    public function socialDigits(array $social, null|string $timeId): string
    {
        $timeId = strtolower($timeId ?? '');
        $applause = $social['rx'][$timeId] ?? null;
        $comments = $social['rc'][$timeId] ?? null;
        $digits = [];

        if ($applause !== null && $applause->applause > 0 && $this->reactionsVisibility->forViewer()) {
            $digits[] = '--times-applause-digits: ' . strlen((string) $applause->applause);
        }

        if ($comments !== null && $comments->threadShown && $comments->count > 0 && $this->commentsVisibility->forViewer()) {
            $digits[] = '--times-comments-digits: ' . strlen((string) $comments->count);
        }

        return implode('; ', $digits);
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('result_story_card_url', $this->resultStoryUrls->cardUrl(...)),
            new TwigFunction('result_story_share_url', $this->resultStoryUrls->sharePageUrl(...)),
            new TwigFunction('result_reaction_feed_counts', $this->feedCounts(...)),
            new TwigFunction('result_social_for', $this->listSocial(...)),
            new TwigFunction('result_social_digits', $this->socialDigits(...)),
            // The story card's rank words, as drawn ("12th of 214")
            new TwigFunction('result_story_rank', fn (int $rank, int $total): string => $this->resultStoryCardRenderer->rankText($rank, $total, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en')),
        ];
    }
}
