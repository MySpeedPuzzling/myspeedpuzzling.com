<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\OfficialTimeNotAdded;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Message\AddOfficialTimeToProfile;
use SpeedPuzzling\Web\Results\SavedOfficialTimes;
use SpeedPuzzling\Web\Value\OfficialTimeChoice;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The ticked rows of "Your official times", one message after the other: whatever happens to one, the others go on.
 */
readonly final class SaveOfficialTimesTogether
{
    // Something changed after the page was opened - nobody has to look at it
    private const array REFUSALS = [
        OfficialTimeNotAdded::class,
        SolvingTimeAlreadySaved::class,
        FirstTryAlreadyTaken::class,
        SuspiciousPpm::class,
        PuzzleNotFound::class,
        CompetitionRoundNotFound::class,
    ];

    public function __construct(
        private MessageBusInterface $commandBus,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<OfficialTimeChoice> $choices
     * @param list<string> $firstTries the rows that were the player's first try (OfficialTimeChoice::key())
     */
    public function save(string $playerId, string $competitionId, array $choices, array $firstTries): SavedOfficialTimes
    {
        $added = [];
        $notAdded = [];

        foreach (array_slice($choices, 0, OfficialTimesSavedTogether::AT_ONCE) as $choice) {
            try {
                $this->commandBus->dispatch(new AddOfficialTimeToProfile(
                    timeId: Uuid::uuid7(),
                    playerId: $playerId,
                    competitionId: $competitionId,
                    choice: $choice,
                    firstAttempt: in_array($choice->key(), $firstTries, true),
                ));
                $added[] = $choice->key();
            } catch (\Throwable $exception) {
                $notAdded[] = $choice->key();
                $refusal = self::refusalOf($exception);

                if (array_any(self::REFUSALS, static fn (string $class): bool => $refusal instanceof $class) === false) {
                    $this->logger->warning('An official time could not be saved together with others', [
                        'playerId' => $playerId,
                        'competitionId' => $competitionId,
                        'entry' => $choice->key(),
                        'exception' => $exception,
                    ]);
                }

                $this->freshEntityManager();
            }
        }

        return new SavedOfficialTimes($added, $notAdded);
    }

    private static function refusalOf(\Throwable $exception): \Throwable
    {
        while ($exception instanceof HandlerFailedException && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }

    /**
     * What a refused save left behind is never written by the next one
     */
    private function freshEntityManager(): void
    {
        $manager = $this->doctrine->getManager();

        if ($manager instanceof EntityManagerInterface && $manager->isOpen() === false) {
            $this->doctrine->resetManager();

            return;
        }

        $manager->clear();
    }
}
