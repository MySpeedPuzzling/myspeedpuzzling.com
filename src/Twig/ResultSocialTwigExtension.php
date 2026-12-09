<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\ResultSocial\ReactionCounts;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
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

        if ($timeIds === []) {
            return [];
        }

        return $this->getResultReactions->countsFor($timeIds, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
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
            // The story card's rank words, as drawn ("12th of 214")
            new TwigFunction('result_story_rank', fn (int $rank, int $total): string => $this->resultStoryCardRenderer->rankText($rank, $total, $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en')),
        ];
    }
}
