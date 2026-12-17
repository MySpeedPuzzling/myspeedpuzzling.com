<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * Something its organiser left half way through a wizard - "Continue where you left off" on "What do you want to add?"
 */
readonly final class UnfinishedWizard
{
    public const string EVENT = 'event';
    public const string SERIES = 'series';
    public const string LEAGUE = 'league';

    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public null|DateTimeImmutable $day = null,
        // The name of the step Continue opens (a translation key)
        public null|string $nextStepKey = null,
    ) {
    }
}
