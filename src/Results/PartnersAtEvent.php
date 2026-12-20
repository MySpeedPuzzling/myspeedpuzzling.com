<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a participant's own page says about one pair or team round to come (GetPartnersAtEvent): they play with somebody,
 * whom they typed waits for the organiser, or they have nobody yet
 */
readonly final class PartnersAtEvent
{
    public const string WITH = 'with';
    public const string TO_CONFIRM = 'to_confirm';
    public const string NOBODY = 'nobody';

    /**
     * @param self::WITH|self::TO_CONFIRM|self::NOBODY $state
     * @param string $names with: the organiser's names - to_confirm: exactly what the person typed, never whom it may be
     */
    public function __construct(
        public string $roundId,
        public string $round,
        public string $state,
        public string $names,
    ) {
    }
}
