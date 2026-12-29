<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineAdvance;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHostActions;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHosts;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunEvidence;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunGoing;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunResult;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceWindow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The host's check of one recording (docs/features/online-competitions/venue-parts.md §7): the box with its code, the
 * pictures of the solve with the clock beside them (advance_check_controller.js - usable while no video is rendered), the
 * finish, the gaps, what needs a look - and the decision. Its posts: AdvanceRunDecisionController. Never cached.
 */
final class AdvanceRunController extends AbstractController
{
    // The pictures' signed addresses: a check of a long solve, not longer
    public const int MEDIA_URL_SECONDS = 3600;

    public function __construct(
        private readonly AdvanceHosts $advanceHosts,
        private readonly AdvanceRunEvidence $advanceRunEvidence,
        private readonly AdvanceRunResult $advanceRunResult,
        private readonly AdvanceRunGoing $advanceRunGoing,
        private readonly OnlineAdvanceRunRepository $runRepository,
        private readonly OnlineAdvanceEventRepository $eventRepository,
        private readonly OnlineMediaStorage $onlineMediaStorage,
        private readonly OnlineTimelapseVideoRepository $videoRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/predem/{runId}',
            'en' => '/en/online-rounds/{roundId}/advance/{runId}',
            'es' => '/es/online-rounds/{roundId}/advance/{runId}',
            'ja' => '/ja/online-rounds/{roundId}/advance/{runId}',
            'fr' => '/fr/online-rounds/{roundId}/advance/{runId}',
            'de' => '/de/online-rounds/{roundId}/advance/{runId}',
        ],
        name: 'online_advance_run',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'runId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId, string $runId): Response
    {
        $onlineRound = $this->advanceHosts->onlineRound($roundId);
        $round = $onlineRound->round;
        $run = $this->runRepository->getOfRound($round->id->toString(), $runId);
        $evidence = $this->advanceRunEvidence->of($run);
        $outcome = $evidence['outcome'];
        $result = $this->advanceRunResult->of($run, $outcome);
        $video = $run->startedAtMs === null ? null : $this->videoRepository->ofRun($run->onlineEntry->id->toString(), $run->startedAtMs);
        $tries = $this->runRepository->ofOnlineEntry($run->onlineEntry->id->toString());
        $clock = RoundClock::fromRound($round, $this->clock->now());
        $isAfterTheRound = AdvanceWindow::of($onlineRound, $this->clock->now())->isAfterTheRound($run->startedAtMs);

        $response = $this->render('online_advance/run.html.twig', [
            'competition' => $round->competition,
            'round' => $round,
            'run' => $run,
            'list' => $this->advanceHosts->listOf($run),
            'name' => $this->advanceHosts->nameOf($run),
            'tries' => array_reverse(array_values(array_filter($tries, static fn (OnlineAdvanceRun $one): bool => $one->startedAtMs !== null))),
            'is_latest' => ($tries[0] ?? null) === $run,
            'started_at' => $run->startedAtMs === null ? null : new DateTimeImmutable('@' . intdiv($run->startedAtMs, 1000)),
            'result' => $result,
            'sent_result' => $this->advanceRunResult->beforeTheCorrection($run),
            'looks' => $evidence['looks'],
            'late' => $outcome->late,
            'arrived' => $evidence['pictures'],
            'gaps' => $evidence['gaps'],
            'consent_withdrawn' => $run->isConsentWithdrawn(),
            'troubles' => $this->troubles($run),
            'box_url' => $evidence['box'] === null ? null : $this->onlineMediaStorage->presignGet($evidence['box'], self::MEDIA_URL_SECONDS),
            'finish_url' => $evidence['finish'] === null ? null : $this->onlineMediaStorage->presignGet($evidence['finish'], self::MEDIA_URL_SECONDS),
            'video_url' => $video?->media === null ? null : $this->onlineMediaStorage->presignGet($video->media, self::MEDIA_URL_SECONDS),
            'pictures' => [
                'startedAtMs' => $run->startedAtMs,
                'endsAtMs' => $run->endsAtMs,
                'finishMs' => $outcome->finish?->momentMs,
                'gaps' => $evidence['gaps'],
                'chunks' => array_map(fn (OnlineEntryMedia $chunk): array => [
                    'url' => $this->onlineMediaStorage->presignGet($chunk, self::MEDIA_URL_SECONDS),
                    'frames' => array_map(static fn (array $frame): array => [$frame['offset'], $frame['length'], $frame['captureMs']], $chunk->manifest ?? []),
                ], $evidence['chunks']),
            ],
            'solving_now' => array_any($tries, $this->advanceRunGoing->isGoing(...)),
            'may_drop' => $isAfterTheRound === false && $this->mayDrop($tries, $run),
            'has_started' => $clock->isWaiting() === false && $isAfterTheRound === false,
            'is_after_the_round' => $isAfterTheRound,
            'has_ended' => $clock->hasEnded(),
            'csrf_token_id' => AdvanceHostActions::CSRF_TOKEN_ID,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    /**
     * The camera or the page was away: when, since the start
     *
     * @return list<array{type: string, atMs: int}>
     */
    private function troubles(OnlineAdvanceRun $run): array
    {
        $troubles = [];

        foreach ($this->eventRepository->ofRun($run->id->toString()) as $event) {
            if (
                $run->startedAtMs !== null
                && $event->clientMs >= $run->startedAtMs
                && in_array($event->type, [OnlineEventType::CameraLost, OnlineEventType::CameraBack, OnlineEventType::PageHidden, OnlineEventType::PageVisible, OnlineEventType::PageReloaded], true)
            ) {
                $troubles[] = ['type' => str_replace('.', '_', $event->type->value), 'atMs' => $event->clientMs - $run->startedAtMs];
            }
        }

        return $troubles;
    }

    /**
     * Offered as the handler would allow it (DropAdvanceRunHandler): no Done in any run of theirs
     *
     * @param list<OnlineAdvanceRun> $tries
     */
    private function mayDrop(array $tries, OnlineAdvanceRun $run): bool
    {
        foreach ($tries as $one) {
            if (
                $one->finishedAtMs !== null
                || $one->status === OnlineAdvanceRunStatus::Accepted
                || OnlineAdvanceOutcome::of($one, $this->eventRepository->ofRun($one->id->toString()))->finish !== null
            ) {
                return false;
            }
        }

        return $run->status !== OnlineAdvanceRunStatus::Dropped;
    }
}
