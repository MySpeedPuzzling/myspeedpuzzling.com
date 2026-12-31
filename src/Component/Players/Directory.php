<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Players;

use SpeedPuzzling\Web\Query\GetCommunityScopeStats;
use SpeedPuzzling\Web\Results\CommunityScopeStatistics;
use SpeedPuzzling\Web\Query\GetPlayersDirectory;
use SpeedPuzzling\Web\Results\PlayersDirectoryPage;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\MostActiveKind;
use SpeedPuzzling\Web\Value\PlayersDirectoryCriteria;
use SpeedPuzzling\Web\Value\PlayersDirectorySort;
use SpeedPuzzling\Web\Value\RememberedPage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The directory of puzzlers (docs/features/players-page/README.md, stream S5): filters, sorts, cards, Show more.
 * Used by "Browse all puzzlers" (any scope, the country is a filter) and the country pages (`scopeFixed`: the country is
 * in the path). Every list is a URL: the filters are links and a GET form, "Show more" asks for a longer page.
 */
#[AsTwigComponent]
final class Directory
{
    public PlayersDirectoryCriteria $criteria;

    // On a country page the country is in the path - no country among the filters, and every link stays on that page
    public bool $scopeFixed = false;

    // "Remember my filters", null for a guest and on a country page: its few choices have no sheet where the switch would stand
    public null|RememberedPage $remembered = null;

    public function __construct(
        readonly private GetPlayersDirectory $getPlayersDirectory,
        readonly private GetCommunityScopeStats $getCommunityScopeStats,
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private ClockInterface $clock,
        readonly private TranslatorInterface $translator,
    ) {
        $this->criteria = new PlayersDirectoryCriteria(CommunityScope::world());
    }

    public function getPage(): PlayersDirectoryPage
    {
        return $this->getPlayersDirectory->search($this->criteria);
    }

    /**
     * The countries to filter by: every country with registered puzzlers, most puzzlers first (the country typeahead's order,
     * World above them in the template), plus the current one if it has none. Not needed (and not read) on a country
     * page.
     *
     * @return list<CommunityScopeStatistics>
     */
    public function getCountries(): array
    {
        $countries = $this->getCommunityScopeStats->countries();
        $current = $this->criteria->scope->country;

        if ($current !== null) {
            foreach ($countries as $statistics) {
                if ($statistics->country() === $current) {
                    return $countries;
                }
            }

            $countries[] = CommunityScopeStatistics::empty($this->criteria->scope);
        }

        return $countries;
    }

    /**
     * @return array<string, string> PlayersDirectorySort value => URL
     */
    public function getSortUrls(): array
    {
        $urls = [];

        foreach (PlayersDirectorySort::cases() as $sort) {
            $urls[$sort->value] = $this->changed('sort', $sort->isDefault() ? null : $sort->value);
        }

        return $urls;
    }

    /**
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $country = $this->criteria->scope->country;
        $pills = [];

        if ($this->scopeFixed === false) {
            $pills[] = $country === null
                ? FilterPill::opens('country', 'country', 'ladder.country')
                : FilterPill::chosen('country', 'country', $country->localizedName($this->translator->getLocale()), isName: true, flag: $country->name, removeUrl: $this->changed('scope', null));
        }

        foreach (
            [
            ['active', 'period', $this->criteria->activeThisMonth],
            ['events', 'event', $this->criteria->competesInEvents],
            ['swaps', 'offer', $this->criteria->swapsPuzzles],
            ['instagram', 'bi-instagram', $this->criteria->onInstagram],
            ] as [$name, $icon, $isOn]
        ) {
            $pills[] = FilterPill::link($name, $icon, 'players.directory.filter.' . $name, $isOn, $this->changed($name, $isOn ? null : 1));
        }

        return $pills;
    }

    /**
     * The same list one page longer, landing on its first new card; null when the list ends or the page is at its
     * maximum.
     */
    public function showMoreUrl(PlayersDirectoryPage $page): null|string
    {
        $next = $this->criteria->nextLimit();

        if ($next === null || $page->hasMore() === false) {
            return null;
        }

        return $this->longerUrl($next);
    }

    /**
     * The whole list, landing on its first new card; null when it is longer than one page may be
     */
    public function showAllUrl(PlayersDirectoryPage $page): null|string
    {
        return $page->total <= PlayersDirectoryCriteria::MAX_LIMIT ? $this->longerUrl(PlayersDirectoryCriteria::MAX_LIMIT) : null;
    }

    private function longerUrl(int $limit): string
    {
        return $this->url(array_merge($this->criteria->queryParameters(), ['limit' => $limit])) . '#players-directory-card-' . ($this->criteria->limit + 1);
    }

    /**
     * The same list in another period (Most active's full list: Week · Month · last month · All time), from its first
     * card.
     *
     * @return array<string, string> CommunityPeriod value => URL
     */
    public function getPeriodUrls(): array
    {
        $urls = [];

        foreach (CommunityPeriod::cases() as $period) {
            $urls[$period->value] = $this->changed('period', $period->isDefault() ? null : $period->value);
        }

        return $urls;
    }

    /**
     * The same list counting all results or solo ones only.
     *
     * @return array<string, string> MostActiveKind value => URL
     */
    public function getKindUrls(): array
    {
        $urls = [];

        foreach (MostActiveKind::cases() as $kind) {
            $urls[$kind->value] = $this->changed('kind', $kind->isDefault() ? null : $kind->value);
        }

        return $urls;
    }

    /**
     * The first day of the closed month "last month" means - for its label.
     */
    public function getLastMonthStart(): \DateTimeImmutable
    {
        return CommunityPeriod::LastMonth->window($this->clock->now())['start'] ?? $this->clock->now();
    }

    /**
     * The same order, period and kind without any filter.
     */
    public function getClearFiltersUrl(): string
    {
        $parameters = array_intersect_key($this->criteria->queryParameters(), ['sort' => true, 'period' => true, 'kind' => true]);

        return $this->url($parameters, withScope: false) . '#players-directory';
    }

    /**
     * This list with one thing changed (null = without it), from its first card.
     */
    private function changed(string $name, null|string|int $value): string
    {
        $parameters = $this->criteria->queryParameters();
        unset($parameters['limit'], $parameters[$name]);

        if ($value !== null) {
            $parameters[$name] = $value;
        }

        return $this->url($parameters, withScope: $name !== 'scope') . '#players-directory';
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function url(array $parameters, bool $withScope = true): string
    {
        if ($this->scopeFixed && $this->criteria->scope->country !== null) {
            return $this->urlGenerator->generate('players_per_country', [
                'countryCode' => $this->criteria->scope->country->name,
            ] + $parameters);
        }

        $scope = $withScope ? $this->criteria->scope->queryValue() : null;

        return $this->urlGenerator->generate('players_directory', ($scope === null ? [] : ['scope' => $scope]) + $parameters);
    }
}
