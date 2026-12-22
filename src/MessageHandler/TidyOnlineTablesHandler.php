<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\TidyOnlineTables;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Results\TidiedOnlineTables;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The rows of a lounge's tables brought to the read rule (LoungeTables), under the lounge's lock - only tidying, every
 * page already reads it so:
 * - a table due to close: closed, its seats and visits deleted - everybody in its video room is taken out after the commit;
 * - a seat that no longer counts (solving, from before their round, gone, a knock run out): deleted - that person is taken
 *   out of the table's room;
 * - an open table nobody counts at any more: its 2 minutes start (`emptySince`).
 */
#[AsMessageHandler]
readonly final class TidyOnlineTablesHandler
{
    public function __construct(
        private OnlineTableRepository $onlineTableRepository,
        private LoungeDays $loungeDays,
        private LoungeTables $loungeTables,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(TidyOnlineTables $message): TidiedOnlineTables
    {
        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope);
        // A lounge that closed: every table of it is due (the read rule closes them with the lounge)
        $tables = $this->onlineTableRepository->notClosedOf($message->scope);

        if ($tables === []) {
            return new TidiedOnlineTables([], []);
        }

        $now = $this->clock->now();

        if ($day === null) {
            $worked = ['open' => [], 'due' => $tables];
        } else {
            $worked = $this->loungeTables->worked($day, $tables);
        }

        $closed = [];
        $leaving = [];

        foreach ($worked['due'] as $table) {
            $table->close($now);
            $closed[] = $table->id->toString();

            foreach ($this->onlineTableRepository->seatsOf([$table->id->toString()]) as $seat) {
                $this->onlineTableRepository->deleteSeat($seat);
            }
        }

        foreach ($worked['open'] as $open) {
            foreach ($open['stale'] as $seat) {
                if ($seat->participant !== null && $seat->isSitting()) {
                    $leaving[$open['table']->id->toString()][] = $seat->participant->id->toString();
                }

                $this->onlineTableRepository->deleteSeat($seat);
            }

            if ($open['seats'] === []) {
                $open['table']->becameEmpty($now);
            }
        }

        return new TidiedOnlineTables($closed, $leaving);
    }
}
