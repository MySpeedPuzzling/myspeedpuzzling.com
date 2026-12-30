<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Whether "Your registration" still offers a change, and until when it says so (docs/features/competitions-management/
 * registration.md): until the event begins - its first round, else its first day. Where people choose their rounds, as long as
 * one of theirs is ahead or there is one to choose, each round until it begins.
 */
final readonly class RegistrationChangeWindow
{
    private function __construct(
        public bool $isOpen,
        // The very moment it ends on the clock of the round, or its last day; null: nothing exact to say
        public null|DateTimeImmutable $until = null,
        public bool $isWholeDay = false,
        public bool $isPerRound = false,
    ) {
    }

    /**
     * @param array<RegistrationRound> $rounds the event's, by their start
     */
    public static function of(EventRegistration $registration, CompetitionEvent $event, array $rounds, DateTimeImmutable $now): self
    {
        $choice = $registration->choice;

        if ($choice !== null && $choice->mine !== []) {
            if ($choice->hasRoundsAhead() === false && $choice->canChange($registration->isOpen()) === false) {
                return new self(false);
            }

            $theirs = $choice->cancellableRounds();

            return count($theirs) === 1 ? self::untilTheStartOf($theirs[0]) : new self(true, isPerRound: $theirs !== []);
        }

        $first = array_first($rounds);
        $day = $event->dateFrom ?? $event->dateTo;

        if ($first !== null && $first->isAhead) {
            return self::untilTheStartOf($first);
        }

        if ($day === null) {
            return new self($first === null || $choice?->canChange($registration->isOpen()) === true);
        }

        return $event->startsAfter($now->setTimezone(new DateTimeZone($registration->timezone)))
            ? new self(true, $day->modify('-1 day'), isWholeDay: true)
            : new self(false);
    }

    private static function untilTheStartOf(RegistrationRound $round): self
    {
        if ($round->startTimeKnown && $round->dayKnown) {
            return new self(true, $round->localStart);
        }

        return $round->dayKnown ? new self(true, $round->localStart, isWholeDay: true) : new self(true, isPerRound: true);
    }
}
