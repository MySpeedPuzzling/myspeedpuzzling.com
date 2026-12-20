<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AnswerTableKnock;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\Lounge\LoungeTableWrites;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Somebody at the table answers a knock (venue-parts.md §4 "Tables": "any of them answers"), under the lounge's lock:
 * only a person whose seat there counts (`not_at_table`), only a knock that still counts (`knock_gone`: run out, taken
 * back, answered by somebody else). Yes = they sit (`table_full` when the 8 seats are taken meanwhile - the knock stays
 * for its 60 s), no = the knock is gone (they are told "Not this time" by their page). Answers whether they were let in.
 */
#[AsMessageHandler]
readonly final class AnswerTableKnockHandler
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
    public function __invoke(AnswerTableKnock $message): bool
    {
        [$day, $participant] = $this->writes->admit($message->competitionId, $message->scope, $message->roundId, $message->participantId);
        $open = $this->writes->openTable($day, $message->tableId);
        $sits = false;

        foreach ($open['seats'] as $seat) {
            $sits = $sits || ($seat->participant !== null && $seat->participant->id->equals($participant->id));
        }

        if (!$sits) {
            throw new LoungeRefused('not_at_table');
        }

        $knock = null;

        foreach ($open['knocks'] as $seat) {
            if ($seat->participant !== null && $seat->participant->id->toString() === strtolower($message->knockerId)) {
                $knock = $seat;
            }
        }

        if ($knock === null) {
            throw new LoungeRefused('knock_gone');
        }

        if ($message->letIn === false) {
            $this->onlineTableRepository->deleteSeat($knock);

            return false;
        }

        // Full, or a block either way between the knocker and somebody sitting there, made since the knock (F3: the two
        // never sit together) - the knock stays and runs out as any other
        if (count($open['seats']) >= LoungeTables::MAX_SEATS || ($knock->participant !== null && $this->writes->closedByABlock($open['seats'], $knock->participant))) {
            throw new LoungeRefused('table_full');
        }

        $knock->letIn($this->clock->now());
        $open['table']->somebodySat();

        return true;
    }
}
