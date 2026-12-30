<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PushCatalogueDecisions;
use SpeedPuzzling\Web\Query\GetCatalogueDecisionsToPush;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\CatalogueDecisionToPush;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One push for the suggestions of a player decided one after another (docs/features/mobile-apps/push-notifications.md
 * "Decisions come together"): a single one says what its bell row says, several say how many.
 */
#[AsMessageHandler]
readonly final class PushCatalogueDecisionsHandler
{
    public function __construct(
        private GetPushTargets $getPushTargets,
        private GetCatalogueDecisionsToPush $getCatalogueDecisionsToPush,
        private GetNotifications $getNotifications,
        private PlayerRepository $playerRepository,
        private PushComposer $pushComposer,
        private PushFanOut $pushFanOut,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(PushCatalogueDecisions $message): void
    {
        $deviceIds = $this->getPushTargets->devicesFor($message->playerId, PushCategory::Catalogue);

        if ($deviceIds === [] || $this->getCatalogueDecisionsToPush->isAnyNewerThan($message->playerId, $message->notificationId)) {
            return;
        }

        // Empty = all read meanwhile, or this job came a second time and the first one pushed
        $decisions = $this->getCatalogueDecisionsToPush->forPlayer($message->playerId);
        $last = array_last($decisions);

        if ($last === null) {
            return;
        }

        $locale = $this->playerRepository->get($message->playerId)->locale;

        if (count($decisions) === 1) {
            $notification = $this->getNotifications->oneForPlayer($message->playerId, $last->notificationId);
            $push = $notification !== null ? $this->pushComposer->forNotification($notification, $last->notificationId, $locale) : null;
        } else {
            $push = $this->pushComposer->forCatalogueDecisions(
                count($decisions),
                allApproved: array_all($decisions, static fn (CatalogueDecisionToPush $decision): bool => $decision->type->isCatalogueApproval()),
                locale: $locale,
            );
        }

        if ($push !== null) {
            $this->pushFanOut->send($message->playerId, $deviceIds, $push, $last->type, $last->notificationId);
        }
    }
}
