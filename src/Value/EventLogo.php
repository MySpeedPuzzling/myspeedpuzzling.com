<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Query\IsOrganizationPubliclyVisible;

/**
 * The logo an event shows - THE one rule (Jan, 2026-12-19; docs/features/organizations/README.md "Logos"): its own,
 * else its series', else its organization's. Nothing is copied: a new logo of the series or the organization changes
 * every event that has none of its own. A series shows its own, else its organization's.
 *
 * An organization's logo is inherited only while the organization is publicly visible (IsOrganizationPubliclyVisible):
 * a public event can sit under a draft or unapproved organization (an organization's state never hides an event), and
 * its logo must not show before the organization does. A series' logo needs no such check: a publicly visible edition
 * has a publicly visible series. A page that knows its viewer (the event, edition and series pages, the edit forms)
 * also gives the organization's team its non-public organization's logo - like the crumbs (of()).
 *
 * The SQL fragments need `c` = competition, `cs` = competition_series LEFT JOINed on `cs.id = c.series_id` and the
 * organization joined by sqlJoinOrganization() (aliases are parameters - one statement may read several events).
 */
readonly final class EventLogo
{
    public function __construct(
        public string $path,
        public EventLogoSource $source,
    ) {
    }

    /**
     * From the three candidates - pass the organization's logo only when the viewer may see the organization
     */
    public static function of(null|string $own, null|string $seriesLogo, null|string $organizationLogo): null|self
    {
        return match (true) {
            self::filled($own) => new self($own, EventLogoSource::Own),
            self::filled($seriesLogo) => new self($seriesLogo, EventLogoSource::Series),
            self::filled($organizationLogo) => new self($organizationLogo, EventLogoSource::Organization),
            default => null,
        };
    }

    /**
     * A series': its own, else its organization's (pass it only when the viewer may see the organization)
     */
    public static function ofSeries(null|string $seriesLogo, null|string $organizationLogo): null|self
    {
        return self::of(null, $seriesLogo, $organizationLogo);
    }

    /**
     * An event's, from the entities - for nobody in particular (a file rendered from it): only a publicly visible
     * organization lends its logo. The edit forms ask EventLogoInheritance (the viewer's team counts there).
     */
    public static function ofCompetition(Competition $competition): null|self
    {
        $organization = $competition->organization ?? $competition->series?->organization;

        return self::of(
            $competition->logo,
            $competition->series?->logo,
            $organization !== null && $organization->isPubliclyVisible() ? $organization->logo : null,
        );
    }

    /**
     * From a row's sql() + sqlSource() columns
     */
    public static function fromRow(mixed $path, mixed $source): null|self
    {
        if (is_string($path) === false || trim($path) === '') {
            return null;
        }

        return new self($path, (is_string($source) ? EventLogoSource::tryFrom($source) : null) ?? EventLogoSource::Own);
    }

    /**
     * The logo's path (null = none): the event's own, its series', its publicly visible organization's
     */
    public static function sql(string $competition = 'c', string $series = 'cs', string $organization = 'o'): string
    {
        return "COALESCE(NULLIF({$competition}.logo, ''), NULLIF({$series}.logo, ''), " . self::sqlOrganizationLogo($organization) . ')';
    }

    /**
     * Where sql() took it from: 'own', 'series', 'organization' (EventLogoSource) - null without a logo
     */
    public static function sqlSource(string $competition = 'c', string $series = 'cs', string $organization = 'o'): string
    {
        $organizationLogo = self::sqlOrganizationLogo($organization);

        return "(CASE WHEN NULLIF({$competition}.logo, '') IS NOT NULL THEN 'own' WHEN NULLIF({$series}.logo, '') IS NOT NULL THEN 'series' WHEN {$organizationLogo} IS NOT NULL THEN 'organization' END)";
    }

    /**
     * A series' logo (null = none): its own, its publicly visible organization's. Needs `cs` and the organization joined
     * by sqlJoinOrganizationOfSeries()
     */
    public static function sqlOfSeries(string $series = 'cs', string $organization = 'o'): string
    {
        return "COALESCE(NULLIF({$series}.logo, ''), " . self::sqlOrganizationLogo($organization) . ')';
    }

    /**
     * The organization of an event: its own (a one-time event) or its series' (an edition)
     */
    public static function sqlJoinOrganization(string $organization = 'o', string $competition = 'c', string $series = 'cs'): string
    {
        return "LEFT JOIN organization {$organization} ON {$organization}.id = COALESCE({$competition}.organization_id, {$series}.organization_id)";
    }

    public static function sqlJoinOrganizationOfSeries(string $organization = 'o', string $series = 'cs'): string
    {
        return "LEFT JOIN organization {$organization} ON {$organization}.id = {$series}.organization_id";
    }

    /**
     * The organization's logo while it is publicly visible, else NULL
     */
    private static function sqlOrganizationLogo(string $organization): string
    {
        $visible = preg_replace('/\bo\./', $organization . '.', IsOrganizationPubliclyVisible::SQL_CONDITION);

        return "(CASE WHEN {$visible} THEN NULLIF({$organization}.logo, '') END)";
    }

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private static function filled(null|string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
