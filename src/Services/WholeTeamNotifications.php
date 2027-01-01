<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\CompetitionTeamRegistration;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRegistrationRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * What the people of a pair or team that one person registered read in their bell of each other's steps
 * (docs/features/competitions-management/registration.md "One person registers the whole pair or team"). No push and no
 * e-mail, and only while the event is public. Persist only, asked before the places go.
 */
readonly final class WholeTeamNotifications
{
    public function __construct(
        private CompetitionTeamRegistrationRepository $teamRegistrationRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * "Kim isn't playing": the captain has a free place again
     *
     * @param list<CompetitionParticipantRound> $entries
     * @param bool $isAccountGoing the account is being deleted: its name goes before anybody reads this ("Somebody isn't playing")
     */
    public function notPlaying(CompetitionParticipant $person, array $entries, bool $isAccountGoing = false): void
    {
        foreach ($entries as $entry) {
            $captain = $entry->team !== null ? $this->teamRegistrationRepository->ofTeam($entry->team)?->captain : null;

            if ($captain?->player !== null && $captain !== $person && $captain->isDeleted() === false) {
                $this->tell($captain->player, NotificationType::TeammateLeft, $person, $entry, $isAccountGoing);
            }
        }
    }

    public function handedOver(CompetitionTeamRegistration $registration, CompetitionParticipant $from, CompetitionParticipant $to, bool $isAccountGoing = false): void
    {
        $entry = $registration->team !== null ? array_find($this->participantRoundRepository->findByTeam($registration->team), static fn (CompetitionParticipantRound $place): bool => $place->participant === $to) : null;

        if ($entry !== null && $to->player !== null) {
            $this->tell($to->player, NotificationType::WholeTeamHandedOver, $from, $entry, $isAccountGoing);
        }
    }

    /**
     * The captain gives all the places back. Whoever took theirs reads that they have none any more
     */
    public function cancelled(CompetitionTeam $team, CompetitionParticipant $captain): void
    {
        foreach ($this->participantRoundRepository->findByTeam($team) as $entry) {
            $reader = $entry->participant->player;

            if ($reader !== null && $entry->participant !== $captain && $entry->participant->isDeleted() === false) {
                $this->tell($reader, NotificationType::WholeTeamCancelled, $captain, $entry);
            }
        }
    }

    private function tell(Player $reader, NotificationType $type, CompetitionParticipant $who, CompetitionParticipantRound $entry, bool $isAccountGoing = false): void
    {
        if ($entry->round->competition->isPubliclyVisible() === false || $who->player?->id->equals($reader->id) === true) {
            return;
        }

        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $reader,
            type: $type,
            notifiedAt: $this->clock->now(),
            actorPlayer: $isAccountGoing ? null : $who->player,
            targetCompetitionRound: $entry->round,
            targetCompetitionParticipant: $who,
        ));
    }
}
