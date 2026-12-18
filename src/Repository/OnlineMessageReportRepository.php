<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineMessageReport;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;

readonly final class OnlineMessageReportRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     */
    public function getOfCompetition(string $competitionId, string $reportId): OnlineMessageReport
    {
        $report = $this->entityManager->find(OnlineMessageReport::class, strtolower($reportId));

        if ($report === null || $report->message->competition->id->toString() !== strtolower($competitionId)) {
            throw new OnlineMessageNotFound();
        }

        return $report;
    }

    /**
     * How many reports this person made since the moment - through this row or any other row of the same player
     */
    public function countOfReporterSince(CompetitionParticipant $reporter, DateTimeImmutable $since): int
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(report.id)')
            ->from(OnlineMessageReport::class, 'report')
            ->join('report.reporter', 'reporter')
            ->where('report.reportedAt >= :since')
            ->setParameter('since', $since);

        if ($reporter->player !== null) {
            $query->andWhere('reporter.player = :player')->setParameter('player', $reporter->player->id->toString());
        } else {
            $query->andWhere('reporter.id = :reporter')->setParameter('reporter', $reporter->id->toString());
        }

        $count = $query->getQuery()->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function ofMessageAndReporter(string $messageId, string $reporterId): null|OnlineMessageReport
    {
        return $this->entityManager->getRepository(OnlineMessageReport::class)->findOneBy([
            'message' => strtolower($messageId),
            'reporter' => strtolower($reporterId),
        ]);
    }

    /**
     * The reports of a message nobody answered yet
     *
     * @return list<OnlineMessageReport>
     */
    public function openOfMessage(string $messageId): array
    {
        /** @var list<OnlineMessageReport> $reports */
        $reports = $this->entityManager->createQueryBuilder()
            ->select('report')
            ->from(OnlineMessageReport::class, 'report')
            ->where('report.message = :messageId')
            ->andWhere('report.answer IS NULL')
            ->setParameter('messageId', strtolower($messageId))
            ->getQuery()
            ->getResult();

        return $reports;
    }

    /**
     * Guests' reports no host answered and nobody escalated, reported before the moment (EscalateOnlineMessageReports)
     *
     * @return list<OnlineMessageReport>
     */
    public function unansweredGuestReportsBefore(DateTimeImmutable $before, int $limit): array
    {
        /** @var list<OnlineMessageReport> $reports */
        $reports = $this->entityManager->createQueryBuilder()
            ->select('report')
            ->from(OnlineMessageReport::class, 'report')
            ->join('report.reporter', 'reporter')
            ->where('report.answer IS NULL')
            ->andWhere('report.escalatedAt IS NULL')
            ->andWhere('reporter.player IS NULL')
            ->andWhere('report.reportedAt < :before')
            ->orderBy('report.reportedAt')
            ->setMaxResults($limit)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $reports;
    }

    /**
     * The reports sent through these participants' links - account deletion
     *
     * @param list<string> $participantIds
     * @return list<OnlineMessageReport>
     */
    public function ofReporters(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineMessageReport> $reports */
        $reports = $this->entityManager->createQueryBuilder()
            ->select('report')
            ->from(OnlineMessageReport::class, 'report')
            ->where('report.reporter IN (:participantIds)')
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $reports;
    }

    public function save(OnlineMessageReport $report): void
    {
        $this->entityManager->persist($report);
    }

    public function delete(OnlineMessageReport $report): void
    {
        $this->entityManager->remove($report);
    }
}
