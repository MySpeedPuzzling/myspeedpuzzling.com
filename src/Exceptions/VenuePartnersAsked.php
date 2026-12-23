<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * "Who is your partner?" comes first (venue.md "As built: A1, the venue door", "The partner step asks only who plays in
 * a pair"): the check-in would be through, but the page has not asked about these pair and team rounds yet. Nothing was
 * written - the page shows the partner step for these rounds and sends the whole check-in again with the answers.
 */
final class VenuePartnersAsked extends \Exception
{
    /**
     * @param non-empty-list<string> $roundIds
     */
    public function __construct(
        public readonly array $roundIds,
    ) {
        parent::__construct('Online venue: ask the partners first');
    }
}
