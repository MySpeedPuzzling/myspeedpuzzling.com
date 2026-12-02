<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Exceptions\ContentReportNotFound;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;

readonly final class ContentReportRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ContentReportNotFound
     */
    public function get(string $reportId): ContentReport
    {
        if (!Uuid::isValid($reportId)) {
            throw new ContentReportNotFound();
        }

        return $this->entityManager->find(ContentReport::class, $reportId) ?? throw new ContentReportNotFound();
    }

    public function save(ContentReport $report): void
    {
        $this->entityManager->persist($report);
    }

    public function hasPendingFrom(string $reporterId, ReportedContentType $type, string $subjectId): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ContentReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.subjectType = :type')
            ->andWhere('r.subjectId = :subject')
            ->andWhere('r.status = :pending')
            ->setParameter('reporter', $reporterId)
            ->setParameter('type', $type)
            ->setParameter('subject', $subjectId)
            ->setParameter('pending', ReportStatus::Pending)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    public function countFromSince(string $reporterId, DateTimeImmutable $since): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ContentReport::class, 'r')
            ->where('r.reporter = :reporter')
            ->andWhere('r.reportedAt >= :since')
            ->setParameter('reporter', $reporterId)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }
}
