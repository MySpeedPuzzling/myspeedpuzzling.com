<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationLook;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\LookAtChangedRegistrationAnswers;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationLookRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class LookAtChangedRegistrationAnswersHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionRegistrationLookRepository $lookRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(LookAtChangedRegistrationAnswers $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->registrationHasOwnQuestions === false && $this->roundRepository->registeringWholeTeams($competition) === []) {
            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();
        $look = $this->lookRepository->findOf($competition, $player);

        if ($look !== null) {
            $look->again($now);

            return;
        }

        $this->lookRepository->save(new CompetitionRegistrationLook(Uuid::uuid7(), $competition, $player, $now));
    }
}
