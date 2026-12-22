<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;

/**
 * A league's home for its writes (docs/features/leagues/README.md "Home"): exactly one of a series and an organization,
 * and whether the acting player may put a league there. The acting player null = the internal API, already authorised
 * by its token; an admin may do anything.
 */
readonly final class LeagueHomeAccess
{
    public function __construct(
        private CompetitionSeriesRepository $seriesRepository,
        private OrganizationRepository $organizationRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @return array{null|CompetitionSeries, null|Organization}
     *
     * @throws LeagueHomeInvalid none, both, or one that does not exist
     */
    public function resolve(null|string $seriesId, null|string $organizationId): array
    {
        if (($seriesId === null) === ($organizationId === null)) {
            throw new LeagueHomeInvalid();
        }

        try {
            return $seriesId !== null
                ? [$this->seriesRepository->get($seriesId), null]
                : [null, $this->organizationRepository->get((string) $organizationId)];
        } catch (CompetitionSeriesNotFound | OrganizationNotFound) {
            throw new LeagueHomeInvalid('The league\'s home does not exist.');
        }
    }

    /**
     * @throws LeagueAccessDenied
     */
    public function assertCanEdit(null|string $actingPlayerId, null|CompetitionSeries $series, null|Organization $organization): void
    {
        if ($this->isTrusted($actingPlayerId)) {
            return;
        }

        if ($this->isOnHomeTeam((string) $actingPlayerId, $series, $organization) === false) {
            throw new LeagueAccessDenied();
        }
    }

    /**
     * On the team that may edit the home (LEAGUE_EDIT without the admins) - a league's own managers (LeagueManager) are not
     */
    public function isOnHomeTeam(string $playerId, null|CompetitionSeries $series, null|Organization $organization): bool
    {
        $permissions = $this->getCompetitionPermissions->forPlayer($playerId);

        return $series !== null
            ? $permissions->canEditSeries($series->id->toString())
            : ($organization !== null && $permissions->canEditOrganization($organization->id->toString()));
    }

    /**
     * @throws LeagueAccessDenied
     */
    public function assertCanEditCompetition(null|string $actingPlayerId, string $competitionId): void
    {
        if ($this->isTrusted($actingPlayerId)) {
            return;
        }

        if ($this->getCompetitionPermissions->forPlayer((string) $actingPlayerId)->canEditCompetition($competitionId) === false) {
            throw new LeagueAccessDenied();
        }
    }

    /**
     * Whether a viewer may read a competition as its organiser (the organiser view of a league - plan §3.4); null = the
     * internal API.
     */
    public function canEditCompetition(null|string $viewerPlayerId, string $competitionId): bool
    {
        return $this->isTrusted($viewerPlayerId)
            || $this->getCompetitionPermissions->forPlayer((string) $viewerPlayerId)->canEditCompetition($competitionId);
    }

    /**
     * The internal API (no acting player) or an admin.
     */
    private function isTrusted(null|string $actingPlayerId): bool
    {
        return $actingPlayerId === null || $this->playerRepository->get($actingPlayerId)->isAdmin === true;
    }
}
