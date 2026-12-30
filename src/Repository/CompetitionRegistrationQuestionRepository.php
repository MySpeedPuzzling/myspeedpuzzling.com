<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationQuestion;
use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;

/**
 * The organiser's own questions of a registration. Where nothing is asked nobody comes here
 * (Competition::$registrationHasOwnQuestions).
 */
readonly final class CompetitionRegistrationQuestionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws RegistrationQuestionNotFound also for a question of another event
     */
    public function get(string $competitionId, string $questionId): CompetitionRegistrationQuestion
    {
        return $this->ofCompetition($competitionId)[strtolower($questionId)] ?? throw new RegistrationQuestionNotFound();
    }

    /**
     * With their rounds, in one statement
     *
     * @return array<string, CompetitionRegistrationQuestion> by id, in the organiser's order, those put aside too
     */
    public function ofCompetition(string $competitionId): array
    {
        /** @var list<CompetitionRegistrationQuestion> $questions */
        $questions = $this->entityManager->createQueryBuilder()
            ->select('question', 'asked', 'round')
            ->from(CompetitionRegistrationQuestion::class, 'question')
            ->leftJoin('question.rounds', 'asked')
            ->leftJoin('asked.round', 'round')
            ->where('question.competition = :competitionId')
            ->setParameter('competitionId', $competitionId)
            ->orderBy('question.position')
            ->addOrderBy('question.id')
            ->addOrderBy('round.startsAt')
            ->addOrderBy('round.id')
            ->getQuery()
            ->getResult();

        $byId = [];

        foreach ($questions as $question) {
            $byId[$question->id->toString()] = $question;
        }

        return $byId;
    }

    /**
     * Options somebody chose: they are never deleted, only put aside
     *
     * @return list<string>
     */
    public function chosenOptionIds(CompetitionRegistrationQuestion $question): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT jsonb_array_elements_text(option_ids) FROM competition_registration_answer WHERE question_id = :id',
            ['id' => $question->id->toString()],
        );

        return $ids;
    }

    /**
     * CompetitionParticipant::$ownRegistrationAnswers of many people in one statement, not one each
     *
     * @param list<string> $participantIds
     */
    public function readAnswersOf(array $participantIds): void
    {
        if ($participantIds === []) {
            return;
        }

        $this->entityManager->createQueryBuilder()
            ->select('participant', 'answer', 'namedPuzzler')
            ->from(CompetitionParticipant::class, 'participant')
            ->leftJoin('participant.ownRegistrationAnswers', 'answer')
            ->leftJoin('answer.namedPuzzlers', 'namedPuzzler')
            ->where('participant.id IN (:participantIds)')
            ->setParameter('participantIds', $participantIds)
            ->getQuery()
            ->getResult();
    }

    public function save(CompetitionRegistrationQuestion $question): void
    {
        $this->entityManager->persist($question);
    }

    /** The answers go with it (foreign key) */
    public function delete(CompetitionRegistrationQuestion $question): void
    {
        $this->entityManager->remove($question);
    }
}
