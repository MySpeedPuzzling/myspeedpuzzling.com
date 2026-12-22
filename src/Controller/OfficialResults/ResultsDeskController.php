<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OfficialResults;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionAdvancementSteps;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Query\GetRoundStandingRules;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\AdvancementStepsView;
use SpeedPuzzling\Web\Results\OfficialResultsRound;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueUnfinishedTimes;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\PlannedRoundPuzzles;
use SpeedPuzzling\Web\Services\Leagues\SubstituteNightsNotCounted;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\OfficialResultsRounds;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHosts;
use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The results desk of one round (docs/features/competitions-management/results-desk.md): the ranked table with
 * inline edits, qualified marks and the qualification helpers, advancing the qualified, publishing, the export.
 * Desktop/tablet-first, the event's organisers only. The page bootstraps the same state the JSON endpoint
 * `official_results_round_state` answers and follows the round's private Mercure topic with the subscription in it
 * (OfficialResultsSubscription); every write goes through the official results JSON endpoints.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ResultsDeskController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetRoundResultEntries $getRoundResultEntries,
        private readonly OfficialResultsRounds $officialResultsRounds,
        private readonly OfficialResultsSubscription $subscription,
        private readonly ClockInterface $clock,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly GetCompetitionAdvancementSteps $getCompetitionAdvancementSteps,
        private readonly GetRoundStandingRules $getRoundStandingRules,
        private readonly PlannedRoundPuzzles $plannedRoundPuzzles,
        private readonly LeagueUnfinishedTimes $leagueUnfinishedTimes,
        private readonly SubstituteNightsNotCounted $substituteNightsNotCounted,
        private readonly GetOnlineAdvanceRounds $getOnlineAdvanceRounds,
        private readonly AdvanceHosts $advanceHosts,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-vysledku-kola/{roundId}',
            'en' => '/en/manage-round-results/{roundId}',
            'es' => '/es/manage-round-results/{roundId}',
            'ja' => '/ja/manage-round-results/{roundId}',
            'fr' => '/fr/manage-round-results/{roundId}',
            'de' => '/de/manage-round-results/{roundId}',
        ],
        name: 'results_desk',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(string $roundId): Response
    {
        $round = $this->roundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $roundId = $round->id->toString();

        $competition = $this->getCompetitionEvents->byId($competitionId);
        $rounds = $this->officialResultsRounds->forCompetition($competitionId);

        $thisRound = null;
        foreach ($rounds as $candidate) {
            if ($candidate->id() === $roundId) {
                $thisRound = $candidate;
            }
        }

        if ($thisRound === null) {
            throw $this->createNotFoundException();
        }

        $isPubliclyVisible = $this->isCompetitionPubliclyVisible->check($competitionId);

        // A league night with a puzzle plan: the desk starts each entry from its planned puzzle
        $overview = $thisRound->overview;
        $planned = $this->plannedRoundPuzzles->ofRound($roundId, $overview->puzzleFormat, $overview->puzzlesToSolve);

        $notCountedIn = $overview->isLeagueNight && $overview->category !== 'solo' ? $this->substituteNightsNotCounted->ofRound($roundId) : [];

        $countries = [];
        foreach (CountryCode::cases() as $country) {
            $countries[$country->name] = $country->value;
        }

        // The declared advancement steps this round feeds (competition toolkit A8) - a banner with presets; none = the desk
        // as it always was
        $steps = $this->getCompetitionAdvancementSteps->ofCompetition($competitionId);
        $advancementSteps = $steps === [] ? [] : AdvancementStepsView::of($steps, $rounds)->forSourceRound($roundId);

        // The standings counting this round (world-series-rules.md W1-b/W1-c): `round.noShowStandings` - the publish
        // readiness line names them; `round.penalisedMissing` - the help line under "Pieces missing". Absent otherwise.
        $standingKeys = $this->getRoundStandingRules->forRound($roundId)->roundKeys(withNoShows: true);

        // A league night: what a result that did not finish counts as in each league adding time per missing piece -
        // "counts as 1:37:10 in the league" in the editor's preview and under a saved result (LeagueUnfinishedTimes).
        // Absent otherwise; a page-level key, so a refreshed round overview never drops it
        $leagueUnfinished = $overview->isLeagueNight ? $this->leagueUnfinishedTimes->forRound($roundId, $overview->minutesLimit) : [];

        $isOnlineHost = $this->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        // Nobody goes on from this round: an online event without advancement steps and no later round of its category.
        // The desk then keeps "Qualified" (column, filter, count, menu) out of sight until somebody is marked, as on a
        // league night - drawing only, every way to mark stays (host quick wins 2026-12-21)
        $laterOfCategory = array_filter(
            $rounds,
            static fn (OfficialResultsRound $other): bool => $other->id() !== $roundId
                && $other->overview->category === $overview->category
                && $other->overview->startsAt >= $overview->startsAt,
        );
        $nothingGoesOn = $competition->isOnline && $steps === [] && $laterOfCategory === [];

        $response = $this->render('official_results/results_desk.html.twig', [
            'advancement_steps' => $advancementSteps,
            'competition' => $competition,
            'round' => $thisRound,
            'rounds' => $rounds,
            // A draft (or an edition of a draft series) says so instead of the approval wording
            // (docs/features/organizations/README.md "Drafts") - asked only of an event that is not public
            'is_draft' => $isPubliclyVisible === false && $round->competition->isHiddenAsDraft(),
            'state' => [
                'serverNow' => $this->clock->now()->format(\DateTimeInterface::ATOM),
                'topic' => OfficialResultsLiveUpdates::topic($roundId),
                'competition' => [
                    'id' => $competition->id,
                    'name' => $competition->name,
                    'isOnline' => $competition->isOnline,
                    // Publishing on an event nobody can see yet tells nobody until it is approved
                    'isPubliclyVisible' => $isPubliclyVisible,
                ],
                'round' => $standingKeys !== [] ? [...$thisRound->jsonSerialize(), ...$standingKeys] : $thisRound,
                'rounds' => $rounds,
                'entries' => $this->getRoundResultEntries->forRound($roundId),
                ...($planned !== [] ? ['plannedPuzzles' => $planned] : []),
                ...($leagueUnfinished !== [] ? ['leagueUnfinished' => $leagueUnfinished] : []),
                ...($overview->isLeagueNight && $this->leagueUnfinishedTimes->penalisesFinishedMissing($roundId) ? ['leaguePenalisedMissing' => true] : []),
                // A league that does not count a night played with a substitute (README "Who played") - absent otherwise
                ...($notCountedIn !== [] ? ['substituteNotCountedIn' => $notCountedIn] : []),
                'mercure' => $this->subscription->forRound($roundId),
            ],
            'countries' => $countries,
            'nothing_goes_on' => $nothingGoesOn,
            // Solved in advance and held until the round has ended (venue-parts.md §7), for the hosts only: how many, and that
            // the question before publishing does not call them missing
            'advance_held' => $isOnlineHost ? $this->getOnlineAdvanceRounds->heldEntries($roundId) : [],
            // ... nor those whose recording nobody has checked yet: there is a time, no decision
            'advance_unchecked' => $isOnlineHost ? $this->getOnlineAdvanceRounds->uncheckedEntries($roundId) : [],
            'advance_problems' => $isOnlineHost ? $this->advanceHosts->couldNotComeIn($roundId) : [],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
