<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * What LinkLeaguePartners did (dry run: would do): the partners linked and those left out with the reason.
 */
readonly final class LinkedLeaguePartners
{
    /**
     * @param list<LeagueUnlinkedPartner> $linked
     * @param list<LeagueUnlinkedPartner> $leftOut
     */
    public function __construct(
        public bool $dryRun,
        public array $linked,
        public array $leftOut,
    ) {
    }
}
