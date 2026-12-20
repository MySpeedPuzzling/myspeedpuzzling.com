<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The round's public results page, for the compete page
 */
readonly final class OnlineRoundResultsLink
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * None for a draft or a competition not public yet (it would be a 404)
     */
    public function of(CompetitionRound $round): null|string
    {
        $competition = $round->competition;

        if ($round->slug === null || $competition->slug === null || $competition->isPubliclyVisible() === false) {
            return null;
        }

        if ($competition->series !== null && $competition->series->slug !== null) {
            return $this->urlGenerator->generate('edition_round_results', [
                'seriesSlug' => $competition->series->slug,
                'editionSlug' => $competition->slug,
                'roundSlug' => $round->slug,
            ]);
        }

        return $this->urlGenerator->generate('event_round_results', [
            'slug' => $competition->slug,
            'roundSlug' => $round->slug,
        ]);
    }
}
