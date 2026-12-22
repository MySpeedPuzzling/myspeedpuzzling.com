<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetVenueAttendance;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenuePartnersToConfirm;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueSubstitution;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The hosts' attendance view of an event at the online venue (docs/features/online-competitions/venue.md §3): waiting
 * for an answer (each check-in with "Let in as …", "Let in as a new person" or, for "I'm playing instead of …", the
 * person replaced - and "Don't let in"), then whose pair or team a host has to confirm while they are in already
 * (venue-parts.md §9), arrived, not on the list, missing, replaced by a substitute - with "Take back" on every arrival. Hosts =
 * the event's organisers (ONLINE_ROUNDS_MANAGE, the organisation's team included). Live: the venue's data-free Mercure
 * signal of the event, polling behind it; `?part=list` answers the list part alone for that refetch. Never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueAttendanceController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly OnlineVenueRepository $venueRepository,
        private readonly GetVenueAttendance $getVenueAttendance,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly VenueSubstitution $venueSubstitution,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/prichody',
            'en' => '/en/online-competitions/{competitionId}/attendance',
            'es' => '/es/online-competitions/{competitionId}/attendance',
            'ja' => '/ja/online-competitions/{competitionId}/attendance',
            'fr' => '/fr/online-competitions/{competitionId}/attendance',
            'de' => '/de/online-competitions/{competitionId}/attendance',
        ],
        name: 'online_venue_attendance',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event is 404, not 403
        $competition = $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $competitionId = $competition->id->toString();

        $organization = $competition->organization ?? $competition->series?->organization;
        $venue = $organization !== null ? $this->venueRepository->findOfOrganization($organization->id->toString()) : null;
        $attendance = $this->getVenueAttendance->ofCompetition($competitionId);

        // Who gave every round to a substitute is neither here nor missing
        $replaced = array_values(array_filter($attendance['people'], static fn (VenueAttendanceRow $row): bool => $row->isReplaced()));
        $people = array_filter($attendance['people'], static fn (VenueAttendanceRow $row): bool => $row->isReplaced() === false);
        // An open link and no list (venue.md §3 "As built: an event without a list"): everybody came by the link, so
        // whoever is here has arrived - "not on your list" is said only of a request that waits
        $withoutList = $competition->onlineJoinToken !== null
            && array_all($attendance['people'], static fn (VenueAttendanceRow $row): bool => $row->notOnList);
        $arrived = array_values(array_filter($people, static fn (VenueAttendanceRow $row): bool => $row->isHere() && ($row->notOnList === false || $withoutList)));
        $newcomers = $withoutList ? [] : array_values(array_filter($people, static fn (VenueAttendanceRow $row): bool => $row->isHere() && $row->notOnList));
        $missing = array_values(array_filter($people, static fn (VenueAttendanceRow $row): bool => $row->isHere() === false));

        $response = $this->render($request->query->getString('part') === 'list' ? 'online_venue/_attendance_list.html.twig' : 'online_venue/attendance.html.twig', [
            'competition' => $competition,
            'venue' => $venue,
            'waiting' => $attendance['waiting'],
            'to_confirm' => array_values(array_filter($attendance['toConfirm'], static fn (VenuePartnersToConfirm $one): bool => $one->isUrgent() === false)),
            'urgent' => self::ofRunningRounds($attendance['toConfirm']),
            'round_choices' => $this->venueSubstitution->roundChoices($competition, $attendance['waiting'], $this->clock->now()),
            'arrived' => $arrived,
            'newcomers' => $newcomers,
            'missing' => $missing,
            'replaced' => $replaced,
            'without_list' => $withoutList,
            'without_partner' => self::withoutPartner($people),
            'facts' => $attendance['facts'],
            'changes_at' => $attendance['changesAtMs'],
            // Arrival times in the zone of the event's first round with online timing
            'event_timezone' => ($this->onlineRoundRepository->ofCompetition($competitionId)[0] ?? null)?->round->displayTimezone() ?? 'UTC',
            'topic' => OnlineVenueLiveUpdates::attendanceTopic($competitionId),
            'csrf_token_id' => OnlineVenueAnswerController::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The pairs and teams of rounds that run already, a group per round
     *
     * @param list<VenuePartnersToConfirm> $toConfirm
     *
     * @return list<array{id: string, name: string, waiting: list<VenuePartnersToConfirm>}>
     */
    private static function ofRunningRounds(array $toConfirm): array
    {
        $rounds = [];

        foreach ($toConfirm as $one) {
            if ($one->isUrgent()) {
                $team = $one->teams[0];
                $rounds[$team->roundId] ??= ['id' => $team->roundId, 'name' => $team->roundName, 'waiting' => []];
                $rounds[$team->roundId]['waiting'][] = $one;
            }
        }

        return array_values($rounds);
    }

    /**
     * Who is here and has nobody to play with, per pair and team round that has not started: entered in it, or their own
     * "I don't know yet" (venue-parts.md §9)
     *
     * @param array<VenueAttendanceRow> $people
     *
     * @return list<array{round: string, startsAt: string, names: list<string>}> by start
     */
    private static function withoutPartner(array $people): array
    {
        $rounds = [];

        foreach ($people as $person) {
            foreach ($person->isHere() ? $person->withoutPartner : [] as $round) {
                $rounds[$round['id']] ??= ['round' => $round['name'], 'startsAt' => $round['startsAt'], 'names' => []];
                $rounds[$round['id']]['names'][] = $person->name;
            }
        }

        uasort($rounds, static fn (array $a, array $b): int => $a['startsAt'] <=> $b['startsAt']);

        return array_values($rounds);
    }
}
