<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventDetail;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EventDetail\RoundResultsPreview;
use SpeedPuzzling\Web\Results\EventOccurrence;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsPageBuilder;
use SpeedPuzzling\Web\Value\EventOccurrenceStatus;
use SpeedPuzzling\Web\Value\OccurrenceRound;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The series page's podium (docs/features/events-page/detail-pages.md "Results on the event page"): the top 3 of the
 * latest finished edition - its last finished round with results - with "All results" leading to that round's results
 * page. Only a publicly visible series, only a publicly visible edition (never a draft or one waiting for approval,
 * which its team sees on this page too). The occurrences already say which rounds have results (OccurrenceRound::
 * $hasResults), so a series without any reads nothing; with one: its rounds and its results
 * (RoundResultsPageBuilder::preview()).
 */
readonly final class SeriesPodiumResolver
{
    public function __construct(
        private GetEditionRounds $getEditionRounds,
        private RoundResultsPageBuilder $roundResultsPageBuilder,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param list<EventOccurrence> $occurrences GetEventOccurrences::forSeries()
     */
    public function resolve(string $seriesSlug, bool $seriesPublic, array $occurrences, DateTimeImmutable $now): null|RoundResultsPreview
    {
        if ($seriesPublic === false) {
            return null;
        }

        $latest = null;
        $latestRound = null;

        foreach ($occurrences as $occurrence) {
            if ($occurrence->isPublic === false || $occurrence->isDraft || $occurrence->slug === null) {
                continue;
            }

            if ($occurrence->status($now) !== EventOccurrenceStatus::Past) {
                continue;
            }

            $withResults = array_values(array_filter($occurrence->rounds, static fn (OccurrenceRound $round): bool => $round->hasResults));

            if ($withResults === []) {
                continue;
            }

            $round = $withResults[count($withResults) - 1];

            if ($latestRound === null || $round->startsAt > $latestRound->startsAt) {
                $latest = $occurrence;
                $latestRound = $round;
            }
        }

        if ($latest === null || $latestRound === null || $latest->slug === null) {
            return null;
        }

        $round = null;

        foreach ($this->getEditionRounds->forCompetition($latest->competitionId) as $candidate) {
            if ($candidate->id === $latestRound->id) {
                $round = $candidate;
            }
        }

        if (!$round instanceof EditionRoundDetail || $round->slug === null || $round->isOverAt($now) === false) {
            return null;
        }

        return $this->roundResultsPageBuilder->preview(
            competitionId: $latest->competitionId,
            isOnline: $latest->isOnline,
            round: $round,
            url: $this->urlGenerator->generate('edition_round_results', [
                'seriesSlug' => $seriesSlug,
                'editionSlug' => $latest->slug,
                'roundSlug' => $round->slug,
            ]),
            eventName: $latest->name,
        );
    }
}
