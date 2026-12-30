<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

/**
 * One page of an organization's history, and how many there are in all
 */
readonly final class PastLoans
{
    /**
     * @param list<PastLoan> $loans the latest first
     */
    public function __construct(
        public array $loans,
        public int $total,
    ) {
    }
}
