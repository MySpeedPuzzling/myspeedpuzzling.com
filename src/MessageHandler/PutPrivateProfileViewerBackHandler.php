<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PrivateProfileViewer;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutPrivateProfileViewerBack;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PrivateProfileViewerRepository;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Undo on "Who can see my profile" (docs/features/undo.md "People").
 */
#[AsMessageHandler]
readonly final class PutPrivateProfileViewerBackHandler
{
    public function __construct(
        private PrivateProfileViewerRepository $privateProfileViewerRepository,
        private PlayerRepository $playerRepository,
        private PeopleWhoComeBack $peopleWhoComeBack,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutPrivateProfileViewerBack $message): void
    {
        $owner = $this->playerRepository->get($message->ownerId);
        $viewer = $this->playerRepository->get($message->viewerId);

        // Undo tapped twice, or added again somewhere else
        if ($this->privateProfileViewerRepository->findByOwnerAndViewer($owner, $viewer) !== null) {
            return;
        }

        if (
            $owner->id->equals($viewer->id)
            || $this->peopleWhoComeBack->toPrivateProfile($message->ownerId, $message->viewerId) === false
            || $this->privateProfileViewerRepository->countByOwner($owner) >= AllowPrivateProfileViewerHandler::MAX_VIEWERS
        ) {
            throw new CanNotBePutBack();
        }

        $this->privateProfileViewerRepository->save(new PrivateProfileViewer(
            id: Uuid::uuid7(),
            owner: $owner,
            viewer: $viewer,
            addedAt: min($message->addedAt, $this->clock->now()),
        ));

        // An online event's open pages
        $this->messageBus->dispatch(new SignalOnlinePeopleChanged($owner->id->toString()), [new DispatchAfterCurrentBusStamp()]);
    }
}
