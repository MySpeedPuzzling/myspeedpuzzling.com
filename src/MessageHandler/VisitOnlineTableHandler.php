<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\VisitOnlineTable;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Services\Lounge\LoungeTableWrites;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host visits a table or leaves it (venue-parts.md §4 "Moderation" 7), under the lounge's lock. A visit is a row
 * (`visiting`) - written and committed before the host gets the table's key (OnlineTableVisitController), so the table
 * says "A moderator is here" first. Only an open table (`table_gone`). A visit again is the same row; leaving deletes it.
 * Both logged. Answers whether something changed.
 */
#[AsMessageHandler]
readonly final class VisitOnlineTableHandler
{
    public function __construct(
        private OnlineTableRepository $onlineTableRepository,
        private PlayerRepository $playerRepository,
        private LoungeDays $loungeDays,
        private LoungeTableWrites $writes,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LoungeRefused
     */
    public function __invoke(VisitOnlineTable $message): bool
    {
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        $host = $this->playerRepository->get($message->hostPlayerId);

        if ($message->visit === false) {
            $table = $this->onlineTableRepository->getOfScope($day->scope, $message->tableId);

            foreach ($this->onlineTableRepository->seatsOf([$table->id->toString()]) as $seat) {
                if ($seat->isVisiting() && $seat->host !== null && $seat->host->id->equals($host->id)) {
                    $this->onlineTableRepository->deleteSeat($seat);
                    $this->loungeLog->record($table->competition, $day->scope, OnlineModerationActionType::LeaveTable, $message->hostPlayerId);

                    return true;
                }
            }

            return false;
        }

        $open = $this->writes->openTable($day, $message->tableId);

        foreach ($open['visits'] as $seat) {
            if ($seat->host !== null && $seat->host->id->equals($host->id)) {
                return false;
            }
        }

        $this->onlineTableRepository->saveSeat(new OnlineTableSeat(
            id: Uuid::uuid7(),
            table: $open['table'],
            status: OnlineTableSeatStatus::Visiting,
            since: $this->clock->now(),
            host: $host,
        ));
        $this->loungeLog->record($open['table']->competition, $day->scope, OnlineModerationActionType::VisitTable, $message->hostPlayerId);

        return true;
    }
}
