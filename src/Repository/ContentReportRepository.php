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

    /**
     * Whether a report of anybody about this subject still waits for the moderators (an uploader's delete keeps an
     * event photo as evidence while one does - docs/features/galleries.md §4.2)
     */
    public function hasPendingAbout(ReportedContentType $type, string $subjectId, null|string $exceptReportId = null): bool
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ContentReport::class, 'r')
            ->where('r.subjectType = :type')
            ->andWhere('LOWER(r.subjectId) = :subject')
            ->andWhere('r.status = :pending')
            ->setParameter('type', $type)
            ->setParameter('subject', strtolower($subjectId))
            ->setParameter('pending', ReportStatus::Pending);

        if ($exceptReportId !== null) {
            // The report being resolved right now (its new status is not flushed yet)
            $query->andWhere('r.id <> :except')->setParameter('except', $exceptReportId);
        }

        $count = $query->getQuery()->getSingleScalarResult();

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
