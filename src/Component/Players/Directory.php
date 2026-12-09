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
use SpeedPuzzling\Web\Value\MostActiveKind;
use SpeedPuzzling\Web\Value\PlayersDirectoryCriteria;
use SpeedPuzzling\Web\Value\PlayersDirectorySort;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use SpeedPuzzling\Web\Value\UsState;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * The directory of puzzlers (docs/features/players-page/README.md, stream S5): filters, sorts, cards, Show more.
 * Used by "Browse all puzzlers" (any scope, "Where" in the filter bar) and the country pages (`scopeFixed`: the
 * country is in the path). A plain GET form: every list is a URL, "Show more" asks for a longer page.
 */
#[AsTwigComponent]
final class Directory
{
    public PlayersDirectoryCriteria $criteria;

    // On a country page the country is in the path - no "Where", and every link stays on that page
    public bool $scopeFixed = false;

    public function __construct(
        readonly private GetPlayersDirectory $getPlayersDirectory,
        readonly private GetCommunityScopeStats $getCommunityScopeStats,
        readonly private UrlGeneratorInterface $urlGenerator,
        readonly private ClockInterface $clock,
    ) {
        $this->criteria = new PlayersDirectoryCriteria(CommunityScope::world());
    }

    public function getPage(): PlayersDirectoryPage
    {
        return $this->getPlayersDirectory->search($this->criteria);
    }

    /**
     * The "Where" choices: every country with registered puzzlers, most puzzlers first (the country typeahead's order,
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
     * The "State" select (docs/features/us-states.md) - only while the scope is the United States, else none
     *
     * @return array<string, string> name => `?state=` value
     */
    public function getStates(): array
    {
        if ($this->criteria->scope->country !== CountryCode::us) {
            return [];
        }

        $states = [];

        foreach (UsState::choices() as $name => $code) {
            $states[$name] = UsState::from($code)->urlCode();
        }

        return $states;
    }

    /**
     * @return list<PlayersDirectorySort>
     */
    public function getSorts(): array
    {
        return PlayersDirectorySort::cases();
    }

    /**
     * Where the filter form submits: this page without any parameter - the form brings them all.
     */
    public function getFormAction(): string
    {
        if ($this->scopeFixed && $this->criteria->scope->country !== null) {
            return $this->urlGenerator->generate('players_per_country', [
                'countryCode' => $this->criteria->scope->country->name,
            ]);
        }

        return $this->urlGenerator->generate('players_directory');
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

        return $this->url(array_merge($this->criteria->queryParameters(), ['limit' => $next])) . '#players-directory-card-' . ($this->criteria->limit + 1);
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
            $parameters = $this->criteria->queryParameters();
            unset($parameters['period'], $parameters['limit']);

            if ($period->isDefault() === false) {
                $parameters['period'] = $period->value;
            }

            $urls[$period->value] = $this->url($parameters) . '#players-directory';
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
            $parameters = $this->criteria->queryParameters();
            unset($parameters['kind'], $parameters['limit']);

            if ($kind->isDefault() === false) {
                $parameters['kind'] = $kind->value;
            }

            $urls[$kind->value] = $this->url($parameters) . '#players-directory';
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
     * The same scope and order without any filter.
     */
    public function getClearFiltersUrl(): string
    {
        $parameters = $this->criteria->sort->isDefault() ? [] : ['sort' => $this->criteria->sort->value];

        return $this->url($parameters) . '#players-directory';
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function url(array $parameters): string
    {
        if ($this->scopeFixed && $this->criteria->scope->country !== null) {
            return $this->urlGenerator->generate('players_per_country', [
                'countryCode' => $this->criteria->scope->country->name,
            ] + $parameters);
        }

        $scope = $this->criteria->scope->queryValue();

        return $this->urlGenerator->generate('players_directory', ($scope === null ? [] : ['scope' => $scope]) + $parameters);
    }
}
