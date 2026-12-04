<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueNamedItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeagueGroupsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueGroupRepository $leagueGroupRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     */
    public function __invoke(SetLeagueGroups $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $plan = LeagueNamedItems::plan($this->leagueGroupRepository->ofLeague($league), $message->groups, 'groups', LeagueGroup::NAME_MAX_LENGTH, $league::MAX_GROUPS);

        if ($plan->removed !== []) {
            $removedIds = array_map(static fn (LeagueGroup $group): string => $group->id->toString(), $plan->removed);

            // Their teams are left without a side
            foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
                if ($entrant->group !== null && in_array($entrant->group->id->toString(), $removedIds, true)) {
                    $entrant->placeIn($entrant->division, null);
                }
            }
        }

        foreach ($plan->removed as $group) {
            $this->leagueGroupRepository->delete($group);
        }

        foreach ($plan->items as $position => [$group, $name]) {
            if ($group === null) {
                $this->leagueGroupRepository->save(new LeagueGroup(Uuid::uuid7(), $league, $name, $position + 1));
            } else {
                $group->change($name, $position + 1);
            }
        }
    }
}
