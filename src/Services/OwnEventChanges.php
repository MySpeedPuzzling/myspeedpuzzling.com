<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\TakeOwnEventChangesAsKnown;
use SpeedPuzzling\Web\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whoever changes the time, the place or the tables of an event is not told of it (docs/features/event-changed.md): the one
 * thing the comparison cannot see. All writes pass a flush, on the site and through the API. A change it does not notice (SQL,
 * the internal API's nobody) is told to everybody - too much, never too little.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class OwnEventChanges implements ResetInterface
{
    private const array FIELDS = [
        Competition::class => ['dateFrom', 'location', 'locationCountryCode', 'competitorPages'],
        CompetitionRound::class => ['startsAt', 'startTimeKnown', 'dayKnown', 'timezone', 'tableNumbersOff', 'tableLabels'],
        CompetitionParticipantRound::class => ['tableNumber', 'team'],
        CompetitionTeam::class => ['tableNumber'],
    ];

    /** @var array<string, true> */
    private array $competitionIds = [];

    public function __construct(
        readonly private Security $security,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $unitOfWork = $eventArgs->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $fields = match (true) {
                $entity instanceof Competition => self::FIELDS[Competition::class],
                $entity instanceof CompetitionRound => self::FIELDS[CompetitionRound::class],
                $entity instanceof CompetitionParticipantRound => self::FIELDS[CompetitionParticipantRound::class],
                $entity instanceof CompetitionTeam => self::FIELDS[CompetitionTeam::class],
                default => [],
            };

            if ($fields === [] || array_intersect($fields, array_keys($unitOfWork->getEntityChangeSet($entity))) === []) {
                continue;
            }

            $competition = match (true) {
                $entity instanceof Competition => $entity,
                $entity instanceof CompetitionRound => $entity->competition,
                $entity instanceof CompetitionParticipantRound, $entity instanceof CompetitionTeam => $entity->round->competition,
            };
            $this->competitionIds[$competition->id->toString()] = true;
        }
    }

    public function postFlush(): void
    {
        $competitionIds = array_keys($this->competitionIds);
        $this->competitionIds = [];

        if ($competitionIds === []) {
            return;
        }

        $user = $this->security->getUser();

        // Not asked for a profile then: "nobody" would be remembered for the rest of the request, also after they signed in
        if ($user === null) {
            return;
        }

        $playerId = $user instanceof ApiUser ? $user->getPlayer()->id->toString() : $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($playerId !== null) {
            $this->messageBus->dispatch(new TakeOwnEventChangesAsKnown($playerId, array_map(strval(...), $competitionIds)));
        }
    }

    public function reset(): void
    {
        $this->competitionIds = [];
    }
}
