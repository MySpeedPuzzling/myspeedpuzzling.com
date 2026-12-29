<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetRoundResultsOverview;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\RoundStopwatchState;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplaysPresence;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Services\RoundSecretPuzzles;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The round stopwatch's control page (docs/features/competitions-management/README.md "Round Stopwatch"): its clock as
 * every device shows it, and the actions the clock allows now - start (now, in 10 s, at a chosen moment of the round's
 * zone), cancel a countdown, stop, reset (AbstractRoundStopwatchController); a stopped round with online timing offers
 * no Start (it ended - a Reset runs it again). round_stopwatch_controller.js keeps the clock and the buttons current
 * while the page stays open.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageRoundStopwatchController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetRoundResultsOverview $getRoundResultsOverview,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly ClockInterface $clock,
        private readonly SecretRevealPreview $secretRevealPreview,
        private readonly RoundSecretPuzzles $roundSecretPuzzles,
        private readonly CompetitionDisplaysPresence $displaysPresence,
        private readonly PartnersOfEvent $partnersOfEvent,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-stopek-kola/{roundId}',
            'en' => '/en/manage-round-stopwatch/{roundId}',
            'es' => '/es/manage-round-stopwatch/{roundId}',
            'ja' => '/ja/manage-round-stopwatch/{roundId}',
            'fr' => '/fr/manage-round-stopwatch/{roundId}',
            'de' => '/de/manage-round-stopwatch/{roundId}',
        ],
        name: 'manage_round_stopwatch',
    )]
    public function __invoke(string $roundId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        // The seating step before an in-person round starts (docs/features/competitions-management/seating.md)
        $roundOverview = $this->getRoundResultsOverview->forRound($roundId);
        $now = $this->clock->now();
        $timezone = $round->displayTimezone();
        // "Reveal the puzzles" next to the start: the round's puzzles waiting for the stopwatch start (nameless until everybody
        // sees them - the page stands on a screen), and the list + stopwatch the tick confirms - nothing of it without one
        $stopwatchReveal = $this->secretRevealPreview->byStopwatchStart($round, $now);

        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());
        $onlineTiming = $onlineRound !== null;

        return $this->render('manage_round_stopwatch.html.twig', [
            'round' => $round,
            'competition' => $round->competition,
            'round_overview' => $roundOverview,
            'stopwatch' => RoundStopwatchState::ofRound($round, $now, $onlineRound?->extraMinutes),
            'server_now_ms' => RoundClock::milliseconds($now),
            'state_url' => $this->generateUrl('round_stopwatch_state', ['roundId' => $round->id->toString()]),
            // "Extra time 1:48 · 3 still going" while an online round's extra time runs (extra-time.md)
            'still_going_url' => $onlineRound?->extraMinutes === null ? null : $this->generateUrl('round_stopwatch_still_going', ['roundId' => $round->id->toString()]),
            // An ended online round is never resumed - no Start while it is stopped, only Reset (README §5.1)
            'online_timing' => $onlineTiming,
            // Without the "I'm ready" step "ready" means nothing: the line counts who has the page open (ready-step.md)
            'online_asks_ready' => $onlineRound === null || $onlineRound->asksReady,
            // Null: no such round, no such line (venue-parts.md §9)
            'pairs_to_confirm' => $onlineTiming && $round->category !== RoundCategory::Solo ? $this->partnersOfEvent->toConfirmIn($competitionId, $round->id->toString()) : null,
            'timezone' => $timezone,
            // "Start at": the round's planned start while it lies ahead, else the next whole minute but one - in the
            // round's zone, the zone the organiser reads every start of the round in
            'start_at_value' => RoundTimezone::toLocal(self::startAtSuggestion($round->startsAt, $now), $timezone)->format('Y-m-d\TH:i:s'),
            'start_at_min' => RoundTimezone::toLocal($now, $timezone)->format('Y-m-d\TH:i'),
            'stopwatch_reveal' => $stopwatchReveal === [] ? [] : RoundSecretPuzzles::atStopwatchStart($round, $stopwatchReveal, $this->roundSecretPuzzles->ofRound($round, $now)),
            'stopwatch_reveal_hash' => $stopwatchReveal !== [] ? SecretRevealPreview::stopwatchStartHash($stopwatchReveal, $round) : null,
            // "Spotlight on displays" (competition toolkit v2 L2): only for an event with displays - the cached answer the
            // display signals keep warm (0 statements); COMPETITION_EDIT above is exactly COMPETITION_TOOLKIT_MANAGE
            'display_spotlight' => $this->displaysPresence->forRound($round->id->toString())->displays,
        ]);
    }

    private static function startAtSuggestion(DateTimeImmutable $plannedStart, DateTimeImmutable $now): DateTimeImmutable
    {
        if ($plannedStart > $now) {
            return $plannedStart;
        }

        return $now->setTimestamp(intdiv($now->getTimestamp(), 60) * 60 + 120);
    }
}
