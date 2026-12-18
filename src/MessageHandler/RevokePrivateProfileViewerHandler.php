<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RevokePrivateProfileViewer;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PrivateProfileViewerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class RevokePrivateProfileViewerHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PrivateProfileViewerRepository $privateProfileViewerRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RevokePrivateProfileViewer $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $viewer = $this->playerRepository->get($message->viewerId);

        $privateProfileViewer = $this->privateProfileViewerRepository->findByOwnerAndViewer($owner, $viewer);

        if ($privateProfileViewer === null) {
            return;
        }

        $this->privateProfileViewerRepository->remove($privateProfileViewer);

        // An online event's open pages
        $this->messageBus->dispatch(new SignalOnlinePeopleChanged($owner->id->toString()), [new DispatchAfterCurrentBusStamp()]);
    }
}
