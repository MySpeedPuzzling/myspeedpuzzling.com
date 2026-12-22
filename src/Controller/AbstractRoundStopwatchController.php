<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Value\ClickMoment;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\CancelRoundStart;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Query\GetRoundStopwatchState;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\TimeProposalsSuperseded;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The round stopwatch's actions - start, stop, reset, schedule a start, cancel it (docs/features/competitions-management/
 * README.md "Round Stopwatch"): POST forms of the stopwatch control page and the projector page, organisers only
 * (COMPETITION_EDIT).
 *
 * - Every form carries the stateless CSRF token CSRF_TOKEN_ID (config/packages/csrf.php): the pages stay open for hours
 *   on a venue laptop, and the projector page is public.
 * - The open pages are told after the dispatch returned - after the commit (RoundStopwatchLiveUpdates), never from a
 *   handler.
 * - A refusal (RoundStopwatchRefused) changes nothing and is said: a flash on the control page.
 * - Asked with `Accept: application/json` (the online control room) the answer is `{"stopwatch": RoundStopwatchState}`,
 *   or `{"error": "<code>"}` - `invalid_csrf` (403) or a RoundStopwatchRefusal value (409) - `private, no-store`.
 * - Every action, the scheduled start (schedule, cancel) included, is for every organiser (the flag
 *   ONLINE_ROUNDS_FOR_ORGANISERS was retired 2026-12-09).
 * - A start (now or scheduled) may carry "Reveal the puzzles": the fields `reveal=1` + `reveal_hash` (the
 *   SecretRevealPreview::stopwatchStartHash() the page showed) - revealedFields(). Unticked or missing = nothing is
 *   revealed. A start that revealed tells the round's results pages to fetch it again (the reveal push) - the public
 *   stopwatch topic never carries anything of the puzzles.
 * - A start carries `clicked_at`, the moment of the press on the page's synced server clock - clickedAt().
 * - A cancel answered as JSON also carries `revealHash`: the stopwatchStartHash() of the round as it is after the
 *   cancel (null with nothing waiting for the stopwatch). A control room opened during the countdown shows a hash of
 *   that state, which no start after the cancel matches - it takes this one, so its tick comes back usable
 *   (online_control_controller.js). Organisers only, like the whole answer.
 */
abstract class AbstractRoundStopwatchController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'round_stopwatch';

    public function __construct(
        readonly private CompetitionRoundRepository $competitionRoundRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private RoundStopwatchLiveUpdates $liveUpdates,
        readonly private GetRoundStopwatchState $getRoundStopwatchState,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
        readonly private OfficialResultsLiveUpdates $officialResultsLiveUpdates,
        readonly private SecretRevealPreview $secretRevealPreview,
    ) {
    }

    /**
     * @param \Closure(CompetitionRound): object $message the message to dispatch - may throw RoundStopwatchRefused
     *                                                    for what the request asks (a start that is no moment)
     */
    protected function act(Request $request, string $roundId, \Closure $message, string $successRoute): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $roundId = $round->id->toString();
        $wantsJson = str_contains((string) $request->headers->get('Accept'), 'application/json');

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            if ($wantsJson) {
                return self::privateJson(['error' => 'invalid_csrf'], Response::HTTP_FORBIDDEN);
            }

            $this->addFlash('warning', $this->translator->trans('competition.stopwatch.flash.expired'));

            return $this->redirectToRoute('manage_round_stopwatch', ['roundId' => $roundId], Response::HTTP_SEE_OTHER);
        }

        try {
            $dispatched = $message($round);
            $this->liveUpdates->clockWillMove($roundId);
            $envelope = $this->messageBus->dispatch($dispatched);
        } catch (RoundStopwatchRefused $refused) {
            if ($wantsJson) {
                return self::privateJson(['error' => $refused->reason->value], Response::HTTP_CONFLICT);
            }

            $this->addFlash('warning', $this->translator->trans($refused->reason->translationKey()));

            return $this->redirectToRoute('manage_round_stopwatch', ['roundId' => $roundId], Response::HTTP_SEE_OTHER);
        }

        // After the commit - a rolled back write never reaches a page
        $state = $this->liveUpdates->stopwatchChanged($roundId);

        // A reset superseded competitors' pending time proposals (competition toolkit P1)
        $handled = $envelope->last(HandledStamp::class)?->getResult();

        if ($handled instanceof TimeProposalsSuperseded) {
            $this->officialResultsLiveUpdates->proposalsChanged($roundId, $handled->proposalIds);
        }

        if (($dispatched instanceof StartRoundStopwatch || $dispatched instanceof ScheduleRoundStart) && $dispatched->revealPuzzles) {
            $this->officialResultsLiveUpdates->puzzlesRevealed($roundId);
        }

        if ($wantsJson && $dispatched instanceof CancelRoundStart) {
            // Read again: the round as the cancel left it (the object read above may be the one from before)
            $after = $this->competitionRoundRepository->get($roundId);
            $revealed = $this->secretRevealPreview->byStopwatchStart($after, $this->now());

            return self::privateJson([
                'stopwatch' => $state ?? $this->getRoundStopwatchState->forRound($roundId),
                'revealHash' => $revealed !== [] ? SecretRevealPreview::stopwatchStartHash($revealed, $after) : null,
            ]);
        }

        if ($wantsJson) {
            return self::privateJson(['stopwatch' => $state ?? $this->getRoundStopwatchState->forRound($roundId)]);
        }

        return $this->redirectToRoute($successRoute, ['roundId' => $roundId], Response::HTTP_SEE_OTHER);
    }

    /**
     * "Reveal the puzzles" of a start form: ticked (`reveal=1`) and the list it confirmed (`reveal_hash`).
     *
     * @return array{revealPuzzles: bool, revealListHash: null|string}
     */
    protected static function revealedFields(Request $request): array
    {
        $ticked = $request->request->getString('reveal') === '1';
        $hash = $request->request->getString('reveal_hash');

        return [
            'revealPuzzles' => $ticked,
            'revealListHash' => $ticked && preg_match('/^[0-9a-f]{64}\z/', $hash) === 1 ? $hash : null,
        ];
    }

    protected function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * When the button was pressed: the page's `clicked_at` as far as it can be believed (ClickMoment), else now
     */
    protected function clickedAt(Request $request): DateTimeImmutable
    {
        return ClickMoment::trusted($request->request->getString('clicked_at'), $this->now());
    }

    protected function actingPlayerId(): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        // COMPETITION_EDIT is granted to players only
        assert($profile !== null);

        return $profile->playerId;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
