<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\Leagues\Rules\Sides\NoSides;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every nested message runs in this handler's transaction (each in its own savepoint): whatever refuses - a night of
 * the wrong category, a division in use - rolls back the events and nights too. Divisions and sides already on the
 * league (set on its own pages) keep their ids when the wizard names them again.
 */
#[AsMessageHandler]
readonly final class SetUpLeagueWizardPlacesHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LeagueRepository $leagueRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function __invoke(SetUpLeagueWizardPlaces $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);

        // The wizard never re-writes weeks: sent again, or weeks set on the league's pages meanwhile - nothing to do
        if ($this->leagueWeekRepository->ofLeague($league) !== []) {
            return;
        }

        foreach ([...$message->events, ...$message->rounds, ...$message->eventDivisions] as $inner) {
            $this->messageBus->dispatch($inner);
        }

        // The player's rights were read earlier in this request (LEAGUE_EDIT) - without the events just created; the
        // weeks check COMPETITION_EDIT on each of them
        $this->getCompetitionPermissions->reset();

        if ($message->divisions !== []) {
            $this->messageBus->dispatch(new SetLeagueDivisions(
                $message->leagueId,
                self::namedItems($message->divisions, $this->leagueDivisionRepository->ofLeague($league)),
                actingPlayerId: $message->actingPlayerId,
            ));
        }

        if ($message->sides !== []) {
            $this->messageBus->dispatch(new SetLeagueGroups(
                $message->leagueId,
                self::namedItems($message->sides, $this->leagueGroupRepository->ofLeague($league)),
            ));
        }

        $divisionIds = [];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $divisionIds[self::key($division->name)] = $division->id->toString();
        }

        $sideIds = [];

        foreach ($this->leagueGroupRepository->ofLeague($league) as $side) {
            $sideIds[self::key($side->name)] = $side->id->toString();
        }

        $weeks = [];

        foreach ($message->weeks as $week) {
            $weeks[] = new LeagueWeekSetting(
                id: null,
                name: $week->name,
                startsOn: $week->startsOn,
                counts: $week->counts,
                rounds: array_map(
                    static fn (array $round): LeagueWeekRoundSetting => new LeagueWeekRoundSetting(
                        roundId: $round['roundId'],
                        leagueDivisionId: $round['division'] === null ? null : ($divisionIds[self::key($round['division'])] ?? throw new \LogicException('The division was just set.')),
                        place: $round['place'] ?? null,
                        sideId: ($round['side'] ?? null) === null ? null : ($sideIds[self::key($round['side'])] ?? throw new \LogicException('The side was just set.')),
                    ),
                    $week->rounds,
                ),
            );
        }

        $this->messageBus->dispatch(new SetLeagueWeeks(
            leagueId: $message->leagueId,
            weeks: $weeks,
            expectedVersion: LeagueWeeksVersion::of([]),
            actingPlayerId: $message->actingPlayerId,
        ));

        // One round for every group: whose table a night counts in is said by the result's own division - the events'
        // divisions, just named as the league's, are mapped by the switch
        if ($message->eventDivisions !== []) {
            $this->messageBus->dispatch(new SetLeagueDivisionSettings($message->leagueId, LeagueDivisionsFrom::Event));
        }

        if ($message->sidesRankedApart) {
            // A winner in every place - and no place against another, which nobody asked for
            $league->changeRules($league->rules()->withSideTables(LeagueSideTables::Own)->withChoice(LeagueRules::SIDES, new LeagueRuleChoice(NoSides::KEY)));
        }
    }

    /**
     * @param list<string> $names
     * @param list<LeagueDivision>|list<LeagueGroup> $existing
     *
     * @return list<LeagueNamedItem>
     */
    private static function namedItems(array $names, array $existing): array
    {
        $ids = [];

        foreach ($existing as $item) {
            $ids[self::key($item->name)] = $item->id->toString();
        }

        return array_map(static fn (string $name): LeagueNamedItem => new LeagueNamedItem($ids[self::key($name)] ?? null, $name), $names);
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
