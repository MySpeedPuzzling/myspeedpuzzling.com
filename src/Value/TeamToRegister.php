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

    /** @var list<TeammateToRegister> */
    public array $teammates;

    /**
     * @param list<string|TeammateToRegister> $teammates
     */
    public function __construct(null|string $name = null, array $teammates = [])
    {
        $this->name = CompetitionTeam::cleanName($name);
        $kept = [];

        foreach ($teammates as $teammate) {
            $teammate = is_string($teammate) ? new TeammateToRegister($teammate) : $teammate;
            $cleaned = CompetitionTeam::cleanName($teammate->name);

            if ($cleaned !== null) {
                $kept[] = new TeammateToRegister($cleaned, $teammate->playerId, $teammate->isPicked);
            }
        }

        $this->teammates = $kept;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (TeammateToRegister $teammate): string => $teammate->name, $this->teammates);
    }
}
