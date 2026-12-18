<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditPlayerVisibility;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class EditPlayerVisibilityHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(EditPlayerVisibility $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        $player->changeProfileVisibility($message->isPrivate);

        // An online event's open pages
        $this->messageBus->dispatch(new SignalOnlinePeopleChanged($player->id->toString()), [new DispatchAfterCurrentBusStamp()]);
    }
}
