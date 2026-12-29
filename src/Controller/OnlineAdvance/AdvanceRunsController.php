<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRequest;
use SpeedPuzzling\Web\Query\GetAdvanceMediaPastRetention;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHosts;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunRelease;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The hosts' page of a round's solves in advance (docs/features/online-competitions/venue-parts.md §7): the recordings
 * to check, the accepted ones held until the round has ended, the rest - and, for the private address, who asks to take
 * part. Everything moving posts to a route of its own. Never cached.
 */
final class AdvanceRunsController extends AbstractController
{
    public function __construct(
        private readonly AdvanceHosts $advanceHosts,
        private readonly AdvanceSolving $advanceSolving,
        private readonly OnlineAdvanceRequestRepository $requestRepository,
        private readonly VenueNameMatcher $nameMatcher,
        private readonly CompetitionParticipantRoundRepository $participantRoundRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem',
            'en' => '/en/online-rounds/{roundId}/advance',
            'es' => '/es/online-rounds/{roundId}/advance',
            'ja' => '/ja/online-rounds/{roundId}/advance',
            'fr' => '/fr/online-rounds/{roundId}/advance',
            'de' => '/de/online-rounds/{roundId}/advance',
        ],
        name: 'online_advance_runs',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): Response
    {
        $onlineRound = $this->advanceHosts->onlineRound($roundId);
        $round = $onlineRound->round;
        $roundId = $round->id->toString();
        $now = $this->clock->now();
        $clock = RoundClock::fromRound($round, $now);

        $addressToken = $this->advanceSolving->addressTokenOf($onlineRound);

        $response = $this->render('online_advance/runs.html.twig', [
            'competition' => $round->competition,
            'round' => $round,
            'online_round' => $onlineRound,
            'recording_possible' => $this->advanceSolving->isRecordingPossible($onlineRound),
            'lists' => $this->advanceHosts->lists($roundId),
            'requests' => $this->requests($round),
            'has_ended' => $clock->hasEnded(),
            'window' => AdvanceWindow::of($onlineRound, $now),
            'may_release_by_hand' => AdvanceRunRelease::mayReleaseByHand($round, $now),
            // Put off without a new date: the pictures go, counted from the planned end
            'deleted_from' => AdvanceRunRelease::plannedEnd($round)->modify(sprintf('+%d days', GetAdvanceMediaPastRetention::NEVER_RAN_DAYS)),
            'address' => $addressToken !== null
                ? $this->generateUrl('online_advance_ask', ['token' => $addressToken], UrlGeneratorInterface::ABSOLUTE_URL)
                : null,
            'csrf_token_id' => AdvanceHostActions::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * Who typed a name at the private address, and whom of the event it may be - said to the hosts only
     *
     * @return list<array{request: OnlineAdvanceRequest, people: list<array{id: string, name: string, linked: bool}>, isNew: bool}>
     */
    private function requests(CompetitionRound $round): array
    {
        $views = [];

        foreach ($this->requestRepository->pendingOfRound($round->id->toString()) as $request) {
            $matches = $this->nameMatcher->match($round->competition->id->toString(), $request->typedName);
            $people = [];

            foreach ([...$matches->exact, ...$matches->similar] as $candidate) {
                $inRound = $this->participantRoundRepository->findOfParticipantInRound($candidate->participantId, $round->id->toString()) !== null;

                // A pair/team is put together on the participants sheet, never from here
                if ($inRound || $round->category === RoundCategory::Solo) {
                    $people[] = ['id' => $candidate->participantId, 'name' => $candidate->name, 'linked' => $candidate->linked];
                }
            }

            $views[] = [
                'request' => $request,
                'people' => $people,
                'isNew' => $matches->exact === [] && $round->category === RoundCategory::Solo,
            ];
        }

        return $views;
    }
}
