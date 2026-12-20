<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPartnersAtEvent;
use SpeedPuzzling\Web\Results\PartnersAtEvent;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who plays with whom in an event's pair and team rounds to come (GetPartnersAtEvent), worked out once for everybody and kept
 * for TTL_SECONDS (SharedAnswers): while a hall checks in every page of the event reads its own lines again after each
 * person - two statements for all of them instead of two each (docs/features/online-competitions/venue-parts.md §9).
 * Anew after every change of the event's people (its generation is the OnlinePeopleDirectory's, forgotten before the pages
 * are told), after a change of a round's clock (OnlineAccessLight::roundClockChanged()) and after a check-in that said
 * something about partners, which tells nobody (forget()). What a start or an end takes away goes at that moment: the lines
 * are kept with the clock and looked at when they are read (PartnersAtEvent::stands()).
 *
 * @phpstan-type Line array{roundId: string, round: string, state: PartnersAtEvent::WITH|PartnersAtEvent::BY_ORGANISER|PartnersAtEvent::TO_CONFIRM|PartnersAtEvent::NOBODY, names: string, startsAtMs: null|int, endsAtMs: null|int, untilTheEnd: bool, teamName: null|string}
 */
final readonly class PartnersOfEvent
{
    public const string KEY_PREFIX = 'online_partners.v5.';
    public const string GENERATION_KEY_PREFIX = 'online_partners_generation.';
    public const int TTL_SECONDS = 3;

    public function __construct(
        private SharedAnswers $sharedAnswers,
        private GetPartnersAtEvent $getPartnersAtEvent,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<PartnersAtEvent> by the rounds' start, what stands at this moment
     */
    public function of(string $competitionId, string $participantId, null|DateTimeImmutable $now = null): array
    {
        $nowMs = RoundClock::milliseconds($now ?? $this->clock->now());

        return array_values(array_filter(
            array_map(self::line(...), $this->everybody($competitionId)[strtolower($participantId)] ?? []),
            static fn (PartnersAtEvent $line): bool => $line->stands($nowMs),
        ));
    }

    /**
     * The round that ended last of those where no host said who they play with (venue-parts.md §9) - null: none
     */
    public function neverConfirmed(string $competitionId, string $participantId, DateTimeImmutable $now): null|PartnersAtEvent
    {
        $nowMs = RoundClock::milliseconds($now);
        $lines = array_filter(
            array_map(self::line(...), $this->everybody($competitionId)[strtolower($participantId)] ?? []),
            static fn (PartnersAtEvent $line): bool => $line->wasNeverConfirmed($nowMs),
        );
        usort($lines, static fn (PartnersAtEvent $a, PartnersAtEvent $b): int => $b->endsAtMs <=> $a->endsAtMs);

        return $lines[0] ?? null;
    }

    /**
     * @return list<array{roundId: string, round: string, state: string, names: string, teamName?: string}> as they go to the page: what stands now, and
     *     what no host confirmed before its round was over
     */
    public function linesOf(string $competitionId, string $participantId): array
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());

        return array_values(array_map(static fn (PartnersAtEvent $line): array => $line->toPage($nowMs), array_filter(
            array_map(self::line(...), $this->everybody($competitionId)[strtolower($participantId)] ?? []),
            static fn (PartnersAtEvent $line): bool => $line->stands($nowMs) || $line->wasNeverConfirmed($nowMs),
        )));
    }

    /**
     * How many people wait for a host's word about their pair or team in this round
     */
    public function toConfirmIn(string $competitionId, string $roundId): int
    {
        $roundId = strtolower($roundId);
        $nowMs = RoundClock::milliseconds($this->clock->now());

        return count(array_filter($this->everybody($competitionId), static fn (array $lines): bool => array_any(
            $lines,
            static fn (array $line): bool => $line['roundId'] === $roundId && $line['state'] === PartnersAtEvent::TO_CONFIRM && self::line($line)->stands($nowMs),
        )));
    }

    /**
     * @return array<string, list<Line>>
     */
    private function everybody(string $competitionId): array
    {
        $competitionId = strtolower($competitionId);

        return $this->sharedAnswers->get(
            self::KEY_PREFIX . $competitionId,
            self::TTL_SECONDS,
            [OnlinePeopleDirectory::generationKey($competitionId), self::GENERATION_KEY_PREFIX . $competitionId, OnlineAccessLight::EVENT_GENERATION_KEY_PREFIX . $competitionId],
            fn (): array => array_map(
                static fn (array $lines): array => array_map(static fn (PartnersAtEvent $line): array => [
                    'roundId' => $line->roundId,
                    'round' => $line->round,
                    'state' => $line->state,
                    'names' => $line->names,
                    'startsAtMs' => $line->startsAtMs,
                    'endsAtMs' => $line->endsAtMs,
                    'untilTheEnd' => $line->untilTheEnd,
                    'teamName' => $line->teamName,
                ], $lines),
                $this->getPartnersAtEvent->ofCompetition($competitionId, $this->clock->now()),
            ),
        );
    }

    /**
     * @param Line $line
     */
    private static function line(array $line): PartnersAtEvent
    {
        return new PartnersAtEvent(...$line);
    }

    /**
     * Something about partners is written and committed
     */
    public function forget(string $competitionId): void
    {
        $this->sharedAnswers->changed(self::GENERATION_KEY_PREFIX . strtolower($competitionId));
    }
}
