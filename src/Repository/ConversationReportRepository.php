<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Exceptions\ConversationReportNotFound;
use SpeedPuzzling\Web\Value\ReportStatus;

readonly final class ConversationReportRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ConversationReportNotFound
     */
    public function get(string $reportId): ConversationReport
    {
        if (!Uuid::isValid($reportId)) {
            throw new ConversationReportNotFound();
        }

        $report = $this->entityManager->find(ConversationReport::class, $reportId);

        if ($report === null) {
            throw new ConversationReportNotFound();
        }

        return $report;
    }

    public function save(ConversationReport $report): void
    {
        $this->entityManager->persist($report);
    }

    public function hasPendingFromSince(string $reporterId, string $conversationId, DateTimeImmutable $since): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ConversationReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.conversation = :conversation')
            ->andWhere('r.status = :pending')
            ->andWhere('r.reportedAt >= :since')
            ->setParameter('reporter', $reporterId)
            ->setParameter('conversation', $conversationId)
            ->setParameter('pending', ReportStatus::Pending)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * The other reports of the same chat by the same player that still wait
     *
     * @return list<ConversationReport>
     */
    public function otherPendingOfSameReporterAndChat(ConversationReport $report): array
    {
        if ($report->reporter === null) {
            return [];
        }

        /** @var list<ConversationReport> $reports */
        $reports = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(ConversationReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.conversation = :conversation')
            ->andWhere('r.status = :pending')
            ->andWhere('r.id != :id')
            ->setParameter('reporter', $report->reporter->id->toString())
            ->setParameter('conversation', $report->conversation->id->toString())
            ->setParameter('pending', ReportStatus::Pending)
            ->setParameter('id', $report->id->toString())
            ->getQuery()
            ->getResult();

        return $reports;
    }

    public function countFromSince(string $reporterId, DateTimeImmutable $since): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ConversationReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.reportedAt >= :since')
            ->setParameter('reporter', $reporterId)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }
}
