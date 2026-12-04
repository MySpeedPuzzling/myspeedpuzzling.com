<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;

/**
 * The version of a league's weeks that SetLeagueWeeks compares (`expectedVersion`), so two organisers editing the weeks
 * at once never overwrite each other (LeagueWeeksChanged, 409). It hashes the weeks in the shape of the message itself:
 * whoever renders the weeks form (or answers the API) builds the same list of LeagueWeekSetting from what it read and
 * passes LeagueWeeksVersion::of() of it along. The rounds of a week are hashed in a stable order, so their order in
 * the list does not matter.
 */
final readonly class LeagueWeeksVersion
{
    /**
     * @param list<LeagueWeekSetting> $weeks the weeks in their order, every one with its id
     */
    public static function of(array $weeks): string
    {
        $canonical = [];

        foreach ($weeks as $week) {
            $data = $week->toArray();
            $rounds = $data['rounds'];
            usort($rounds, static fn (array $a, array $b): int => [$a['roundId'], $a['leagueDivisionId'] ?? '', $a['makeUp'], $a['place'] ?? '', $a['sideId'] ?? ''] <=> [$b['roundId'], $b['leagueDivisionId'] ?? '', $b['makeUp'], $b['place'] ?? '', $b['sideId'] ?? '']);
            $data['rounds'] = $rounds;
            $canonical[] = $data;
        }

        return substr(hash('sha256', (string) json_encode($canonical)), 0, 32);
    }

    /**
     * A league's weeks as SetLeagueWeeks takes them (from LeagueWeekRepository::ofLeague() and
     * LeagueWeekRoundRepository::ofLeague()) - of() of this list is the current version.
     *
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return list<LeagueWeekSetting>
     */
    public static function settingsOf(array $weeks, array $weekRounds): array
    {
        $roundsByWeek = [];

        foreach ($weekRounds as $weekRound) {
            $roundsByWeek[$weekRound->week->id->toString()][] = new LeagueWeekRoundSetting(
                roundId: $weekRound->round->id->toString(),
                leagueDivisionId: $weekRound->leagueDivision?->id->toString(),
                makeUp: $weekRound->makeUp,
                place: $weekRound->place,
                sideId: $weekRound->leagueGroup?->id->toString(),
            );
        }

        return array_map(static fn (LeagueWeek $week): LeagueWeekSetting => new LeagueWeekSetting(
            id: $week->id->toString(),
            name: $week->name,
            startsOn: $week->startsOn,
            counts: $week->counts,
            rounds: $roundsByWeek[$week->id->toString()] ?? [],
        ), $weeks);
    }
}
