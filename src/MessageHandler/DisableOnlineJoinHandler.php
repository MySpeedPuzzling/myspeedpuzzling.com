<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\DisableOnlineJoin;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The join link switched off (docs/features/online-competitions/join-link.md §3.4): the token goes, the shared link is
 * dead at once. Idempotent.
 */
#[AsMessageHandler]
readonly final class DisableOnlineJoinHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function __invoke(DisableOnlineJoin $message): void
    {
        $this->competitionRepository->get($message->competitionId)->removeOnlineJoinToken();
    }
}
