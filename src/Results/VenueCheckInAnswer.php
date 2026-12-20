<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a host's answer did (AnswerVenueCheckInRequest): the participant let in (null for a no), the personal links it
 * replaced, and those that stay but lead to another round now (a round changed hands) - the caller forgets the cached
 * heartbeat lookups of both once committed (OnlineAccessLight::forget()), so an open page moves on at its next beat
 */
readonly final class VenueCheckInAnswer
{
    /**
     * @param list<string> $replacedTokens
     * @param list<string> $changedTokens
     * @param list<array{round: string, names: list<string>}> $partners whom they are in with now, per pair/team round
     * @param list<string> $endedRounds pair/team rounds that were over: no pair/team was made there
     */
    public function __construct(
        public null|string $participantId,
        // As the organiser's list calls them now - for a no the name they typed
        public string $name,
        public array $replacedTokens = [],
        // A ticked round had started or got a result meanwhile: it stayed with the original
        public bool $someRoundsStayed = false,
        public array $changedTokens = [],
        public array $partners = [],
        public array $endedRounds = [],
        /** @var list<array{round: string, names: list<string>}> who has nobody to play with now: the person left the pair a guest's form had made */
        public array $leftAlone = [],
        /** @var list<string> a no to their own word: whom they go on playing with */
        public array $stays = [],
    ) {
    }
}
