<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use SpeedPuzzling\Web\Entity\Stopwatch;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationNamedPuzzler;
use SpeedPuzzling\Web\Entity\CompetitionTeamPlace;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\PartnerListing;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\PuzzlingTeam;
use SpeedPuzzling\Web\Services\NotificationCounts\NotificationCountChanges;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\StopwatchStatus;

readonly final class NotificationRepository
{
    private const int INSERT_CHUNK_SIZE = 1000;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        // The live bell: these statements pass no entity, so they note their readers themselves
        private NotificationCountChanges $notificationCountChanges,
    ) {
    }

    public function find(string $notificationId): null|Notification
    {
        return $this->entityManager->find(Notification::class, $notificationId);
    }

    /**
     * "Your round starts soon", the last one if the round was put off
     */
    public function findRoundReminder(string $playerId, string $roundId): null|Notification
    {
        return $this->entityManager->getRepository(Notification::class)->findOneBy(
            ['player' => $playerId, 'targetCompetitionRound' => $roundId, 'type' => NotificationType::RoundStartsSoon],
            ['notifiedAt' => 'DESC'],
        );
    }

    public function save(Notification $notification): void
    {
        $this->entityManager->persist($notification);
    }

    public function remove(Notification $notification): void
    {
        $this->entityManager->remove($notification);
    }

    /**
     * The newest of a kind that has one line at a time
     */
    public function lastOf(string $playerId, NotificationType $type): null|Notification
    {
        return $this->entityManager->getRepository(Notification::class)->findOneBy(['player' => $playerId, 'type' => $type], ['notifiedAt' => 'DESC']);
    }

    /**
     * "Kim named you as a teammate" at this event, not read yet, whose name went meanwhile - Kim changed the answer or left the event, or
     * the reader said "This is not me" (registration.md "Named as a teammate")
     *
     * @return list<Notification>
     */
    public function unreadOfTeammatesNamedNoMore(string $competitionId): array
    {
        /** @var list<Notification> */
        return $this->entityManager->createQueryBuilder()
            ->select('n')
            ->from(Notification::class, 'n')
            ->innerJoin('n.targetCompetitionParticipant', 'asker')
            ->where('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('asker.competition = :competition')
            ->andWhere(sprintf(
                'NOT EXISTS (SELECT 1 FROM %s person JOIN person.answer answer JOIN answer.participant theirs WHERE person.player = n.player AND theirs.player = n.actorPlayer AND theirs.competition = asker.competition AND theirs.deletedAt IS NULL)',
                CompetitionRegistrationNamedPuzzler::class,
            ))
            // "Ann registered you for their team": as long as the place waits for them
            ->andWhere(sprintf(
                'NOT EXISTS (SELECT 1 FROM %s place JOIN place.registration registration JOIN place.participant written WHERE place.askedPlayer = n.player AND registration.round = n.targetCompetitionRound AND written.player IS NULL AND written.deletedAt IS NULL)',
                CompetitionTeamPlace::class,
            ))
            ->setParameter('type', NotificationType::NamedAsTeammate)
            ->setParameter('competition', $competitionId)
            ->getQuery()
            ->getResult();
    }

    /**
     * The same rows persist() of one Notification per player would write (other targets and
     * read_at stay NULL), as one multi-row INSERT instead of one INSERT per player: a solving
     * time fans out to every follower of every puzzler - hundreds for the most followed players.
     *
     * Runs immediately in the current transaction, like the flush of the persisted entities would.
     *
     * @param array<string> $playerIds
     * @return array<string, string> player id => the id of their row
     */
    public function addForSolvingTime(
        array $playerIds,
        NotificationType $type,
        UuidInterface $solvingTimeId,
        DateTimeImmutable $notifiedAt,
    ): array {
        $ids = [];

        foreach (array_chunk($playerIds, self::INSERT_CHUNK_SIZE) as $chunk) {
            $rows = [];
            $params = [];
            $types = [];

            foreach ($chunk as $playerId) {
                $rows[] = '(?, ?, ?, ?, ?)';

                $params[] = $ids[$playerId] = Uuid::uuid7()->toString();
                $params[] = $playerId;
                $params[] = $type->value;
                $params[] = $notifiedAt;
                $params[] = $solvingTimeId->toString();

                $types[] = ParameterType::STRING;
                $types[] = ParameterType::STRING;
                $types[] = ParameterType::STRING;
                $types[] = Types::DATETIME_IMMUTABLE;
                $types[] = ParameterType::STRING;
            }

            $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id) VALUES ' . implode(', ', $rows),
                $params,
                $types,
            );
        }

        // Written in the add-result request (NotifyWhenPuzzleSolved): their counts always go out from the worker
        foreach ($playerIds as $playerId) {
            $this->notificationCountChanges->changedOnWorker($playerId);
        }

        return $ids;
    }

    public function hasUnreadGroupEditNotification(Player $player, PuzzleSolvingTime $solvingTime, Player $editedBy): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.targetSolvingTime = :solvingTime')
            ->andWhere('n.actorPlayer = :editedBy')
            ->andWhere('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('player', $player->id)
            ->setParameter('solvingTime', $solvingTime->id)
            ->setParameter('editedBy', $editedBy->id)
            ->setParameter('type', NotificationType::GroupSolvingTimeEdited)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Told already that this listing named them (PartnerTeamedUp / PartnerGroupMember) - read or not, a person is told once
     */
    public function hasPartnerListingNotification(Player $player, PartnerListing $listing, NotificationType $type): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.targetPartnerListing = :listing')
            ->andWhere('n.type = :type')
            ->setParameter('player', $player->id)
            ->setParameter('listing', $listing->id)
            ->setParameter('type', $type)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * The organiser has an unread "people are waiting for you to confirm" of this event already (participant-linking.md
     * D16): one while unread per organiser and event, however many people ask. custom_notification_unread finds the
     * organiser's unread ones, the request names the event.
     */
    public function hasUnreadParticipantLinkRequested(string $playerId, string $competitionId): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->innerJoin('n.targetParticipantLinkRequest', 'r')
            ->where('n.player = :player')
            ->andWhere('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('r.competition = :competition')
            ->setParameter('player', $playerId)
            ->setParameter('type', NotificationType::ParticipantLinkRequested)
            ->setParameter('competition', $competitionId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * The organiser has an unread line of this type about the round already (AdvanceRecordingSent, AdvanceSolveAsked) - one
     * line per round
     */
    public function hasUnreadOfRound(string $playerId, string $roundId, NotificationType $type): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.targetCompetitionRound = :round')
            ->setParameter('player', $playerId)
            ->setParameter('type', $type)
            ->setParameter('round', $roundId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Of a type that names a participant: custom_notification_fk_target_competition_participant_id finds the few of them
     *
     * @return list<Notification>
     */
    public function unreadOfParticipantsOlderThan(NotificationType $type, DateTimeImmutable $before): array
    {
        /** @var list<Notification> $unread */
        $unread = $this->entityManager->createQueryBuilder()
            ->select('notification')
            ->from(Notification::class, 'notification')
            ->where('notification.type = :type')
            ->andWhere('notification.targetCompetitionParticipant IS NOT NULL')
            ->andWhere('notification.readAt IS NULL')
            ->andWhere('notification.notifiedAt < :before')
            ->setParameter('type', $type)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $unread;
    }

    /**
     * "Something changed" at an event with nothing left ahead of $before
     *
     * @return list<Notification>
     */
    public function unreadEventChangesOfEventsOver(DateTimeImmutable $before): array
    {
        /** @var list<Notification> $unread */
        $unread = $this->entityManager->createQueryBuilder()
            ->select('notification')
            ->from(Notification::class, 'notification')
            ->innerJoin('notification.targetCompetitionParticipant', 'participant')
            ->innerJoin('participant.competition', 'competition')
            ->where('notification.type = :type')
            ->andWhere('notification.readAt IS NULL')
            ->andWhere('competition.dateFrom IS NULL OR competition.dateFrom < :before')
            ->andWhere('competition.dateTo IS NULL OR competition.dateTo < :before')
            ->andWhere('NOT EXISTS (SELECT round.id FROM ' . CompetitionRound::class . ' round WHERE round.competition = competition AND round.startsAt > :before)')
            ->setParameter('type', NotificationType::EventChanged)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $unread;
    }

    /**
     * "Your stopwatch passed 12 hours" of one that does not run any more
     *
     * @return list<Notification>
     */
    public function unreadOfStoppedStopwatches(): array
    {
        /** @var list<Notification> $unread */
        $unread = $this->entityManager->createQueryBuilder()
            ->select('notification')
            ->from(Notification::class, 'notification')
            ->join('notification.targetStopwatch', 'stopwatch')
            ->where('notification.targetStopwatch IS NOT NULL')
            ->andWhere('notification.type = :type')
            ->andWhere('notification.readAt IS NULL')
            ->andWhere('stopwatch.status <> :running')
            ->setParameter('type', NotificationType::StopwatchStillRunning)
            ->setParameter('running', StopwatchStatus::Running)
            ->getQuery()
            ->getResult();

        return $unread;
    }

    /**
     * "Eva wants to puzzle with you", read or not
     *
     * @return list<Notification>
     */
    public function invitationsTo(Stopwatch $stopwatch, null|Player $player = null): array
    {
        return $this->entityManager->getRepository(Notification::class)->findBy([
            'targetStopwatch' => $stopwatch,
            'type' => NotificationType::StopwatchTogether,
            ...($player === null ? [] : ['player' => $player]),
        ]);
    }

    /**
     * "You have a spot at …" told before, of the same round or - without one - of the event (SpotGivenNotifications)
     */
    public function findSpotGiven(CompetitionParticipant $participant, null|CompetitionRound $round): null|Notification
    {
        return $this->entityManager->getRepository(Notification::class)->findOneBy([
            'player' => $participant->player,
            'type' => NotificationType::SpotGiven,
            'targetCompetitionParticipant' => $participant,
            'targetCompetitionRound' => $round,
        ], ['notifiedAt' => 'DESC']);
    }

    /**
     * The organiser has an unread "new community photos at …" of this event already (docs/features/galleries.md §4.8):
     * one while unread per organiser and event, however many photos players add. custom_notification_unread finds the
     * organiser's unread ones.
     */
    public function hasUnreadEventCommunityPhotosAdded(string $playerId, string $competitionId): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.targetCompetition = :competition')
            ->setParameter('player', $playerId)
            ->setParameter('type', NotificationType::EventCommunityPhotosAdded)
            ->setParameter('competition', $competitionId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * The one notification of a type about one result for one player - ResultReactions keeps one row per (receiver,
     * result) ever and reopens it (docs/features/home-feed/phase-3-reactions-share.md "Notifications")
     */
    public function findForSolvingTime(string $playerId, NotificationType $type, string $solvingTimeId): null|Notification
    {
        /** @var null|Notification */
        return $this->entityManager->createQueryBuilder()
            ->select('n')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.type = :type')
            ->andWhere('n.targetSolvingTime = :time')
            ->setParameter('player', $playerId)
            ->setParameter('type', $type)
            ->setParameter('time', $solvingTimeId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The one notification of a type about one question or answer for one player (docs/features/home-feed/
     * phase-5-puzzle-qa.md "Notifications": one row per question / answer, reopened or never written twice)
     */
    public function findForPuzzleQaEntry(string $playerId, NotificationType $type, string $entryId): null|Notification
    {
        /** @var null|Notification */
        return $this->entityManager->createQueryBuilder()
            ->select('n')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.type = :type')
            ->andWhere('n.targetPuzzleQaEntry = :entry')
            ->setParameter('player', $playerId)
            ->setParameter('type', $type)
            ->setParameter('entry', $entryId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function hasUnreadTeamRenamedNotification(Player $player, PuzzlingTeam $team, Player $renamedBy): bool
    {
        return $this->hasUnreadTeamNotification($player, $team, $renamedBy, NotificationType::PuzzlingTeamRenamed);
    }

    /**
     * News about a pair/team by one of its members the player has not read yet
     */
    public function hasUnreadTeamNotification(Player $player, PuzzlingTeam $team, Player $actor, NotificationType $type): bool
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(n.id)')
            ->from(Notification::class, 'n')
            ->where('n.player = :player')
            ->andWhere('n.targetPuzzlingTeam = :team')
            ->andWhere('n.actorPlayer = :actor')
            ->andWhere('n.type = :type')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('player', $player->id)
            ->setParameter('team', $team->id)
            ->setParameter('actor', $actor->id)
            ->setParameter('type', $type)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * A bulk UPDATE on purpose: the most active players hold 10-20k notifications, loading them one by one to
     * flip a flag is not an option. Only the unread ones: rewriting every row on each visit kept the real read
     * time of none of them and was a quarter of all row updates on production - about 3M a day, 45 % of the WAL,
     * a 20 ms commit per visit (docs in lily.srv: myspeedpuzzling-postgres-tuning-2026-09-30.md).
     */
    public function markNotificationAsReadForPlayer(string $playerId, null|NotificationList $only = null): void
    {
        $qb = $this->entityManager->createQueryBuilder();

        $qb->update(Notification::class, 'n')
            ->set('n.readAt', ':time')
            ->where('n.player = :playerId')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('time', $this->clock->now())
            ->setParameter('playerId', $playerId);

        if ($only !== null) {
            $qb->andWhere($only->sql('n.type'));
        }

        if ($qb->getQuery()->execute() === 0) {
            return;
        }

        if ($only !== null) {
            $this->notificationCountChanges->changed($playerId);
        } else {
            $this->notificationCountChanges->allRead($playerId);
        }
    }

    /**
     * Switching applause or comments back on (docs/features/home-feed/phase-4-comments.md D-switch-on-read): the
     * player's unread rows of those types were hidden while opted out, so they come back read - weeks-old rows never
     * light up the badge. A genuine bulk update: one player's rows of given types, never loaded one by one.
     *
     * @param list<NotificationType> $types
     */
    public function markTypesReadForPlayer(string $playerId, array $types): void
    {
        if ($types === []) {
            return;
        }

        $marked = $this->entityManager->createQueryBuilder()
            ->update(Notification::class, 'n')
            ->set('n.readAt', ':time')
            ->where('n.player = :playerId')
            ->andWhere('n.readAt IS NULL')
            ->andWhere('n.type IN (:types)')
            ->setParameter('time', $this->clock->now())
            ->setParameter('playerId', $playerId)
            ->setParameter('types', array_map(static fn (NotificationType $type): string => $type->value, $types))
            ->getQuery()
            ->execute();

        if ($marked > 0) {
            $this->notificationCountChanges->changed($playerId);
        }
    }

    /**
     * A bulk DELETE on purpose (prune cron): millions of rows on the first run, loading them is not an option. Native
     * SQL for the batch LIMIT, which DQL has not - one batch per call, so every batch commits on its own and no
     * transaction holds a million row locks.
     */
    public function deleteReadOlderThan(NotificationType $type, DateTimeImmutable $before, int $batchSize): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM notification WHERE id IN (
                SELECT id FROM notification
                WHERE type = :type AND read_at IS NOT NULL AND notified_at < :before
                LIMIT :batchSize
            )',
            [
                'type' => $type->value,
                'before' => $before->format('Y-m-d H:i:s'),
                'batchSize' => $batchSize,
            ],
        );
    }
}
