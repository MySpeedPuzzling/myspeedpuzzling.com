<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationEscalation;
use SpeedPuzzling\Web\Entity\SuspiciousTimeCase;
use SpeedPuzzling\Web\Exceptions\ModerationEscalationNotFound;
use SpeedPuzzling\Web\Value\EscalationSubject;

readonly final class ModerationEscalationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ModerationEscalation $escalation): void
    {
        $this->entityManager->persist($escalation);
    }

    /**
     * @throws ModerationEscalationNotFound
     */
    public function get(string $escalationId): ModerationEscalation
    {
        $escalation = Uuid::isValid($escalationId) ? $this->entityManager->find(ModerationEscalation::class, $escalationId) : null;

        if ($escalation === null) {
            throw new ModerationEscalationNotFound();
        }

        return $escalation;
    }

    /**
     * The open escalation of one item - at most one is ever open (EscalateModerationItemHandler, under the item's lock).
     * A time case the scan raised again after it had ended (SuspiciousTimeCase::reopen() - a new detected_at, nothing of
     * the earlier decision carries over) leaves its earlier escalation behind too.
     */
    public function findOpen(EscalationSubject $subject, string $subjectId): null|ModerationEscalation
    {
        if (Uuid::isValid($subjectId) === false) {
            return null;
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('escalation')
            ->from(ModerationEscalation::class, 'escalation')
            ->where('escalation.subject = :subject')
            ->andWhere('escalation.subjectId = :subjectId')
            ->andWhere('escalation.returnedAt IS NULL')
            ->setParameter('subject', $subject->value)
            ->setParameter('subjectId', $subjectId)
            ->orderBy('escalation.escalatedAt', 'DESC')
            ->setMaxResults(1);

        if ($subject === EscalationSubject::TimeCase) {
            $query->innerJoin(SuspiciousTimeCase::class, 'timeCase', Join::WITH, 'timeCase.id = escalation.subjectId AND timeCase.detectedAt <= escalation.escalatedAt');
        }

        /** @var null|ModerationEscalation $escalation */
        $escalation = $query->getQuery()->getOneOrNullResult();

        return $escalation;
    }
}
