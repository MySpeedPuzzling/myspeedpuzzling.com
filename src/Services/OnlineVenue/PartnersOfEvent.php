<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPartnersAtEvent;
use SpeedPuzzling\Web\Results\PartnersAtEvent;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;

/**
 * Who plays with whom in an event's pair and team rounds to come (GetPartnersAtEvent), worked out once for everybody and kept
 * for TTL_SECONDS (SharedAnswers): while a hall checks in every page of the event reads its own lines again after each
 * person - two statements for all of them instead of two each (docs/features/online-competitions/venue-parts.md §9).
 * Anew after every change of the event's people (its generation is the OnlinePeopleDirectory's, forgotten before the pages
 * are told) and after a check-in that said something about partners, which tells nobody (forget()).
 */
final readonly class PartnersOfEvent
{
    public const string KEY_PREFIX = 'online_partners.v1.';
    public const string GENERATION_KEY_PREFIX = 'online_partners_generation.';
    public const int TTL_SECONDS = 3;

    public function __construct(
        private SharedAnswers $sharedAnswers,
        private GetPartnersAtEvent $getPartnersAtEvent,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{roundId: string, round: string, state: string, names: string}> PartnersAtEvent as it goes to the page
     */
    public function linesOf(string $competitionId, string $participantId): array
    {
        $competitionId = strtolower($competitionId);
        $everybody = $this->sharedAnswers->get(
            self::KEY_PREFIX . $competitionId,
            self::TTL_SECONDS,
            [OnlinePeopleDirectory::generationKey($competitionId), self::GENERATION_KEY_PREFIX . $competitionId],
            fn (): array => array_map(
                static fn (array $lines): array => array_map(static fn (PartnersAtEvent $line): array => [
                    'roundId' => $line->roundId,
                    'round' => $line->round,
                    'state' => $line->state,
                    'names' => $line->names,
                ], $lines),
                $this->getPartnersAtEvent->ofCompetition($competitionId, $this->clock->now()),
            ),
        );

        return $everybody[strtolower($participantId)] ?? [];
    }

    /**
     * Something about partners is written and committed
     */
    public function forget(string $competitionId): void
    {
        $this->sharedAnswers->changed(self::GENERATION_KEY_PREFIX . strtolower($competitionId));
    }
}
