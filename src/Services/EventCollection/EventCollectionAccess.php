<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventCollection;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotOpen;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetEventCollection;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who may see an event's collection, add to it and manage it - asked by every page, write and query that touches one
 * (docs/features/collections/event-collections.md "Rules"). The rule itself is EventCollectionView::canSee() / canAdd();
 * this hands out only views their viewer may have, and always names the viewer by id: a handler has no session.
 *
 * It also remembers that a page showed a collection only some people may see: such a response must never reach a shared
 * cache (EventCollectionCacheSubscriber).
 */
final class EventCollectionAccess implements ResetInterface
{
    private bool $shownLimited = false;

    /** @var array<string, null|EventCollectionView> one statement per collection and viewer in a request */
    private array $views = [];

    public function __construct(
        private readonly GetEventCollection $getEventCollection,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @throws EventCollectionNotFound turned off, not for this viewer and not there at all are the same answer
     */
    public function get(string $collectionId, null|string $viewerId): EventCollectionView
    {
        return $this->seenBy($this->once('id', $collectionId, $viewerId)) ?? throw new EventCollectionNotFound();
    }

    /**
     * @throws EventCollectionNotFound
     * @throws EventCollectionNotOpen
     */
    public function getForAdding(string $collectionId, string $playerId): EventCollectionView
    {
        $collection = $this->get($collectionId, $playerId);

        return $collection->canAdd() ? $collection : throw new EventCollectionNotOpen();
    }

    /**
     * The one an event's page shows this viewer - its own, else its series'. Null: nothing for them, the page says nothing.
     */
    public function onEvent(string $competitionId, null|string $viewerId): null|EventCollectionView
    {
        return $this->seenBy($this->once('event', $competitionId, $viewerId));
    }

    public function onSeries(string $seriesId, null|string $viewerId): null|EventCollectionView
    {
        return $this->seenBy($this->once('series', $seriesId, $viewerId));
    }

    /**
     * Where "Add to event…" can put the player's puzzles, the nearest event first
     *
     * @return list<EventCollectionView>
     */
    public function addableBy(string $playerId, null|string $alsoId = null): array
    {
        return array_values(array_filter(
            $this->getEventCollection->around($playerId, $alsoId),
            static fn (EventCollectionView $collection): bool => $collection->canAdd(),
        ));
    }

    /**
     * The event's team (CompetitionEditVoter's rule, and its series twin) or an admin - for anybody else the collection's
     * settings do not exist
     *
     * @throws EventCollectionNotFound
     */
    public function assertManages(Player $player, EventCollectionHome $home): void
    {
        // Asked right before its settings, people or entries change: what was read until now must not answer afterwards
        $this->views = [];

        if ($player->isAdmin) {
            return;
        }

        $permissions = $this->getCompetitionPermissions->forPlayer($player->id->toString());
        $manages = $home->seriesId !== null
            ? $permissions->canEditSeries($home->seriesId)
            : $permissions->canEditCompetition((string) $home->competitionId);

        if ($manages === false) {
            throw new EventCollectionNotFound();
        }
    }

    public function hasShownLimitedCollection(): bool
    {
        return $this->shownLimited;
    }

    public function reset(): void
    {
        $this->shownLimited = false;
        $this->views = [];
    }

    /**
     * @param 'event'|'id'|'series' $by
     */
    private function once(string $by, string $id, null|string $viewerId): null|EventCollectionView
    {
        $key = strtolower("{$by} {$id} {$viewerId}");

        if (array_key_exists($key, $this->views) === false) {
            $this->views[$key] = match ($by) {
                'id' => $this->getEventCollection->byId($id, $viewerId),
                'event' => $this->getEventCollection->shownOnEvent($id, $viewerId),
                'series' => $this->getEventCollection->shownOnSeries($id, $viewerId),
            };
        }

        return $this->views[$key];
    }

    private function seenBy(null|EventCollectionView $collection): null|EventCollectionView
    {
        if ($collection === null || $collection->canSee() === false) {
            return null;
        }

        $this->shownLimited = $this->shownLimited || $collection->isLimited();

        return $collection;
    }
}
