<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\NotificationCounts;

use SpeedPuzzling\Web\Value\BellCount;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The players whose bell count may have changed in the current message (docs/features/notifications.md "Live badge"):
 * filled while the handler writes - NotificationCountListener for every Notification entity persisted, changed or
 * removed, NotificationRepository for its bulk statements - and drained by PublishNotificationCountsMiddleware once the
 * transaction has committed (dropped when it rolled back). One entry per player, however many of their rows changed.
 */
final class NotificationCountChanges implements ResetInterface
{
    /**
     * Player id => the bell when it is known without asking (everything just marked read), null = count it.
     *
     * @var array<string, null|BellCount>
     */
    private array $players = [];

    /**
     * Players whose count goes out from the worker, however few: the followers of a time, written in the request that
     * saved it (the add-result request never waits for a count or the hub)
     *
     * @var array<string, true>
     */
    private array $onWorker = [];

    public function changed(string $playerId): void
    {
        $this->players[strtolower($playerId)] = null;
    }

    public function changedOnWorker(string $playerId): void
    {
        $this->onWorker[strtolower($playerId)] = true;
    }

    /**
     * Every unread notification of the player was just marked read: 0, unless something else of theirs changed in the
     * same transaction (then it is counted)
     */
    public function allRead(string $playerId): void
    {
        $playerId = strtolower($playerId);

        if (array_key_exists($playerId, $this->players) === false) {
            $this->players[$playerId] = BellCount::nothingNew();
        }
    }

    /**
     * @return array<string, null|BellCount>
     */
    public function take(): array
    {
        $players = $this->players;
        $this->players = [];

        return $players;
    }

    /**
     * @return list<string>
     */
    public function takeOnWorker(): array
    {
        $players = array_map('strval', array_keys($this->onWorker));
        $this->onWorker = [];

        return $players;
    }

    public function reset(): void
    {
        $this->players = [];
        $this->onWorker = [];
    }
}
