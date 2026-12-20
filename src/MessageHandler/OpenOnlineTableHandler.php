<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineTable;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\OpenOnlineTable;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\Lounge\LoungeTableWrites;
use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Open a table" (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3"), under the lounge's lock:
 *
 * 1. Who gets in (LoungeTableWrites::admit()): `closed`, `taken_out`, `still_solving`.
 * 2. The name: trimmed, 1-40 characters (`empty`, `too_long`) - the opener's text, shown by `textContent` only.
 * 3. Not while the tables are called back for a round (`round_soon`), at most 25 tables somebody sits at
 *    (`too_many_tables`; an empty one waiting its 2 minutes holds none).
 * 4. The same id again is the same table (a double tap) - its opener gets it back, anybody else `taken`.
 * 5. The table is "Table n+1" of the day; the opener sits at it and leaves any other.
 */
#[AsMessageHandler]
readonly final class OpenOnlineTableHandler
{
    public function __construct(
        private OnlineTableRepository $onlineTableRepository,
        private LoungeTableWrites $writes,
        private LoungeTables $loungeTables,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string> the tables the opener left
     * @throws LoungeRefused
     */
    public function __invoke(OpenOnlineTable $message): array
    {
        if (!Uuid::isValid($message->tableId)) {
            throw new LoungeRefused('invalid');
        }

        [$day, $participant] = $this->writes->admit($message->competitionId, $message->scope, $message->roundId, $message->participantId);
        $existing = $this->onlineTableRepository->find($message->tableId);

        if ($existing !== null) {
            if ($existing->openedBy === null || !$existing->openedBy->id->equals($participant->id) || $existing->scope !== strtolower($day->scope)) {
                throw new LoungeRefused('taken');
            }

            return [];
        }

        $name = trim(preg_replace('/\s+/u', ' ', $message->name) ?? '');

        if ($name === '') {
            throw new LoungeRefused('empty');
        }

        if (mb_strlen($name) > OnlineTable::NAME_MAX) {
            throw new LoungeRefused('too_long');
        }

        if (!$this->loungeTables->mayOpenNow($day)) {
            throw new LoungeRefused('round_soon');
        }

        // Only tables somebody sits at count - an empty one waiting its 2 minutes holds none of the 25
        if (LoungeTables::countingTowardsTheCap($this->loungeTables->of($day)) >= LoungeTables::MAX_TABLES) {
            throw new LoungeRefused('too_many_tables');
        }

        $now = $this->clock->now();
        $left = $this->writes->leaveOthers($day, $participant, null, $now);
        $table = new OnlineTable(
            id: Uuid::fromString($message->tableId),
            competition: $participant->competition,
            scope: strtolower($day->scope),
            number: $this->onlineTableRepository->highestNumberOf($day->scope) + 1,
            name: $name,
            knockFirst: $message->knockFirst,
            openedAt: $now,
            openedBy: $participant,
        );
        $this->onlineTableRepository->save($table);
        $this->onlineTableRepository->saveSeat(new OnlineTableSeat(
            id: Uuid::uuid7(),
            table: $table,
            status: OnlineTableSeatStatus::Sitting,
            since: $now,
            participant: $participant,
        ));

        return $left;
    }
}
