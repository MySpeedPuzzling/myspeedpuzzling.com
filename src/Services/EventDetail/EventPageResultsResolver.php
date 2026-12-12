<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventDetail;

use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\EventDetail\EventPageResults;
use SpeedPuzzling\Web\Results\EventDetail\RoundsTimeline;
use SpeedPuzzling\Web\Results\EventDetail\TimelineRound;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsPageBuilder;
use SpeedPuzzling\Web\Value\EventTitle;

/**
 * The results the event and edition pages show above their rounds (docs/features/events-page/detail-pages.md "Results
 * on the event page", Jan 2026-12): "if an event has one thing to show, the event page shows it; with more, the first
 * screen offers one obvious way to the main result".
 *
 * - **One round with results**: the round results page's whole table, from the same builder (RoundResultsPageBuilder::
 *   forLoadedRound()) - official results when published, anonymous teams with their claim buttons, the same rules.
 * - **Two or more rounds**: the top 3 of the latest finished round with results (RoundResultsPageBuilder::preview()).
 *
 * Only what the timeline links: a round gets either only while it has a results URL (TimelineRound::$resultsUrl - a
 * public page or a draft's page for its team, a slugged round with something to show) and shows a puzzle (a secret one is dropped by the read model,
 * so nothing is shown before its reveal). Without that nothing is read - the page costs what it cost before.
 */
readonly final class EventPageResultsResolver
{
    public function __construct(
        private RoundResultsPageBuilder $roundResultsPageBuilder,
    ) {
    }

    /**
     * @param list<EditionRoundDetail> $rounds GetEditionRounds::forCompetition() - by start
     * @param bool $draftPreview the caller checked that the event is hidden as a draft and the viewer may edit it - the
     *     team previews the results like on the round results page (no "add my time": no time is linked to a draft)
     */
    public function resolve(CompetitionEvent $event, EventTitle $eventTitle, array $rounds, RoundsTimeline $timeline, bool $isOnline, bool $draftPreview = false): EventPageResults
    {
        if (count($timeline->rounds) === 1) {
            $item = $timeline->rounds[0];

            if ($item->resultsUrl === null || $item->round->puzzles === []) {
                return EventPageResults::none();
            }

            return new EventPageResults(
                inline: $this->roundResultsPageBuilder->forLoadedRound(
                    event: $event,
                    eventTitle: $eventTitle,
                    round: $item->round,
                    rounds: array_values(array_filter($rounds, static fn (EditionRoundDetail $round): bool => $round->slug !== null)),
                    draftPreview: $draftPreview,
                ),
                inlineRound: $item,
            );
        }

        $latest = self::latestFinishedWithResults($timeline);

        if ($latest === null || $latest->resultsUrl === null) {
            return EventPageResults::none();
        }

        return new EventPageResults(
            preview: $this->roundResultsPageBuilder->preview($event->id, $isOnline, $latest->round, $latest->resultsUrl),
        );
    }

    /**
     * The last round in schedule order that is over and has results - the one a visitor most likely came for
     */
    public static function latestFinishedWithResults(RoundsTimeline $timeline): null|TimelineRound
    {
        $latest = null;

        foreach ($timeline->rounds as $item) {
            if ($item->isPast() && $item->resultsUrl !== null && $item->round->puzzles !== []) {
                $latest = $item;
            }
        }

        return $latest;
    }
}
