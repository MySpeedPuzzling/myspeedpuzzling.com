<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Events;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetEventsViewerData;
use SpeedPuzzling\Web\Query\GetEventDeletionFacts;
use SpeedPuzzling\Web\Query\GetOrganizedEvents;
use SpeedPuzzling\Web\Results\OrganizedEvent;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\Organizations\ViewerOrganizing;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OrganizerBadge;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Manage events" (docs/features/events-page/README.md, docs/features/organizations/README.md P9): the viewer's
 * organizations first, each with its series and one-time events under it, then every other event and series the viewer
 * created or maintains - with its status and its actions. The count is the one of the page header's "Manage events (n)"
 * button (EventsViewerData::organizedCount()): organizations plus the items not under one of them.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OrganizedEventsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetEventsViewerData $getEventsViewerData,
        readonly private ViewerOrganizing $viewerOrganizing,
        readonly private GetOrganizedEvents $getOrganizedEvents,
        readonly private GetEventDeletionFacts $getEventDeletionFacts,
        readonly private EventRounds $eventRounds,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/you-organize',
        name: 'organized_events',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->redirectToRoute('events');
        }

        $viewer = $this->getEventsViewerData->forPlayer($profile->playerId);
        // The account menu of this very page is right, without a statement of its own
        $this->viewerOrganizing->remember($viewer->organizing());
        $today = $this->clock->now();
        $ownOrganizationIds = $viewer->organizedOrganizationIds();
        $items = $this->getOrganizedEvents->byIds(
            $viewer->organizedCompetitionIds(),
            $viewer->organizedSeriesIds(),
            $ownOrganizationIds,
        );

        // Whoever organises an event too finds it in their own lists
        $refereedIds = array_values(array_diff($viewer->refereedCompetitionIds, array_map(strval(...), array_keys($viewer->organizedCompetitions))));
        $organizations = [];
        /** @var array<string, list<OrganizedEvent>> $underOrganization */
        $underOrganization = [];
        $rest = [];

        foreach ($items as $item) {
            if ($item->isOrganization()) {
                $organizations[] = $item;
            } elseif ($item->organizationId !== null && in_array($item->organizationId, $ownOrganizationIds, true)) {
                $underOrganization[$item->organizationId][] = $item;
            } else {
                $rest[] = $item;
            }
        }

        $groups = [];

        foreach (self::sorted($organizations, $today) as $organization) {
            $groups[] = [
                'organization' => $organization,
                'items' => self::sorted($underOrganization[$organization->id] ?? [], $today),
            ];
        }

        // An organization with something ahead before one where everything is over
        $isOver = static fn (array $group): bool => array_all($group['items'], static fn (OrganizedEvent $item): bool => $item->badge($today) === OrganizerBadge::Past);
        usort($groups, static fn (array $a, array $b): int => $isOver($a) <=> $isOver($b));

        return $this->render('events/organized.html.twig', [
            'groups' => $groups,
            'items' => self::sorted($rest, $today),
            'refereed' => $this->refereed($refereedIds, $today),
            'total' => count($groups) + count($rest),
            'has_leagues' => $viewer->organizesLeagues,
            'today' => $today,
            // What Delete in an event's ⋯ menu names
            'deletions' => $this->getEventDeletionFacts->ofEvents($viewer->organizedCompetitionIds()),
        ]);
    }

    /**
     * The events the viewer only enters times at, each with its rounds of today - `main` is the one of them to enter now.
     *
     * @param list<string> $competitionIds
     *
     * @return list<array{event: OrganizedEvent, rounds: list<EventRound>, main: null|string}>
     */
    private function refereed(array $competitionIds, DateTimeImmutable $today): array
    {
        $refereed = [];

        foreach ($competitionIds === [] ? [] : self::sorted($this->getOrganizedEvents->byIds($competitionIds, [], []), $today) as $event) {
            $rounds = $event->badge($today) === OrganizerBadge::Live ? array_values(array_filter($this->eventRounds->of($event->id), static fn (EventRound $round): bool => $round->today)) : [];
            $main = LeagueNightsNow::of($rounds)->main;
            $refereed[] = ['event' => $event, 'rounds' => $rounds, 'main' => $main instanceof EventRound ? $main->round->id : null];
        }

        return $refereed;
    }

    /**
     * What is on now, what was rejected, then what comes next by its day (a draft and one waiting for approval too - its pill
     * says so), without a day, overdue drafts, and what is over (the latest first)
     *
     * @param list<OrganizedEvent> $items
     *
     * @return list<OrganizedEvent>
     */
    private static function sorted(array $items, DateTimeImmutable $today): array
    {
        $day = static fn (OrganizedEvent $item): null|string => ($item->isSeries() ? $item->nextEditionDate ?? $item->lastEditionDate : $item->startDate)?->format('Y-m-d');
        $rank = static fn (OrganizedEvent $item): int => match ($item->badge($today)) {
            OrganizerBadge::Live => 0,
            // The reason waits to be read
            OrganizerBadge::Rejected => 1,
            OrganizerBadge::Past => 5,
            default => match (true) {
                $day($item) === null => 3,
                // A draft nobody published in time
                $day($item) < $today->format('Y-m-d') => 4,
                default => 2,
            },
        };

        usort($items, static fn (OrganizedEvent $a, OrganizedEvent $b): int => $rank($a) <=> $rank($b)
            ?: ($a->badge($today) === OrganizerBadge::Past ? $day($b) <=> $day($a) : $day($a) <=> $day($b))
            ?: strcmp(SearchText::fold($a->name), SearchText::fold($b->name)));

        return $items;
    }
}
