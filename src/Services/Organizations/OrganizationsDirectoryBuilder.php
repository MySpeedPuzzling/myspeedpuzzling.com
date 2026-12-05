<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Organizations;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\EventOccurrence;
use SpeedPuzzling\Web\Results\OrganizationDirectoryRow;
use SpeedPuzzling\Web\Results\Organizations\OrganizationsDirectory;
use SpeedPuzzling\Web\Results\EventsPage\SeriesNext;
use SpeedPuzzling\Web\Results\Organizations\OrganizationsDirectoryItem;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The organizations directory (docs/features/organizations/README.md "Directory"): the publicly visible organizations
 * (GetOrganizations::publicDirectory()) with the next date of any of their public series and one-time events, from
 * their occurrences (GetEventOccurrences::forOrganizations()) - the series lines' rule (OrganizationPageBuilder::nextOf()).
 * Sorted like the events page's series lines: the ones with something coming (live, next, ongoing) by that date, then the
 * ones with only past events by their most recent one (newest first), then the rest - each by name after that.
 */
readonly final class OrganizationsDirectoryBuilder
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param list<OrganizationDirectoryRow> $organizations
     * @param list<EventOccurrence> $occurrences
     */
    public function build(array $organizations, array $occurrences, DateTimeImmutable $now, string $locale): OrganizationsDirectory
    {
        /** @var array<string, list<EventOccurrence>> $byOrganization */
        $byOrganization = [];

        foreach ($occurrences as $occurrence) {
            if ($occurrence->organization !== null) {
                $byOrganization[strtolower($occurrence->organization->id)][] = $occurrence;
            }
        }

        $items = [];

        foreach ($organizations as $organization) {
            $items[] = new OrganizationsDirectoryItem(
                id: $organization->id,
                name: $organization->name,
                shortName: $organization->shortName,
                url: $this->urlGenerator->generate('organization_detail', ['slug' => $organization->slug]),
                logo: $organization->logo,
                kind: $organization->kind,
                place: OrganizationPageBuilder::placeOf($organization->region, $organization->countryCode, $locale),
                seriesCount: $organization->seriesCount,
                eventCount: $organization->eventCount,
                next: OrganizationPageBuilder::nextOf($byOrganization[strtolower($organization->id)] ?? [], $now),
            );
        }

        $rank = static fn (OrganizationsDirectoryItem $item): int => match ($item->next->type) {
            SeriesNext::LIVE, SeriesNext::NEXT, SeriesNext::ONGOING => 0,
            SeriesNext::LAST => 1,
            default => 2,
        };

        usort($items, static function (OrganizationsDirectoryItem $a, OrganizationsDirectoryItem $b) use ($rank): int {
            $byRank = $rank($a) <=> $rank($b);

            if ($byRank !== 0) {
                return $byRank;
            }

            if ($a->next->date !== null && $b->next->date !== null && $a->next->date != $b->next->date) {
                return $rank($a) === 1 ? $b->next->date <=> $a->next->date : $a->next->date <=> $b->next->date;
            }

            return strcmp(SearchText::fold($a->name), SearchText::fold($b->name)) ?: strcmp($a->id, $b->id);
        });

        return new OrganizationsDirectory($items);
    }
}
