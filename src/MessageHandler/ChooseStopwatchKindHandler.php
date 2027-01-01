<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchInvitations;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChooseStopwatchKindHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchInvitations $stopwatchInvitations,
        private StopwatchNews $stopwatchNews,
    ) {
    }

    /**
     * @throws StopwatchNotFound
     * @throws StopwatchAlreadyStarted
     */
    public function __invoke(ChooseStopwatchKind $message): void
    {
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        // Nobody joins meanwhile, and no Start makes the others' clocks
        $stopwatch = $this->stopwatchRepository->getForPeople($message->stopwatchId->toString());

        if ($stopwatch->isOwnedBy($player) === false) {
            throw new StopwatchNotFound();
        }

        // Tapped twice, also after the start
        if ($stopwatch->kind === $message->kind) {
            return;
        }

        $wasShared = $stopwatch->isShared();
        $stopwatch->isPlayedAs($message->kind);
        $everybody = $this->stopwatchPersonRepository->withThoseGone($stopwatch);
        // Who was only a name until now. Changed there and back again it tells nobody twice
        $this->stopwatchInvitations->send($stopwatch, $everybody);

        if ($wasShared === false) {
            return;
        }

        // Before they are only names: their pages still wait for its start
        $this->stopwatchNews->tell($stopwatch, $everybody, except: $player);

        if ($stopwatch->isShared() === false) {
            foreach ($everybody as $person) {
                $person->isOnlyAName();
            }
        }
    }
}
