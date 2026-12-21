<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\JoinOnlineTable;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Results\JoinedOnlineTable;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\Lounge\LoungeTableWrites;
use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Join" a table (venue-parts.md §4 "Tables", "As built: F3"), under the lounge's lock:
 *
 * 1. Who gets in (LoungeTableWrites::admit()); the table open by the read rule (`table_gone`).
 * 2. Sitting there already (a seat that counts): stays. Knocking there: the knock stands as it is (no new 60 s).
 * 3. A full table (8 seats that count) is refused (`table_full`) - a knock too: nobody could let them in. A table where
 *    somebody sits whom they blocked or who blocked them (F3: at a table a block counts both ways) is not listed to them
 *    and answers as a closed table (`table_gone`) - never told apart from one.
 * 4. "Knock first": a knock (`knocking`), else a seat (`sitting`). Any other seat or knock of theirs in the lounge goes.
 */
#[AsMessageHandler]
readonly final class JoinOnlineTableHandler
{
    public function __construct(
        private OnlineTableRepository $onlineTableRepository,
        private LoungeTableWrites $writes,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused
     */
    public function __invoke(JoinOnlineTable $message): JoinedOnlineTable
    {
        [$day, $participant] = $this->writes->admit($message->competitionId, $message->scope, $message->roundId, $message->participantId);
        $open = $this->writes->openTable($day, $message->tableId);
        $table = $open['table'];

        foreach ($open['seats'] as $seat) {
            if ($seat->participant !== null && $seat->participant->id->equals($participant->id)) {
                return new JoinedOnlineTable(OnlineTableSeatStatus::Sitting, []);
            }
        }

        foreach ($open['knocks'] as $seat) {
            if ($seat->participant !== null && $seat->participant->id->equals($participant->id)) {
                return new JoinedOnlineTable(OnlineTableSeatStatus::Knocking, []);
            }
        }

        // Somebody sitting or knocking there is blocked either way: the table is not listed to them (LoungeVenue hides it
        // over a seat and over a knock alike), so it answers as a closed one would - nothing tells a block apart from a
        // table that just closed
        if ($this->writes->closedByABlock([...$open['seats'], ...$open['knocks']], $participant)) {
            throw new LoungeRefused('table_gone');
        }

        if (count($open['seats']) >= LoungeTables::MAX_SEATS) {
            throw new LoungeRefused('table_full');
        }

        $now = $this->clock->now();
        $status = $table->knockFirst ? OnlineTableSeatStatus::Knocking : OnlineTableSeatStatus::Sitting;
        $left = $this->writes->leaveOthers($day, $participant, $table, $now);
        $seat = LoungeTableWrites::seatOf($table, $participant, $this->onlineTableRepository);

        if ($seat !== null) {
            $seat->takeAgain($status, $now);
        } else {
            $this->onlineTableRepository->saveSeat(new OnlineTableSeat(
                id: Uuid::uuid7(),
                table: $table,
                status: $status,
                since: $now,
                participant: $participant,
            ));
        }

        if ($status === OnlineTableSeatStatus::Sitting) {
            $table->somebodySat();
        }

        return new JoinedOnlineTable($status, $left);
    }
}
