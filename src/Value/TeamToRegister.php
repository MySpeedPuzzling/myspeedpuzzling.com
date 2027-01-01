<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionTeam;

/**
 * What the one who registers a whole pair or team writes down of it: its name, and who else is in it. Both may stay open - a
 * place without a name is taken all the same.
 */
final readonly class TeamToRegister
{
    public null|string $name;

    /** @var list<string> */
    public array $teammates;

    /**
     * @param list<string> $teammates
     */
    public function __construct(null|string $name = null, array $teammates = [])
    {
        $this->name = CompetitionTeam::cleanName($name);
        $this->teammates = array_values(array_filter(array_map(CompetitionTeam::cleanName(...), $teammates), is_string(...)));
    }
}
