<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\RemoveEventPhotoByModerators;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * docs/features/galleries.md §4.2 - see RemoveEventPhotoByModerators. The record names the Community uploader (their
 * moderation history; nobody for an Official photo) and keeps what was removed: the photo, its event, kind and path.
 * The report stays pending - the admin marks it resolved as for any other report (the AdminRemoveResultPhotoController
 * precedent).
 */
#[AsMessageHandler]
readonly final class RemoveEventPhotoByModeratorsHandler
{
    public function __construct(
        private EventPhotoRepository $eventPhotoRepository,
        private PlayerRepository $playerRepository,
        private ModerationActionRepository $moderationActionRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws EventPhotoNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(RemoveEventPhotoByModerators $message): void
    {
        $admin = $this->playerRepository->get($message->adminId);

        if ($admin->isAdmin === false) {
            throw new AccessDeniedException();
        }

        $photo = $this->eventPhotoRepository->get($message->photoId);
        $path = $photo->path;

        $this->moderationActionRepository->save(new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $photo->communityUploader,
            admin: $admin,
            actionType: ModerationActionType::EventPhotoRemoved,
            performedAt: $this->clock->now(),
            reason: trim(sprintf(
                'Event photo %s (%s) of "%s" %s: %s. %s',
                $photo->id->toString(),
                $photo->kind->value,
                $photo->competition->name,
                $photo->competition->id->toString(),
                $path,
                $message->reason ?? '',
            )),
        ));

        $this->eventPhotoRepository->delete($photo);

        $this->messageBus->dispatch(new DeleteEventPhotoFiles([$path]), [new DispatchAfterCurrentBusStamp()]);
    }
}
