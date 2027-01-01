<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Query\GetAskedTeammates;
use SpeedPuzzling\Web\Query\GetNamedTeammates;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\NamedTeammate;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Kim named you as a teammate" (docs/features/competitions-management/registration.md "Named as a teammate"): one line in the bell per
 * event and whoever named them, ever - no push, no e-mail. Nobody is told why somebody else was not told. Nobody named any more and not
 * read yet: the line is taken back.
 */
#[AsMessageHandler]
readonly final class TellNamedTeammates
{
    public function __construct(
        private GetNamedTeammates $getNamedTeammates,
        private GetAskedTeammates $getAskedTeammates,
        private PlayerRepository $playerRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
        // Answers from before the bell told anybody stay silent until they are changed
        #[Autowire(param: 'namedTeammatesToldSince')]
        private string $toldSince,
    ) {
    }

    public function __invoke(RegistrationPlacesChanged $event): void
    {
        foreach ($this->notificationRepository->unreadOfTeammatesNamedNoMore($event->competitionId) as $line) {
            $this->notificationRepository->remove($line);
        }

        $since = new DateTimeImmutable($this->toldSince);
        /** @var array<string, non-empty-list<NamedTeammate>> $untold a line => the rounds it is about */
        $untold = [];

        foreach ($this->getNamedTeammates->ofEvent($event->competitionId) as $named) {
            if ($named->wasTold === false && $named->answeredAt >= $since) {
                $untold[$named->playerId . $named->askerPlayerId][] = $named;
            }
        }

        foreach ($untold as $rounds) {
            $named = $rounds[0];
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($named->playerId),
                type: NotificationType::NamedAsTeammate,
                notifiedAt: $this->clock->now(),
                actorPlayer: $this->playerRepository->get($named->askerPlayerId),
                targetCompetitionRound: count($rounds) === 1 ? $this->roundRepository->get($named->roundId) : null,
                targetCompetitionParticipant: $this->participantRepository->get($named->askerParticipantId),
            ));
        }

        foreach ($this->getAskedTeammates->untold($event->competitionId) as $asked) {
            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($asked->playerId),
                type: NotificationType::NamedAsTeammate,
                notifiedAt: $this->clock->now(),
                actorPlayer: $this->playerRepository->get($asked->captainPlayerId),
                targetCompetitionRound: $this->roundRepository->get($asked->roundId),
                targetCompetitionParticipant: $this->participantRepository->get($asked->captainParticipantId),
            ));
        }
    }
}
