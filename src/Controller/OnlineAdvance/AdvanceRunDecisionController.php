<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\DecideAdvanceRun;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A host's decision about one recording (venue-parts.md §7): accept (as recorded, or with a corrected result), refuse
 * with a reason, give another try, or drop it so the person solves the round live. Comes back with what is true now.
 */
final class AdvanceRunDecisionController extends AbstractController
{
    public function __construct(
        private readonly AdvanceHostActions $actions,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/{runId}/rozhodnuti',
            'en' => '/en/online-rounds/{roundId}/advance/{runId}/decision',
            'es' => '/es/online-rounds/{roundId}/advance/{runId}/decision',
            'ja' => '/ja/online-rounds/{roundId}/advance/{runId}/decision',
            'fr' => '/fr/online-rounds/{roundId}/advance/{runId}/decision',
            'de' => '/de/online-rounds/{roundId}/advance/{runId}/decision',
        ],
        name: 'online_advance_decide',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'runId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId, string $runId): Response
    {
        [$onlineRound, $playerId] = $this->actions->admit($request, $roundId);
        $round = $onlineRound->round;
        $roundId = $round->id->toString();
        $competitionId = $round->competition->id->toString();
        $back = $this->redirectToRoute('online_advance_run', ['roundId' => $roundId, 'runId' => $runId], Response::HTTP_SEE_OTHER);

        if ($playerId === null) {
            return $back;
        }

        $decision = $request->request->getString('decision');
        $seen = OnlineAdvanceRunStatus::tryFrom($request->request->getString('seen')) ?? OnlineAdvanceRunStatus::Sent;

        try {
            match ($decision) {
                'accept', 'refuse' => $this->messageBus->dispatch(new DecideAdvanceRun(
                    competitionId: $competitionId,
                    roundId: $roundId,
                    runId: $runId,
                    actingPlayerId: $playerId,
                    accept: $decision === 'accept',
                    seenStatus: $seen,
                    looks: $request->request->getBoolean('looked') ? explode(',', $request->request->getString('looks')) : [],
                    seconds: $decision === 'accept' ? self::seconds($request->request->getString('time')) : null,
                    piecesPlaced: $decision === 'accept' ? self::pieces($request->request->getString('pieces')) : null,
                    reason: $decision === 'refuse' ? $request->request->getString('reason') : null,
                )),
                'another' => $this->messageBus->dispatch(new GiveAnotherAdvanceTry($competitionId, $roundId, $runId, $playerId, $seen)),
                'drop' => $this->drop($competitionId, $roundId, $runId, $playerId, $seen),
                default => null,
            };
        } catch (OnlineAdvanceRefused $refused) {
            $this->actions->refused($refused);

            return $back;
        }

        if (in_array($decision, ['accept', 'refuse', 'another', 'drop'], true)) {
            $landing = 'advance-run-' . strtolower($runId);

            // The round is over: the release follows at once (the words of the question before it)
            if ($decision === 'accept' && RoundClock::fromRound($round, $this->clock->now())->hasEnded()) {
                $this->actions->say('success', 'accepted_ended', landing: $landing, group: 'decide');
            } else {
                $this->actions->say('success', $decision, landing: $landing);
            }
        }

        return $this->redirectToRoute('online_advance_runs', ['roundId' => $roundId], Response::HTTP_SEE_OTHER);
    }

    private function drop(string $competitionId, string $roundId, string $runId, string $playerId, OnlineAdvanceRunStatus $seen): void
    {
        $participantIds = $this->messageBus->dispatch(new DropAdvanceRun($competitionId, $roundId, $runId, $playerId, $seen))->last(HandledStamp::class)?->getResult();

        // Committed: their round page opens again with the next beat, not with the cached one
        foreach (is_array($participantIds) ? $participantIds : [] as $participantId) {
            $token = is_string($participantId) ? $this->participantRepository->get($participantId)->onlineToken : null;

            if ($token !== null) {
                $this->onlineAccessLight->forget($token);
            }
        }
    }

    /**
     * The corrected time as typed: 1:23:45 or 83:45 - null: as it was recorded
     *
     * @throws OnlineAdvanceRefused
     */
    private static function seconds(string $typed): null|int
    {
        $typed = trim($typed);

        if ($typed === '') {
            return null;
        }

        if (preg_match('/^(?:(\d{1,2}):)?(\d{1,3}):([0-5]\d)$/', $typed, $parts) !== 1 || ($parts[1] !== '' && (int) $parts[2] > 59)) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::INVALID_RESULT);
        }

        return (int) $parts[1] * 3600 + (int) $parts[2] * 60 + (int) $parts[3];
    }

    /**
     * @throws OnlineAdvanceRefused
     */
    private static function pieces(string $typed): null|int
    {
        $typed = trim($typed);

        if ($typed === '') {
            return null;
        }

        if (preg_match('/^\d{1,5}$/', $typed) !== 1) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::INVALID_RESULT);
        }

        return (int) $typed;
    }
}
