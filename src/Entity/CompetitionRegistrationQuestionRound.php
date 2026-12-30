<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A round whose people an organiser's own question is about (CompetitionRegistrationQuestion::$onlyChosenRounds)
 */
#[Entity]
#[UniqueConstraint(name: 'competition_registration_question_round_unique', columns: ['question_id', 'round_id'])]
class CompetitionRegistrationQuestionRound
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne(inversedBy: 'rounds')]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRegistrationQuestion $question,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
    ) {
    }
}
