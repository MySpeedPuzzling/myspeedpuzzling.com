<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\TidyOnlineTables;
use SpeedPuzzling\Web\Results\TidiedOnlineTables;
use SpeedPuzzling\Web\Value\LoungeDay;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The tables' rows are tidied by whoever reads the venue first after something is due (venue-parts.md §4 "As built: F3")
 * - no cron, no timer: the answer says what is to tidy (LoungeVenue::tableTidyOf(), a fingerprint), the first read that
 * finds a fingerprint nobody handled dispatches TidyOnlineTables (its own transaction, the lounge's lock), takes whoever
 * no longer counts out of the tables' video rooms (LoungeRemoval) and tells the pages (`online.venue`). Remembered like the
 * lapses (LoungeLapsesTold), so 150 pages reading the same answer tidy once. Never fails a read.
 */
final readonly class LoungeTablesTidy
{
    public function __construct(
        private LoungeVenue $loungeVenue,
        private LoungeLapsesTold $told,
        private MessageBusInterface $messageBus,
        private LoungeRemoval $loungeRemoval,
        private LoungeSignal $loungeSignal,
        private LoggerInterface $logger,
    ) {
    }

    public function tidyIfDue(LoungeDay $day): void
    {
        try {
            $fingerprint = $this->loungeVenue->tableTidyOf($day);

            if ($fingerprint === null || $this->told->untold($day->scope, ['tables.' . $fingerprint]) === []) {
                return;
            }

            $this->told->remember($day->scope, ['tables.' . $fingerprint]);
            $this->tidy($day);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not tidy the tables of a lounge', ['exception' => $exception]);
        }
    }

    /**
     * Now, whatever the answer said (a host's page, a test)
     */
    public function tidy(LoungeDay $day): void
    {
        $tidied = $this->messageBus->dispatch(new TidyOnlineTables($day->competitionId, $day->scope))->last(HandledStamp::class)?->getResult();

        if (!$tidied instanceof TidiedOnlineTables || !$tidied->changedSomething()) {
            $this->loungeVenue->forget($day->scope);

            return;
        }

        $this->loungeRemoval->fromTables($day->competitionId, $tidied->leaving, $tidied->closed);
        $this->loungeSignal->venueChanged($day);
    }
}
