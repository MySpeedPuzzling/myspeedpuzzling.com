<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\RegistrationPageIsLinked;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "Kim is no longer in your pair" (docs/features/competitions-management/registration.md "Somebody leaves a pair or team"):
 * a line in the bell for everybody with an account who stays, when somebody gives their own place back. One line however many
 * rounds they shared; no push, no e-mail, and the organisers see it in their sheet. What the organiser changes is theirs to tell.
 *
 * Asked before the entries are deleted, in the transaction of the change (persist only).
 */
readonly final class TeammateLeftNotifications
{
    public function __construct(
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private GetRegistrationRounds $getRegistrationRounds,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Their whole registration goes
     */
    public function leavesTheEvent(CompetitionParticipant $leaver): void
    {
        $this->leaves($leaver, $this->participantRoundRepository->ofParticipant($leaver->id->toString()));
    }

    /**
     * @param list<CompetitionParticipantRound> $entries of theirs that go
     */
    public function leaves(CompetitionParticipant $leaver, array $entries): void
    {
        $entries = array_filter($entries, static fn (CompetitionParticipantRound $entry): bool => $entry->team !== null);
        $competition = $leaver->competition;

        if ($entries === [] || $competition->isPubliclyVisible() === false || RegistrationPageIsLinked::at($competition->asksOwnRegistrationQuestions(), EventIsOnline::of($competition)) === false) {
            return;
        }

        $rounds = $this->getRegistrationRounds->ofCompetition($competition->id->toString());
        /** @var array<string, Player> $readers */
        $readers = [];
        /** @var array<string, array<string, CompetitionRound>> $shared player id => the rounds they shared */
        $shared = [];

        foreach ($entries as $entry) {
            if ($entry->team === null || ($rounds[$entry->round->id->toString()] ?? null)?->isAhead !== true) {
                continue;
            }

            foreach ($this->participantRoundRepository->findByTeam($entry->team) as $member) {
                $reader = $member->participant->player;

                if ($reader === null || $member->participant->isDeleted() || $member->participant->id->equals($leaver->id) || $leaver->player?->id->equals($reader->id) === true) {
                    continue;
                }

                $readers[$reader->id->toString()] = $reader;
                $shared[$reader->id->toString()][$entry->round->id->toString()] = $entry->round;
            }
        }

        foreach ($readers as $readerId => $reader) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $reader,
                type: NotificationType::TeammateLeft,
                notifiedAt: $this->clock->now(),
                actorPlayer: $leaver->player,
                targetCompetitionRound: count($shared[$readerId]) === 1 ? array_first($shared[$readerId]) : null,
                targetCompetitionParticipant: $leaver,
            ));
        }
    }
}
