<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\PlayerCanNotBeAddedToResults;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Message\ChangeWhoSolvedResults;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\TellAboutSharedResults;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\MyData\WhoSolvedOutcome;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\DataImport\ImportPartnerEligibility;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryFormCheck;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeFormCheck;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\TeamComposition;
use SpeedPuzzling\Web\Value\WhoSolvedSkip;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Asks of every result what the edit form would ask; a result with an open question is left as it is and named, never
 * answered for the player. The others are saved by the edit form's own message with everything else as stored.
 */
#[AsMessageHandler]
readonly final class ChangeWhoSolvedResultsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private PuzzlersGrouping $puzzlersGrouping,
        private ImportPartnerEligibility $partnerEligibility,
        private FirstTryFormCheck $firstTryFormCheck,
        private SuspiciousTimeFormCheck $suspiciousTimeFormCheck,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CanNotAssembleEmptyGroup
     * @throws PlayerCanNotBeAddedToResults
     */
    public function __invoke(ChangeWhoSolvedResults $message): WhoSolvedOutcome
    {
        $player = $this->playerRepository->get($message->playerId);
        $group = $this->puzzlersGrouping->assembleGroup($player, $message->groupPlayers);
        $wanted = self::compositionKey($group);

        $partnerIds = array_values(array_diff($this->puzzlersGrouping->registeredPlayerIds($message->groupPlayers), [$player->id->toString()]));

        if ($partnerIds !== [] && $this->partnerEligibility->notAllowedAmong($player, $partnerIds) !== []) {
            throw new PlayerCanNotBeAddedToResults();
        }

        $toChange = [];
        $skipped = [];
        $alreadySo = 0;

        foreach (array_unique(array_map(strtolower(...), $message->timeIds)) as $timeId) {
            try {
                $time = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
                $solvingTime = $this->puzzleSolvingTimeRepository->get($timeId);
            } catch (PuzzleSolvingTimeNotFound) {
                continue;
            }

            // Somebody else's result is not there at all
            if (in_array($player->id->toString(), $solvingTime->memberPlayerIds(), true) === false) {
                continue;
            }

            if (self::compositionKey($solvingTime->team) === $wanted) {
                $alreadySo++;

                continue;
            }

            $reason = match (true) {
                $solvingTime->isImportedFromEvent(), $solvingTime->isAtEvent(), $solvingTime->competitionRound !== null => WhoSolvedSkip::Event,
                $solvingTime->memberPlayerIds() !== [$player->id->toString()], $solvingTime->isTrackedBy($player) === false => WhoSolvedSkip::SharedWithPlayer,
                $solvingTime->isUnfinished() => WhoSolvedSkip::Unfinished,
                default => $this->question($player, $time, $message->groupPlayers, $partnerIds !== []),
            };

            if ($reason !== null) {
                $skipped[] = ['timeId' => $timeId, 'puzzleName' => $time->puzzleName, 'reason' => $reason];

                continue;
            }

            $toChange[] = $time;
        }

        // One result tells its people the way every edit does; many tell them once
        $toldTogether = count($toChange) > 1;
        $changed = [];

        foreach ($toChange as $time) {
            try {
                $this->messageBus->dispatch(EditPuzzleSolvingTime::whoSolvedStored(
                    userId: (string) $player->userId,
                    time: $time,
                    groupPlayers: $message->groupPlayers,
                    teamName: $message->teamName,
                    othersToldTogether: $toldTogether,
                ));
            } catch (HandlerFailedException $exception) {
                $reason = match (true) {
                    $exception->getPrevious() instanceof FirstTryAlreadyTaken => WhoSolvedSkip::FirstTry,
                    $exception->getPrevious() instanceof SuspiciousPpm => WhoSolvedSkip::NeedsALook,
                    default => throw $exception,
                };

                $skipped[] = ['timeId' => $time->timeId, 'puzzleName' => $time->puzzleName, 'reason' => $reason];

                continue;
            }

            $changed[] = $time->timeId;

            // Right after the first one: whatever happens to the rest, nobody is on results they never heard of
            if ($toldTogether && count($changed) === 1 && $partnerIds !== []) {
                $this->messageBus->dispatch(new TellAboutSharedResults($player->id->toString(), $time->timeId));
            }
        }

        return new WhoSolvedOutcome($changed, $alreadySo, $skipped);
    }

    /**
     * What the edit form would stop and ask about (docs/features/first-try-integrity.md, duplicate-results.md,
     * suspicious-time-review.md) - null = nothing.
     *
     * @param list<string> $groupPlayers
     */
    private function question(Player $player, SolvedPuzzleDetail $time, array $groupPlayers, bool $addsPlayer): null|WhoSolvedSkip
    {
        $playerId = $player->id->toString();
        $check = $this->firstTryFormCheck->forEditedResult($playerId, $time, $groupPlayers, null, $time->firstAttempt, $time->time);

        if ($check->duplicateBlocks(false)) {
            return WhoSolvedSkip::NeedsALook;
        }

        if ($check->firstTryBlocks(FirstTryResolution::None, false)) {
            return WhoSolvedSkip::FirstTry;
        }

        // Only a warning in the form (somebody solved it on an earlier day, untagged) - here nobody would read it
        if ($addsPlayer && $time->firstAttempt && $check->firstTry !== null && $check->firstTry->earlierLines !== []) {
            return WhoSolvedSkip::FirstTry;
        }

        $paceCheck = $this->suspiciousTimeFormCheck->forEditedResult($playerId, $player->code, $time, $groupPlayers, null, $time->time);

        return $paceCheck?->isRaised() === true ? WhoSolvedSkip::NeedsALook : null;
    }

    private static function compositionKey(null|PuzzlersGroup $group): string
    {
        return $group === null ? 'solo' : TeamComposition::fromGroup($group)->key;
    }
}
