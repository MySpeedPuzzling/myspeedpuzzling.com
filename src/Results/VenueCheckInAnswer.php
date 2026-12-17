<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a host's answer did (AnswerVenueCheckInRequest): the participant let in (null for a no), and the personal
 * links it replaced - the caller forgets their cached heartbeat lookups once committed (OnlineAccessLight::forget())
 */
readonly final class VenueCheckInAnswer
{
    /**
     * @param list<string> $replacedTokens
     */
    public function __construct(
        public null|string $participantId,
        public array $replacedTokens = [],
        // A ticked round had started or got a result meanwhile: it stayed with the original
        public bool $someRoundsStayed = false,
    ) {
    }
}
