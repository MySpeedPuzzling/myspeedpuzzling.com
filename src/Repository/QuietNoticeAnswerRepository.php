<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\QuietNoticeAnswer;
use SpeedPuzzling\Web\Value\QuietNotice;

readonly final class QuietNoticeAnswerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $playerId, QuietNotice $notice): null|QuietNoticeAnswer
    {
        return $this->entityManager->getRepository(QuietNoticeAnswer::class)->findOneBy(['player' => $playerId, 'notice' => $notice]);
    }

    public function answer(Player $player, QuietNotice $notice, bool $isOn, DateTimeImmutable $now): void
    {
        $answer = $this->find($player->id->toString(), $notice);

        if ($answer !== null) {
            $answer->answer($isOn, $now);

            return;
        }

        $this->entityManager->persist(new QuietNoticeAnswer(Uuid::uuid7(), $player, $notice, $isOn, $now));
    }
}
