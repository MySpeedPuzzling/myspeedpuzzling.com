<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What one player may manage among competitions, series and organizations - the answers the
 * CompetitionEdit/Delete, CompetitionResultsEntry, CompetitionSeriesEdit/Delete and OrganizationEdit/Delete voters give.
 * Ids are stored lower-cased (Postgres' uuid text form).
 */
readonly final class CompetitionPermissions
{
    /**
     * @param array<string, true> $editableCompetitionIds
     * @param array<string, true> $deletableCompetitionIds
     * @param array<string, true> $editableSeriesIds
     * @param array<string, true> $deletableSeriesIds
     * @param array<string, true> $refereeCompetitionIds
     * @param array<string, true> $editableOrganizationIds
     * @param array<string, true> $deletableOrganizationIds
     * @param array<string, true> $librarianCollectionIds
     * @param array<string, true> $managedLeagueIds
     */
    public function __construct(
        private array $editableCompetitionIds,
        private array $deletableCompetitionIds,
        private array $editableSeriesIds,
        private array $deletableSeriesIds,
        private array $refereeCompetitionIds = [],
        private array $editableOrganizationIds = [],
        private array $deletableOrganizationIds = [],
        private array $librarianCollectionIds = [],
        private array $managedLeagueIds = [],
    ) {
    }

    /**
     * Owner or maintainer of the competition, or owner or maintainer of its series.
     */
    public function canEditCompetition(string $competitionId): bool
    {
        return isset($this->editableCompetitionIds[strtolower($competitionId)]);
    }

    /**
     * Every competition canEditCompetition() says yes to (the event creation wizard's "Copy one of your events")
     *
     * @return list<string>
     */
    public function editableCompetitionIds(): array
    {
        return array_map(strval(...), array_keys($this->editableCompetitionIds));
    }

    /**
     * Every series canEditSeries() says yes to (the creation wizard's backfill path: "Is it one of these?", "Part of a series")
     *
     * @return list<string>
     */
    public function editableSeriesIds(): array
    {
        return array_map(strval(...), array_keys($this->editableSeriesIds));
    }

    /**
     * Organiser (see canEditCompetition()) or referee of the competition - the live result entry
     * (docs/features/competitions-management/live-results.md "Referees").
     */
    public function canEnterResults(string $competitionId): bool
    {
        return $this->canEditCompetition($competitionId)
            || isset($this->refereeCompetitionIds[strtolower($competitionId)]);
    }

    /**
     * Owner of the competition, or owner of its series.
     */
    public function canDeleteCompetition(string $competitionId): bool
    {
        return isset($this->deletableCompetitionIds[strtolower($competitionId)]);
    }

    /**
     * Owner or maintainer of the series.
     */
    public function canEditSeries(string $seriesId): bool
    {
        return isset($this->editableSeriesIds[strtolower($seriesId)]);
    }

    /**
     * Owner of the series.
     */
    public function canDeleteSeries(string $seriesId): bool
    {
        return isset($this->deletableSeriesIds[strtolower($seriesId)]);
    }

    /**
     * Creator or maintainer of the organization - its team.
     */
    public function canEditOrganization(string $organizationId): bool
    {
        return isset($this->editableOrganizationIds[strtolower($organizationId)]);
    }

    /**
     * Creator of the organization.
     */
    public function canDeleteOrganization(string $organizationId): bool
    {
        return isset($this->deletableOrganizationIds[strtolower($organizationId)]);
    }

    /**
     * Librarian of this very collection of an organization - CollectionAccess::isLibrarian() asks here, everybody else
     * asks CollectionAccess.
     */
    public function isLibrarianOf(string $collectionId): bool
    {
        return isset($this->librarianCollectionIds[strtolower($collectionId)]);
    }

    /**
     * The organizations the player is on the team of - the choices of the "Organization" select.
     *
     * @return list<string>
     */
    public function organizationIds(): array
    {
        return array_map(strval(...), array_keys($this->editableOrganizationIds));
    }

    /**
     * A manager of this one league (LeagueManager) - not the team of its home, which is canEditSeries() /
     * canEditOrganization(). Says nothing about any event: the results of the league's rounds are LeagueRoundRights'.
     */
    public function managesLeague(string $leagueId): bool
    {
        return isset($this->managedLeagueIds[strtolower($leagueId)]);
    }

    /**
     * @return list<string>
     */
    public function managedLeagueIds(): array
    {
        return array_map(strval(...), array_keys($this->managedLeagueIds));
    }
}
