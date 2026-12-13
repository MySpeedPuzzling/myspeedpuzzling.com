<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * Another round every date gets (after the first one of EventWizardDatesFormData) - "Rounds on each date" of the
 * series' "Dates and rounds" (creation-wizard.md "Each date's rounds"): who competes, the start, the limit, the team size
 */
final class EventWizardDateRoundFormData
{
    public function __construct(
        public null|RoundCategory $category = RoundCategory::Solo,
        public null|string $startTime = null,
        public null|int $minutesLimit = EventWizardDefaults::MINUTES_LIMIT,
        public null|int $teamSize = null,
    ) {
    }
}
