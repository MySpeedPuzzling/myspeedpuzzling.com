<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\ReactionCounts;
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
     * The applause of a list that shows counts only - the profile's Solved puzzles (phase-3-reactions-share.md "On the
     * profile"): one statement per list, only while applause is shown to the viewer (flag and not opted out); results
     * that may not be applauded and results without applause are left out
     *
     * @param list<string> $timeIds
     * @return array<string, int>
     */
    public function applauseTotals(array $timeIds): array
    {
        if ($timeIds === [] || $this->reactionsVisibility->forViewer() === false) {
            return [];
        }

        return $this->getResultReactions->applauseTotals($timeIds);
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
            new TwigFunction('result_applause_totals', $this->applauseTotals(...)),
            // The story card's rank words, as drawn ("12th of 214")
            new TwigFunction('result_story_rank', fn (int $rank, int $total): string => $this->resultStoryCardRenderer->rankText($rank, $total, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en')),
        ];
    }
}
