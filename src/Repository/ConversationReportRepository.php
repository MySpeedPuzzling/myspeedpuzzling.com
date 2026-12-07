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

    public function hasPendingFrom(string $reporterId, string $conversationId): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ConversationReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.conversation = :conversation')
            ->andWhere('r.status = :pending')
            ->setParameter('reporter', $reporterId)
            ->setParameter('conversation', $conversationId)
            ->setParameter('pending', ReportStatus::Pending)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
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
