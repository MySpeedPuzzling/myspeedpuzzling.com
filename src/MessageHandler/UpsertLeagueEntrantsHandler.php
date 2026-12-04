<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEntrantPlacement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Teams by ticket (a roster import, the internal API): a re-import creates only the late sign-ups and duplicates
 * nothing. A known team gets the new name when it changed; its division and side are filled only when it has none.
 */
#[AsMessageHandler]
readonly final class UpsertLeagueEntrantsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueEntrantPlacement $placement,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused nothing is written then
     */
    public function __invoke(UpsertLeagueEntrants $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $existing = [];

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $entrant) {
            if ($entrant->externalId !== null) {
                $existing[LeagueEntrant::externalIdKey($entrant->externalId)] = $entrant;
            }
        }

        $count = $this->leagueEntrantRepository->countOfLeague($league);
        $seen = [];
        $updates = [];
        $creates = [];
        $now = $this->clock->now();

        // Every row is checked before anything changes - a refused import leaves no team half changed behind
        foreach ($message->entrants as $row) {
            $externalId = LeagueEntrant::cleanExternalId($row->externalId) ?? throw new LeagueInputRefused('externalId', LeagueInputRefused::EMPTY);

            if (mb_strlen($externalId) > LeagueEntrant::EXTERNAL_ID_MAX_LENGTH) {
                throw new LeagueInputRefused('externalId', LeagueInputRefused::TOO_LONG);
            }

            $key = LeagueEntrant::externalIdKey($externalId);

            if (isset($seen[$key])) {
                throw new LeagueInputRefused('externalId', LeagueInputRefused::DUPLICATE);
            }

            $seen[$key] = true;
            $name = League::cleanName($row->name, 'name', LeagueEntrant::NAME_MAX_LENGTH);
            $entrant = $existing[$key] ?? null;

            if ($entrant !== null) {
                // The organiser's division and side are never cleared or overwritten - only filled
                $division = $entrant->division ?? ($row->divisionId !== null ? $this->placement->division($league, $row->divisionId) : null);
                $group = $entrant->group ?? $this->placement->group($league, $row->groupId);
                $updates[] = [$entrant, $name, $division, $group];

                continue;
            }

            if (++$count > League::MAX_ENTRANTS) {
                throw new LeagueInputRefused('entrants', LeagueInputRefused::TOO_MANY);
            }

            $creates[] = new LeagueEntrant(
                id: Uuid::uuid7(),
                league: $league,
                name: $name,
                source: $message->source,
                createdAt: $now,
                division: $this->placement->division($league, $row->divisionId),
                group: $this->placement->group($league, $row->groupId),
                externalId: $externalId,
            );
        }

        foreach ($updates as [$entrant, $name, $division, $group]) {
            if ($entrant->name !== $name) {
                $entrant->rename($name);
            }

            $entrant->placeIn($division, $group);
        }

        foreach ($creates as $entrant) {
            $this->leagueEntrantRepository->save($entrant);
        }
    }
}
