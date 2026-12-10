<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;

/**
 * The routing log (docs/features/home-feed/phase-5-puzzle-qa.md "Data"): "player X was asked question Y". One store for
 * everything about an ask - the caps, never twice, fatigue, the feed card, "Not now", the asker's state line. Written
 * by RoutePuzzleQuestionHandler with INSERT … ON CONFLICT DO NOTHING (the entity is for reads and "Not now").
 */
#[Entity]
#[Index(name: 'puzzle_question_ask_player_asked', columns: ['player_id', 'asked_at'])]
class PuzzleQuestionAsk
{
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $dismissedAt = null;

    public function __construct(
        #[Id]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleQaEntry $question,
        #[Id]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $askedAt,
        #[Column(type: Types::SMALLINT)]
        #[Immutable]
        public int $wave,
    ) {
    }

    public function dismiss(DateTimeImmutable $now): void
    {
        $this->dismissedAt ??= $now;
    }
}
