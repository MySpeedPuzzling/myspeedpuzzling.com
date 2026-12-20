<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UserBlockNotFound;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Message\UnblockUser;
use SpeedPuzzling\Web\Repository\UserBlockRepository;
use SpeedPuzzling\Web\Value\UserBlockSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class UnblockUserHandler
{
    public function __construct(
        private UserBlockRepository $userBlockRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * An unknown block, somebody else's and an admin-imposed one all answer the same: not found
     *
     * @throws UserBlockNotFound
     */
    public function __invoke(UnblockUser $message): void
    {
        $userBlock = $this->userBlockRepository->get($message->blockId);

        // An admin-imposed block is not the blocker's to lift - and they must not learn it exists,
        // so it answers exactly like no block at all
        if ($userBlock->blocker->id->toString() !== $message->blockerId || $userBlock->source !== UserBlockSource::Self) {
            throw new UserBlockNotFound();
        }

        $this->userBlockRepository->remove($userBlock);

        // An online event's open pages
        $this->messageBus->dispatch(new SignalOnlinePeopleChanged($message->blockerId, venueToo: true), [new DispatchAfterCurrentBusStamp()]);
    }
}
