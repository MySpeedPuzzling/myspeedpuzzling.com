<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetCompetitionRounds;
use SpeedPuzzling\Web\Results\ConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Results\NotConnectedCompetitionParticipant;
use SpeedPuzzling\Web\Results\CompetitionRoundInfo;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\ChartColour;
use SpeedPuzzling\Web\Value\FilterPill;
use Symfony\UX\Chartjs\Builder\ChartBuilderInterface;
use Symfony\UX\Chartjs\Model\Chart;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class CompetitionParticipants
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $competitionId = '';

    private const string FILTER_FIRST_TRIES = 'first_tries';

    /** @var array<string> */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'rounds'))]
    public array $roundsFilter = [];

    /** For members: dropped for everybody else, whatever a request or an address carries */
    #[LiveProp(writable: true, url: new UrlMapping(as: self::FILTER_FIRST_TRIES))]
    public bool $firstTryOnly = false;

    /**
     * "This is me" next to each name nobody is linked to (participant-linking.md §6.3): the page says so - a signed-in
     * viewer who is not going and asks nothing yet, on a publicly visible event (EventAttendance, no statement here)
     */
    #[LiveProp]
    public bool $viewerMayClaim = false;

    /** @var array<ConnectedCompetitionParticipant> */
    public array $connectedParticipants = [];

    /** @var array<NotConnectedCompetitionParticipant> */
    public array $notConnectedParticipants = [];

    /** @var array<string, CompetitionRoundInfo> */
    public array $competitionRounds = [];

    /** @var array<string, array<string>> */
    public array $participantsRounds = [];

    public function __construct(
        readonly private GetCompetitionParticipants $getCompetitionParticipants,
        readonly private GetCompetitionRounds $getCompetitionRounds,
        readonly private ChartBuilderInterface $chartBuilder,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private RoundNames $roundNames,
    ) {
    }

    #[PostMount]
    #[PreReRender]
    public function populate(): void
    {
        // Round chips filter participants by their round assignment - without any assignment
        // (e.g. rounds entered only to describe the puzzles) every chip would filter to nothing
        $this->competitionRounds = $this->getCompetitionRounds->hasParticipantsAssignedToRounds($this->competitionId)
            ? $this->getCompetitionRounds->ofCompetition($this->competitionId)
            : [];

        // Both filters also come from the address
        $this->roundsFilter = array_values(array_intersect($this->roundsFilter, array_keys($this->competitionRounds)));

        // Without rounds the row of filters is not on the page: nothing there could switch it off again
        if ($this->competitionRounds === [] || $this->isMember() === false) {
            $this->firstTryOnly = false;
        }

        $this->participantsRounds = $this->getCompetitionRounds->forAllCompetitionParticipants($this->competitionId, $this->roundsFilter);
        $this->connectedParticipants = $this->getCompetitionParticipants->getConnectedParticipants(
            $this->competitionId,
            $this->roundsFilter,
            $this->firstTryOnly,
            // The player sees their own profile on the list, private or not
            $this->retrieveLoggedUserProfile->getProfile()?->playerId,
        );
        $this->notConnectedParticipants = $this->getCompetitionParticipants->getNotConnectedParticipants($this->competitionId, $this->roundsFilter);
    }

    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        if ($filter === self::FILTER_FIRST_TRIES) {
            $this->firstTryOnly = !$this->firstTryOnly;

            return;
        }

        // A round, one at a time: a tap on the chosen one brings everybody back. populate() drops what is no round of the event
        $this->roundsFilter = in_array($filter, $this->roundsFilter, true) ? [] : [$filter];
    }

    #[LiveAction]
    public function clearFilters(): void
    {
        $this->roundsFilter = [];
        $this->firstTryOnly = false;
    }

    /**
     * How many filters are on
     */
    public function getFiltersOn(): int
    {
        return count($this->roundsFilter) + ($this->firstTryOnly ? 1 : 0);
    }

    /**
     * Whether anybody has a time to be ordered by - without one the list has no places and no word about them
     */
    public function hasAverages(): bool
    {
        return array_any($this->connectedParticipants, static fn (ConnectedCompetitionParticipant $participant): bool => $participant->averageTime !== null);
    }

    /**
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        return [
            new FilterPill(self::FILTER_FIRST_TRIES, 'first', 'filters.first_tries', $this->firstTryOnly),
            ...$this->getRoundPills(),
        ];
    }

    /**
     * The rounds are for everybody, the other filters for members. The chosen one first
     *
     * @return list<FilterPill>
     */
    public function getRoundPills(): array
    {
        $pills = array_map(
            fn (CompetitionRoundInfo $round): FilterPill => FilterPill::round($round->id, $this->roundNames->shown($round->name, $round->generatedName), $round->color, in_array($round->id, $this->roundsFilter, true)),
            array_values($this->competitionRounds),
        );
        usort($pills, static fn (FilterPill $a, FilterPill $b): int => $b->isOn <=> $a->isOn);

        return $pills;
    }

    public function isMember(): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->activeMembership === true;
    }

    public function getChart(): Chart
    {
        $labels = [];
        $chartData = [];
        $backgrounds = [];

        // Filter participants with valid average time, exclude private players
        $participantsWithAverageTime = array_filter(
            array: $this->connectedParticipants,
            callback: fn (ConnectedCompetitionParticipant $participant): bool => $participant->averageTime !== null && $participant->isPrivate === false,
        );

        foreach ($participantsWithAverageTime as $index => $participant) {
            $labels[] = sprintf(
                '%d. %s',
                $index + 1,
                $participant->participantName
            );

            $chartData[] = $participant->averageTime;

            if ($participant->playerId !== null && $this->retrieveLoggedUserProfile->getProfile()?->playerId === $participant->playerId) {
                $backgrounds[] = ChartColour::You->value;
            } elseif ($this->firstTryOnly === true) {
                $backgrounds[] = 'rgba(105, 179, 254, 0.6)';
            } else {
                $backgrounds[] = ChartColour::Bars->value;
            }
        }

        $chart = $this->chartBuilder->createChart(Chart::TYPE_BAR);
        $chart->setData([
            'labels' => $labels,
            'datasets' => [
                [
                    'backgroundColor' => $backgrounds,
                    'data' => $chartData,
                ],
            ],
        ]);

        $chart->setOptions([
            'scales' => [
                'x' => [
                    'grid' => [
                        'display' => false,
                    ],
                    'ticks' => [
                        'display' => false,
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
        ]);

        return $chart;
    }
}
