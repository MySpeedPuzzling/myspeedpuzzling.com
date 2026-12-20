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
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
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
        $total = $round->singlePuzzlePiecesCount();
        $video = $run->startedAtMs === null ? null : $this->videoRepository->ofRun($run->onlineEntry->id->toString(), $run->startedAtMs);
        $piecesPlaced = $run->reportedPieces === null ? null : OnlineReviewAssessment::piecesPlaced($run->reportedMeasure?->value, $run->reportedPieces, $total);

        $clock = RoundClock::fromRound($round, $this->clock->now());

        $response = $this->render('online_advance/run.html.twig', [
            'competition' => $round->competition,
            'round' => $round,
            'run' => $run,
            'list' => $this->advanceHosts->listOf($run),
            'name' => $this->advanceHosts->nameOf($run),
            'tries' => array_reverse(array_values(array_filter(
                $this->runRepository->ofOnlineEntry($run->onlineEntry->id->toString()),
                static fn (OnlineAdvanceRun $one): bool => $one->startedAtMs !== null,
            ))),
            'is_latest' => $this->runRepository->latestOf($run->onlineEntry->id->toString()) === $run,
            'started_at' => $run->startedAtMs === null ? null : new DateTimeImmutable('@' . intdiv($run->startedAtMs, 1000)),
            'seconds' => $run->acceptedSeconds ?? $run->sentSeconds() ?? ($outcome->finish !== null && $run->startedAtMs !== null ? intdiv($outcome->finish->momentMs - $run->startedAtMs, 1000) : null),
            'pieces_placed' => $run->acceptedPiecesPlaced ?? $piecesPlaced,
            'reported_pieces' => $run->reportedPieces ?? $outcome->pieces,
            'pieces_total' => $total,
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
            'may_drop' => $this->mayDrop($run),
            'has_started' => $clock->isWaiting() === false,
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
     */
    private function mayDrop(OnlineAdvanceRun $run): bool
    {
        foreach ($this->runRepository->ofOnlineEntry($run->onlineEntry->id->toString()) as $one) {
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
