<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationEscalation;
use SpeedPuzzling\Web\Entity\SuspiciousTimeCase;
use SpeedPuzzling\Web\Entity\SuspiciousTimeNotice;
use SpeedPuzzling\Web\Exceptions\ModerationEscalationNotFound;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeResponse;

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
     * the earlier decision carries over) leaves its earlier escalation behind too, and so does a marked case: an
     * escalation of it counts only for the player's reply (or edit) it was made on, while that one waits for an answer
     * (GetModerationEscalations::sqlReplyWithTheTeam() is the same rule for the pages).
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
            $query
                ->innerJoin(SuspiciousTimeCase::class, 'timeCase', Join::WITH, 'timeCase.id = escalation.subjectId AND timeCase.detectedAt <= escalation.escalatedAt')
                ->andWhere(
                    'timeCase.status <> :marked OR timeCase.playerEditedAt <= escalation.escalatedAt OR EXISTS ('
                    . 'SELECT 1 FROM ' . SuspiciousTimeNotice::class . ' reply WHERE reply.case = timeCase AND reply.markedAt = timeCase.markedAt'
                    . ' AND reply.response = :saysCorrect AND reply.answer IS NULL AND reply.respondedAt <= escalation.escalatedAt)',
                )
                ->setParameter('marked', SuspiciousTimeCaseStatus::Marked)
                ->setParameter('saysCorrect', SuspiciousTimeResponse::SaysCorrect);
        }

        /** @var null|ModerationEscalation $escalation */
        $escalation = $query->getQuery()->getOneOrNullResult();

        return $escalation;
    }
}
