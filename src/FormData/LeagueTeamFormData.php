<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\HttpFoundation\Request;

/**
 * The team form of the teams pages (add on league_teams, edit on league_team_edit) as posted: name, division, side and
 * the tickets (one per line or separated by commas - the whole list).
 */
final readonly class LeagueTeamFormData
{
    /**
     * @return array{name: string, divisionId: string, groupId: string, tickets: string}
     */
    public static function submitted(Request $request): array
    {
        return [
            'name' => $request->request->getString('name'),
            'divisionId' => $request->request->getString('divisionId'),
            'groupId' => $request->request->getString('groupId'),
            'tickets' => $request->request->getString('tickets'),
        ];
    }

    /**
     * @return list<string>
     */
    public static function tickets(string $text): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\n,;]+/', $text) ?: []), static fn (string $ticket): bool => $ticket !== '')));
    }
}
