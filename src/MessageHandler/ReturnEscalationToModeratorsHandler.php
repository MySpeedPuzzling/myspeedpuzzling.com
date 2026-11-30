<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ModerationEscalationNotFound;
use SpeedPuzzling\Web\Exceptions\ModerationItemNotEscalatable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReturnEscalationToModerators;
use SpeedPuzzling\Web\Repository\ModerationEscalationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReturnEscalationToModeratorsHandler
{
    public function __construct(
        private ModerationEscalationRepository $moderationEscalationRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ModerationEscalationNotFound
     * @throws ModerationItemNotEscalatable
     * @throws PlayerNotFound
     */
    public function __invoke(ReturnEscalationToModerators $message): void
    {
        $admin = $this->playerRepository->get($message->adminId);

        if ($admin->isAdmin === false) {
            throw new AccessDeniedHttpException('Only an admin hands an item back to the moderators.');
        }

        $escalation = $this->moderationEscalationRepository->get($message->escalationId);

        if ($escalation->isOpen() === false) {
            throw new ModerationItemNotEscalatable('It was handed back already.');
        }

        $escalation->returnToModerators($admin, trim($message->note), $this->clock->now());
    }
}
