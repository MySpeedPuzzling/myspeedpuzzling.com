<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\RegenerateOnlineJoinLink;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A new join link in place of the old (docs/features/online-competitions/join-link.md §3.4) - the old one is dead at
 * once; whoever joined through it keeps their personal link. Nothing while the join link is off.
 */
#[AsMessageHandler]
readonly final class RegenerateOnlineJoinLinkHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function __invoke(RegenerateOnlineJoinLink $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);

        if ($competition->onlineJoinToken === null) {
            return;
        }

        $competition->assignOnlineJoinToken(OnlineToken::generate(), $this->clock->now());
    }
}
