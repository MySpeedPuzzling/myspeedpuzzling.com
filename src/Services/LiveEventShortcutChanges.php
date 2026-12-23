<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\Player;
use Symfony\Contracts\Service\ResetInterface;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md): whose cached events went stale in this flush - the
 * players of every participant row inserted, changed or removed (joining, leaving, a waitlist, the organiser's sheet, an
 * import, a join link, the venue's check-in, a confirmed personal link - one write point for all of them), the player a
 * row was linked to before a change too. ForgetLiveEventShortcutsMiddleware forgets them once the outermost message has
 * committed: forgotten earlier, a page view in between would cache the old answer again for minutes.
 *
 * Collects across flushes until taken; reset between requests (worker mode).
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class LiveEventShortcutChanges implements ResetInterface
{
    /** @var array<string, true> */
    private array $playerIds = [];

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $unitOfWork = $eventArgs->getObjectManager()->getUnitOfWork();

        foreach ([$unitOfWork->getScheduledEntityInsertions(), $unitOfWork->getScheduledEntityUpdates(), $unitOfWork->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if (!$entity instanceof CompetitionParticipant) {
                    continue;
                }

                if ($entity->player !== null) {
                    $this->changed($entity->player->id->toString());
                }

                $playerChange = $unitOfWork->getEntityChangeSet($entity)['player'] ?? null;

                if ($playerChange !== null && $playerChange[0] instanceof Player) {
                    $this->changed($playerChange[0]->id->toString());
                }
            }
        }
    }

    public function changed(string $playerId): void
    {
        $this->playerIds[strtolower($playerId)] = true;
    }

    /**
     * @return list<string>
     */
    public function take(): array
    {
        $playerIds = array_map('strval', array_keys($this->playerIds));
        $this->playerIds = [];

        return $playerIds;
    }

    public function reset(): void
    {
        $this->playerIds = [];
    }
}
