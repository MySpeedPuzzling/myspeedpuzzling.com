<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Entity\OnlineTimelapseVideo;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Query\GetAdvanceMediaPastRetention;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Results\PrunedOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Online competition evidence past its retention (docs/features/online-competitions/README.md §8, §13.6, venue.md §7):
 * time-lapse pictures (`timelapse_chunk`) after TIMELAPSE_RETENTION_DAYS (7), the time-lapse video made of them
 * (`timelapse_video`) after TIMELAPSE_VIDEO_RETENTION_DAYS (30 - its OnlineTimelapseVideo row goes with it, ON DELETE
 * CASCADE; a video row that never got its video - failed, or stuck - goes after as long, on the first page), periodic photos after `olderThanDays` (the cron passes 30), everything else - start, finish
 * and end photos, bursts, the empty mat - after EVIDENCE_RETENTION_DAYS (12 months: disputes, records), counted from
 * when the row was made. A kind added later needs its own rule here in the change that adds it (else 12 months).
 * Also on the first page: a time-lapse video stuck in `rendering` (OnlineTimelapseVideo::isStuck() - its worker died and
 * no redelivery took it again) is asked for once more while attempts are left (RenderOnlineTimelapse - the claim counts
 * it), else it fails as `stuck`: no video says "being made" for ever (venue.md §5).
 *
 * Never wedges:
 * - one page per message, oldest first by (created_at, id), at most PAGE_SIZE storage requests inside its transaction;
 *   the answer says where the next page starts - past every row of this one, deleted or not;
 * - each object on its own: a delete that fails keeps its row (a warning; the next run tries again), the rows of the
 *   deleted ones go; a store failing MAX_FAILURES_IN_A_ROW times in a row is down - the page stops (`storeFailing`)
 *   and the command with it;
 * - a row of a store that is not configured (the second store, the own bucket) is left alone, with a warning.
 */
