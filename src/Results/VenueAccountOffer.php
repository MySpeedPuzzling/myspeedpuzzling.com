<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What "Is this you?" offers a signed-in player linked to nobody of the event (VenueAccountMatches): the free names of
 * the list that match their profile name, exact ones first, and every place their name matches at all - more than the
 * offered ones = some are not free (linked to another account, used, asked for by another account). The page names a
 * place by its opaque token only (`$tokens`: participant id => token), never by an id.
 */
readonly final class VenueAccountOffer
{
    /**
     * @param list<VenueNameCandidate> $offered
     * @param array<string, string> $tokens every matched participant id (lower case) => its token
     */
    public function __construct(
        public array $offered,
        public array $tokens,
        // The organiser refused this player's links three times at the event: no way in of their own, a host decides
        public bool $claimsEnded = false,
        // A free place matched their name too loosely for one tap, or too many matched: never a new participant by
        // "None of these, I'm new" - a host decides
        public bool $hostDecides = false,
    ) {
    }

    /**
     * The offered name a "Yes, I'm …" answer names - null once it is not offered any more
     */
    public function offers(string $token): null|VenueNameCandidate
    {
        return array_find($this->offered, fn (VenueNameCandidate $one): bool => hash_equals($this->tokenOf($one), $token));
    }

    /**
     * The place a token names among every one their name matches (a request is about it when it is not offered any more)
     */
    public function matched(string $token): null|string
    {
        $found = array_search($token, $this->tokens, true);

        return is_string($found) ? $found : null;
    }

    public function tokenOf(VenueNameCandidate $candidate): string
    {
        return $this->tokens[strtolower($candidate->participantId)] ?? '';
    }

    /**
     * Their name matches places, and none is offered (somebody else's, matched too loosely, too many): never a new
     * participant of the same name, a host decides
     */
    public function onlyTaken(): bool
    {
        return $this->offered === [] && $this->tokens !== [];
    }
}
