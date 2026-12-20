<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Message\RemoveFromLoungeTables;
use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Results\LiveVideoRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Takes people out of the video rooms of a lounge day right after a host's "Remove" was committed (venue-parts.md §4
 * "Moderation"), outside the transaction (a slow API never holds a lock): their participants of the event are deleted
 * (RemoveFromLiveVideo - the REST call the ban already uses, it carries nothing of ours). Deleting a participant revokes
 * every token RealtimeKit issued to it at once (Cloudflare's docs, "Delete Participant"), so an old key opens nothing; a
 * ban refuses a new one (LiveVideoKeys).
 * Never fails the host's answer: a failure is logged (warning). A ban's is tried again from the queue
 * (RetryLiveVideoRemoval); who was only taken out may be let in again at once, so the host is told and presses again.
 */
final readonly class LoungeRemoval
{
    public function __construct(
        private LiveVideoSettings $liveVideoSettings,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Out of tables' video rooms (F3), after the commit that took them away: whoever left (a key of theirs would be a
     * silent way back in), a host who left (`h:…`), everybody of a table that closed. Only queued here
     * (RemoveFromLoungeTables on `async`): this runs inside a page's venue read (the lazy tidy) and a write's answer, and
     * a RealtimeKit call per member must never wait there. Never fails the read or the write before.
     *
     * @param array<string, list<string>> $participantsByTable table id => participant ids
     * @param list<string> $closedTables
     * @param array<string, list<string>> $hostsByTable table id => host identities
     */
    public function fromTables(string $competitionId, array $participantsByTable, array $closedTables = [], array $hostsByTable = []): void
    {
        if ($this->liveVideoSettings->isAvailable() === false || ($participantsByTable === [] && $closedTables === [] && $hostsByTable === [])) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RemoveFromLoungeTables($competitionId, $participantsByTable, $closedTables, $hostsByTable));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not queue taking somebody out of a lounge table\'s video room', ['exception' => $exception]);
        }
    }

    /**
     * @param list<string> $participantIds
     *
     * @return bool false: some of them may still be connected
     */
    public function takeOut(LoungeDay $day, array $participantIds): bool
    {
        if ($participantIds === [] || $this->liveVideoSettings->isAvailable() === false) {
            return true;
        }

        try {
            $removal = $this->messageBus
                ->dispatch(new RemoveFromLiveVideo(competitionId: $day->competitionId, participantIds: $participantIds))
                ->last(HandledStamp::class)?->getResult();

            return !$removal instanceof LiveVideoRemoval || $removal->failed === 0;
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not take somebody out of the lounge\'s video rooms', ['exception' => $exception]);

            return false;
        }
    }
}
