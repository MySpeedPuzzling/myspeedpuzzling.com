<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A Done that stands, an undo or "Keep puzzling" moved the board: who may be in the lounge changed (venue-parts.md §4
 * "Who gets in": not while still solving). Somebody solving again loses their microphone and hand; either way the
 * day's pages hear `online.venue` (data-free, paced) - a finisher's lounge opens without a reload. Called by the events
 * controller after a commit that moved the board; never fails the events' answer.
 */
final readonly class LoungeSolvingAgain
{
    public function __construct(
        private LoungeAccess $loungeAccess,
        private LoungeSignal $loungeSignal,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private StudioInviteRepository $studioInviteRepository,
        private StageGuestActs $stageGuestActs,
        private MessageBusInterface $messageBus,
        private LoungeRemoval $loungeRemoval,
        private LoggerInterface $logger,
    ) {
    }

    public function check(OnlineAccessContext $access): void
    {
        try {
            $day = $this->loungeAccess->dayOf($access);

            if ($day === null) {
                return;
            }

            if ($this->loungeAccess->isStillSolving($access->participant, $access->round, $access->entry !== null, fresh: true, clock: $access->clock)) {
                $solvers = $this->solversOf($access);

                // Off the stage first (venue-parts.md §3 "As built: E2"): the invitation ends as by a host's Thank you, so
                // the next Done never puts them back by itself, and a lounge camera the stage turned on ends as their own
                // "off" before the line below would forget it
                foreach ($this->studioInviteRepository->openOnStage($day->roundIds()) as $invite) {
                    if (in_array(strtolower($invite->participant->id->toString()), array_map(strtolower(...), $solvers), true)) {
                        $this->stageGuestActs->thank($day, $invite->id->toString(), hostPlayerId: null);
                    }
                }

                // Of a pair or team every member is: one took the Done back for all
                $leftTables = [];

                foreach ($solvers as $participantId) {
                    $this->messageBus->dispatch(new StopSpeaking($access->competition->id->toString(), $day->scope, $participantId));

                    // Off their table too (F3) - and out of its video room: nobody solving is heard or seen there
                    $left = $this->messageBus->dispatch(new LeaveOnlineTable($access->competition->id->toString(), $day->scope, $participantId))
                        ->last(HandledStamp::class)?->getResult();

                    foreach (is_array($left) ? $left : [] as $tableId) {
                        if (is_string($tableId)) {
                            $leftTables[$tableId][] = $participantId;
                        }
                    }
                }

                // Queued: this runs inside the solve's own events POST, which never waits on RealtimeKit - the read rule
                // already leaves somebody solving out of every table's voices and key
                $this->loungeRemoval->fromTables($access->competition->id->toString(), $leftTables, queued: true);

                // Their lounge camera too (F2): solving again, the round's own camera goes on by the round's rules
                $this->messageBus->dispatch(new HideLoungeCamera(
                    $access->competition->id->toString(),
                    $day->scope,
                    $access->participant->id->toString(),
                    byPerson: false,
                ));
            }

            $this->loungeSignal->venueChanged($day);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not close the lounge voice of somebody solving again', ['exception' => $exception]);
        }
    }

    /**
     * @return list<string>
     */
    private function solversOf(OnlineAccessContext $access): array
    {
        if ($access->team === null) {
            return [$access->participant->id->toString()];
        }

        return array_map(
            static fn (CompetitionParticipantRound $entry): string => $entry->participant->id->toString(),
            $this->participantRoundRepository->findByTeam($access->team),
        );
    }
}
