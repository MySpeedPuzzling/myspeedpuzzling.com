<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\HideGalleryByModerators;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/galleries.md §4.3 - see HideGalleryByModerators. A gallery already hidden changes nothing (no second
 * record). The record names the owner (the moderation history of the player) and keeps the gallery's words as they were.
 */
#[AsMessageHandler]
readonly final class HideGalleryByModeratorsHandler
{
    public function __construct(
        private GalleryRepository $galleryRepository,
        private PlayerRepository $playerRepository,
        private ModerationActionRepository $moderationActionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(HideGalleryByModerators $message): void
    {
        $gallery = $this->galleryRepository->get($message->galleryId);
        $admin = $this->playerRepository->get($message->adminId);

        if ($gallery->hiddenByModeratorsAt !== null) {
            return;
        }

        $now = $this->clock->now();
        $gallery->hideByModerators($now);

        $this->moderationActionRepository->save(new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $gallery->owner,
            admin: $admin,
            actionType: ModerationActionType::GalleryHidden,
            performedAt: $now,
            reason: trim(sprintf('Gallery %s "%s". %s', $gallery->id->toString(), $gallery->title ?? $gallery->source->value, $message->reason ?? '')),
        ));
    }
}