#[AsMessageHandler]
readonly final class PruneOnlineMediaHandler
{
    public const int EVIDENCE_RETENTION_DAYS = 365;
    public const int TIMELAPSE_RETENTION_DAYS = 7;
    public const int TIMELAPSE_VIDEO_RETENTION_DAYS = 30;
    public const int PAGE_SIZE = 50;
    public const int MAX_FAILURES_IN_A_ROW = 3;
    // Stuck time-lapse videos looked at per run - a day's are far fewer
    public const int STUCK_VIDEOS_PER_RUN = 100;
    public const int REQUESTS_PER_RUN = 1_000;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private OnlineMediaStorage $onlineMediaStorage,
        private OnlineMediaStores $onlineMediaStores,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private OnlineTimelapseVideoRepository $onlineTimelapseVideoRepository,
        private MessageBusInterface $messageBus,
        private GetAdvanceMediaPastRetention $getAdvanceMediaPastRetention,
        private OnlineAdvanceRequestRepository $onlineAdvanceRequestRepository,
    ) {
    }

    public function __invoke(PruneOnlineMedia $message): PrunedOnlineMedia
    {
        $now = $this->clock->now();
        $periodicBefore = $now->modify(sprintf('-%d days', max(1, $message->olderThanDays)));
        $evidenceBefore = $now->modify(sprintf('-%d days', max(self::EVIDENCE_RETENTION_DAYS, $message->olderThanDays)));
        $timelapseBefore = $now->modify(sprintf('-%d days', self::TIMELAPSE_RETENTION_DAYS));
        $videoBefore = $now->modify(sprintf('-%d days', self::TIMELAPSE_VIDEO_RETENTION_DAYS));

        if ($message->afterId === null) {
            // The names typed at a private address for solving in advance (venue-parts.md §7)
            foreach ($this->onlineAdvanceRequestRepository->createdBefore($evidenceBefore, self::REQUESTS_PER_RUN) as $request) {
                $this->onlineAdvanceRequestRepository->delete($request);
            }

            // Video rows that never got their video (failed, stuck): nothing in a store, nothing to keep - the prune
            // exception to "no bulk SQL" like the page's delete below
            $connection = $this->entityManager->getConnection();

            // The cron on the new image before the web container migrated (one deploy): no table, no video rows yet
            $tableExists = $connection->fetchOne("SELECT (to_regclass('online_timelapse_video') IS NOT NULL)::int");

            if (is_numeric($tableExists) && (int) $tableExists === 1) {
                $connection->executeStatement(
                    'DELETE FROM online_timelapse_video WHERE media_id IS NULL AND claimed_at < :before',
                    ['before' => $videoBefore->format('Y-m-d H:i:s')],
                );

                $this->takeStuckVideosAgain($now);
            }
        }

        // The pictures of solves recorded in advance count their days from the round's end (venue-parts.md §7)
        $advanceIds = $this->getAdvanceMediaPastRetention->page(
            ['timelapse' => $timelapseBefore, 'video' => $videoBefore, 'evidence' => $evidenceBefore],
            $message->afterCreatedAt,
            $message->afterId,
            self::PAGE_SIZE,
        );

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('media')
            ->from(OnlineEntryMedia::class, 'media')
            ->where(
                'media.id IN (:advanceIds) OR (media.advanceRun IS NULL AND ('
                . '(media.kind = :timelapse AND media.createdAt < :timelapseBefore)'
                . ' OR (media.kind = :video AND media.createdAt < :videoBefore)'
                . ' OR (media.kind = :periodic AND media.createdAt < :periodicBefore)'
                . ' OR (media.kind NOT IN (:periodic, :timelapse, :video) AND media.createdAt < :evidenceBefore)'
                . '))',
            )
            ->setParameter('advanceIds', $advanceIds === [] ? [Uuid::NIL] : $advanceIds, ArrayParameterType::STRING)
            ->setParameter('periodic', OnlineMediaKind::Periodic)
            ->setParameter('timelapse', OnlineMediaKind::TimelapseChunk)
            ->setParameter('video', OnlineMediaKind::TimelapseVideo)
            ->setParameter('videoBefore', $videoBefore)
            ->setParameter('timelapseBefore', $timelapseBefore)
            ->setParameter('periodicBefore', $periodicBefore)
            ->setParameter('evidenceBefore', $evidenceBefore)
            ->orderBy('media.createdAt', 'ASC')
            ->addOrderBy('media.id', 'ASC')
            ->setMaxResults(self::PAGE_SIZE);

        if ($message->afterCreatedAt !== null && $message->afterId !== null) {
            $queryBuilder
                ->andWhere('media.createdAt > :afterCreatedAt OR (media.createdAt = :afterCreatedAt AND media.id > :afterId)')
                ->setParameter('afterCreatedAt', $message->afterCreatedAt)
                ->setParameter('afterId', $message->afterId, UuidType::NAME);
        }

        /** @var list<OnlineEntryMedia> $page */
        $page = $queryBuilder->getQuery()->getResult();

        $deleted = [];
        $periodic = 0;
        $evidence = 0;
        $timelapse = 0;
        $videos = 0;
        $failed = 0;
        $failuresInARow = 0;
        $storeFailing = false;
        $skippedIds = [];
        /** @var array<string, int> $skippedByStore */
        $skippedByStore = [];

        foreach ($page as $media) {
            if ($this->onlineMediaStores->isConfigured($media->store) === false) {
                $skippedIds[] = $media->id->toString();
                $skippedByStore[$media->store->value] = ($skippedByStore[$media->store->value] ?? 0) + 1;

                continue;
            }

            try {
                $this->onlineMediaStorage->delete($media);
            } catch (\Throwable $e) {
                $failed++;
                $failuresInARow++;
                $this->logger->warning('Pruning an online evidence object failed - its row stays for the next run', [
                    'media_id' => $media->id->toString(),
                    'store' => $media->store->value,
                    'exception' => $e,
                ]);

                if ($failuresInARow >= self::MAX_FAILURES_IN_A_ROW) {
                    $storeFailing = true;

                    break;
                }

                continue;
            }

            $failuresInARow = 0;
            $deleted[] = $media;

            match ($media->kind) {
                OnlineMediaKind::Periodic => $periodic++,
                OnlineMediaKind::TimelapseChunk => $timelapse++,
                OnlineMediaKind::TimelapseVideo => $videos++,
                default => $evidence++,
            };
        }

        if ($skippedIds !== []) {
            // An error, not a warning (Sentry): the rows stay, but their objects outlive their retention until the store's
            // configuration is back (venue.md §6 - the own bucket's must stay while rows of it exist)
            $this->logger->error('Online evidence in a store that is not configured (second store, own bucket) - left alone, past its retention', [
                'count' => count($skippedIds),
                'by_store' => $skippedByStore,
                'media_ids' => $skippedIds,
            ]);
        }

        if ($deleted !== []) {
            // The prune exception to "no bulk SQL" (CLAUDE.md, State-Changing Operations Pattern): a cron deleting a
            // page of rows that nothing else reads any more - one statement instead of a DELETE per row
            $this->entityManager->getConnection()->executeStatement(
                'DELETE FROM online_entry_media WHERE id IN (:ids)',
                ['ids' => array_map(static fn (OnlineEntryMedia $item): string => $item->id->toString(), $deleted)],
                ['ids' => ArrayParameterType::STRING],
            );

            // Deleted behind the unit of work's back - never written again
            foreach ($deleted as $item) {
                $this->entityManager->detach($item);
            }
        }

        $last = $page === [] ? null : $page[count($page) - 1];
        $full = count($page) === self::PAGE_SIZE;

        return new PrunedOnlineMedia(
            periodic: $periodic,
            evidence: $evidence,
            failed: $failed,
            skipped: count($skippedIds),
            nextAfterCreatedAt: $full ? $last->createdAt : null,
            nextAfterId: $full ? $last->id->toString() : null,
            storeFailing: $storeFailing,
            timelapse: $timelapse,
            timelapseVideos: $videos,
        );
    }

    private function takeStuckVideosAgain(\DateTimeImmutable $now): void
    {
        $stuck = $this->onlineTimelapseVideoRepository->stuck(
            $now->modify(sprintf('-%d seconds', OnlineTimelapseVideo::STALE_AFTER_SECONDS)),
            self::STUCK_VIDEOS_PER_RUN,
        );

        foreach ($stuck as $video) {
            if ($video->mayBeTakenAgain($now)) {
                // The `timelapse` transport is Doctrine on this connection: the message is sent with this transaction
                $this->messageBus->dispatch(new RenderOnlineTimelapse($video->onlineEntry->id->toString(), $video->runStartedAtMs));

                continue;
            }

            $video->markFailed('stuck', $now);
        }
    }
}
