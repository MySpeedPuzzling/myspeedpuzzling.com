<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationPresence;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordModerationPresence;
use SpeedPuzzling\Web\Repository\ModerationPresenceRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordModerationPresenceHandler
{
    // Rows of pages left without saying so are deleted by their reviewer's next heartbeat - no cron needed
    public const string STALE_AFTER = '-1 day';

    public function __construct(
        private ModerationPresenceRepository $moderationPresenceRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RecordModerationPresence $message): void
    {
        $now = $this->clock->now();
        $presence = $this->moderationPresenceRepository->findOf($message->playerId, $message->subject, $message->subjectId);

        if ($presence !== null) {
            $presence->seen($now);
        } else {
            $this->moderationPresenceRepository->save(new ModerationPresence(
                id: Uuid::uuid7(),
                subject: $message->subject,
                subjectId: Uuid::fromString($message->subjectId),
                player: $this->playerRepository->get($message->playerId),
                lastSeenAt: $now,
            ));
        }

        foreach ($this->moderationPresenceRepository->staleOf($message->playerId, $now->modify(self::STALE_AFTER)) as $stale) {
            $this->moderationPresenceRepository->delete($stale);
        }
    }
}
