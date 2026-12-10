<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetInsightsResultCount;
use SpeedPuzzling\Web\Results\Insights\InsightsReport;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `insights_see_why_url()` is the "See why" link of the viewer's own result: straight to the section that explains
 * it once the page works (InsightsReport::MIN_RESULTS), the page itself (its empty state says why) before that.
 */
final class InsightsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetInsightsResultCount $getInsightsResultCount,
        readonly private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('insights_see_why_url', $this->seeWhyUrl(...)),
        ];
    }

    /**
     * Call only for the signed-in viewer's own result - one statement
     */
    public function seeWhyUrl(): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $url = $this->urlGenerator->generate('insights');

        if ($profile === null || $this->getInsightsResultCount->reaches($profile->playerId, InsightsReport::MIN_RESULTS) === false) {
            return $url;
        }

        return $url . ($profile->activeMembership ? '#insights-expected' : '#insights-median');
    }
}
