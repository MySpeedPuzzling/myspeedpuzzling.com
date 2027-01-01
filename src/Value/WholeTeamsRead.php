<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** The pairs and teams somebody wrote down in a form, and what is wrong with them (WholeTeams::readAll()) */
readonly final class WholeTeamsRead
{
    public function __construct(
        /** @var array<string, TeamToRegister> by round id */
        public array $teams = [],
        /** @var array<string, WholeTeamRefusal> by round id */
        public array $refusals = [],
    ) {
    }
}
