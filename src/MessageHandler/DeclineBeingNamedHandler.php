<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNameDeclined;
use SpeedPuzzling\Web\Message\DeclineBeingNamed;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationNamedPuzzlerRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamWishRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Their profile leaves every answer of whoever named them at the event; the words stay, the organisers read a plain name. Also when the page
 * they pressed it on is older than that: the round began, the pair is complete, the event is a draft again. Not named by that person (any
 * more): nothing happens, and nobody is told.
 */
#[AsMessageHandler]
readonly final class DeclineBeingNamedHandler
{
    public function __construct(
        private CompetitionRegistrationNamedPuzzlerRepository $namedPuzzlerRepository,
        private CompetitionTeamWishRepository $wishRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeclineBeingNamed $message): void
    {
        $names = $this->namedPuzzlerRepository->ofPlayerNamedOn($message->competitionId, strtolower($message->participantId), $message->playerId);
        $asker = array_first($names)?->answer->participant;
        $player = array_first($names)?->player;

        if ($asker?->player === null || $player === null) {
            return;
        }

        foreach ($names as $name) {
            $name->isNotThem();
        }

        foreach ($this->wishRepository->ofPlayerAskedForBy($message->competitionId, $message->playerId, $asker->player->id->toString()) as $wish) {
            $wish->isNotThem();
        }

        $this->namedPuzzlerRepository->saveDeclined(new CompetitionRegistrationNameDeclined(
            Uuid::uuid7(),
            $asker->competition,
            $asker->player,
            $player,
            $this->clock->now(),
        ));
    }
}
