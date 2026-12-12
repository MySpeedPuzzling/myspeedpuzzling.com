<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetHiddenUntilRounds;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryAssessor;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultRound;
use SpeedPuzzling\Web\Value\ApiHiddenUntil;
use SpeedPuzzling\Web\Value\FirstTryEntry;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeRoundEvidence;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use SpeedPuzzling\Web\Value\UnfinishedResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * API v1's "don't show this result yet" (docs/features/hidden-results.md §4): the moment of `hidden_until` /
 * `hidden_until_round_id` and, before the waiting row is saved, every refusal the public save of the same add message
 * would answer - so a hidden result is refused exactly where a shown one would be, never days later at its release.
 *
 * Read-only: the same parts the add handlers decide with (SecretPuzzleAccess, PuzzlersGrouping::assembleGroup(),
 * UnfinishedResultRound + UnfinishedResult, FirstTryAssessor, the pace limit), without what they write (no player
 * created, no team resolved, no round locked or given a limit). The handlers stay the authority at the release; a
 * refusal there goes to the owner as "needs attention". SaveHiddenResultHandler checks the moment, the 20-row cap and a
 * waiting first try itself.
 */
readonly final class ApiHiddenResultCheck
{
    public function __construct(
        private GetHiddenUntilRounds $getHiddenUntilRounds,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private PuzzlersGrouping $puzzlersGrouping,
        private FirstTryAssessor $firstTryAssessor,
        private UnfinishedResultRound $unfinishedResultRound,
        private ClockInterface $clock,
        #[Autowire(param: 'hiddenResults')]
        private bool $enabled,
    ) {
    }

    /**
     * The kill switch HIDDEN_RESULTS: off = a create asking to hide its result is refused (never saved shown).
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The moment one of the two fields names: an instant with its offset (shown in the player's own zone, else UTC - an
     * offset is no zone), or an upcoming round the player may pick (the form's list). Inside the window either way.
     *
     * @throws InvalidHiddenUntil
     */
    public function moment(null|string $hiddenUntil, null|string $roundId, string $playerId, null|string $playerTimezone): HiddenUntil
    {
        $now = $this->clock->now();

        if ($roundId !== null) {
            $round = $this->getHiddenUntilRounds->pickable($playerId, trim($roundId), $now);

            if ($round === null) {
                throw new InvalidHiddenUntil(InvalidHiddenUntil::ROUND_NOT_PICKABLE);
            }

            return HiddenUntil::ofRound($round->roundId, $round->startsAt, $now);
        }

        $instant = ApiHiddenUntil::instantOf((string) $hiddenUntil)
            ?? throw new InvalidHiddenUntil(InvalidHiddenUntil::UNPARSABLE);

        return HiddenUntil::at($instant, TimezoneIdentifier::normalize($playerTimezone) ?? 'UTC', $now);
    }

    /**
     * Everything the add handler would refuse this message for, before anything is written.
     *
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws CanNotAssembleEmptyGroup
     * @throws CompetitionRoundNotFound
     * @throws UnfinishedResultNeedsTimeLimit
     * @throws UnfinishedResultNeedsTypedTimeLimit
     * @throws InvalidPiecesPlaced
     * @throws UnfinishedTotalTimeWithinLimit
     * @throws FirstTryAlreadyTaken
     * @throws SuspiciousPpm
     */
    public function assertSavable(AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $message, string $playerId): void
    {
        $player = $this->playerRepository->get($playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        $now = $this->clock->now();

        // A secret competition puzzle (docs/features/hidden-results.md §8): whoever may see it - its organisers - saves
        // it hidden, shown no earlier than the reveal (the release waits); anybody else does not learn it exists. The
        // same check SaveHiddenResultHandler makes, so the API and the website agree
        $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());

        $group = $this->puzzlersGrouping->assembleGroup($player, $message->groupPlayers);
        $puzzlersCount = $group !== null ? count($group->puzzlers) : 1;

        if ($message instanceof AddUnfinishedPuzzleSolvingTime) {
            $totalTime = SolvingTime::fromUserInput($message->totalTime);

            $event = $this->unfinishedResultRound->forNewResult(
                roundId: $message->roundId,
                competitionId: $message->competitionId,
                seriesId: $message->seriesId,
                puzzleId: $puzzle->id->toString(),
                puzzlingType: PuzzlingType::fromPuzzlersCount($puzzlersCount),
                solveDay: $message->finishedAt ?? $now,
                evidence: new SolvingTimeRoundEvidence(
                    ownerId: $player->id->toString(),
                    team: $group,
                    seconds: null,
                    piecesPlaced: $message->piecesPlaced,
                    solveDay: $message->finishedAt,
                    trackedAt: $now,
                    createdVia: $message->createdVia ?? SolvingTimeSource::Api,
                ),
            );

            $minutesLimit = $event->limitWith(UnfinishedResultNeedsTypedTimeLimit::acceptable($message->timeLimitMinutes))
                ?? throw new UnfinishedResultNeedsTypedTimeLimit();

            UnfinishedResult::fromInput(
                piecesPlaced: $message->piecesPlaced,
                totalSeconds: $totalTime->seconds,
                puzzlePiecesCount: $puzzle->piecesCount,
                roundMinutesLimit: $minutesLimit,
            );
        } else {
            $totalTime = SolvingTime::fromUserInput($message->time);
        }

        if ($message->firstAttempt) {
            $firstTry = $this->firstTryAssessor->assess(new FirstTryEntry(
                actorPlayerId: $player->id->toString(),
                puzzleId: $puzzle->id->toString(),
                memberPlayerIds: FirstTryEntry::memberIdsOf($player->id->toString(), $group),
                solvedAt: $message->finishedAt,
            ));

            if ($firstTry->blocks($message->firstTryResolution)) {
                throw new FirstTryAlreadyTaken($firstTry);
            }
        }

        if ($totalTime->seconds !== null) {
            $ppm = $totalTime->calculatePpm($puzzle->piecesCount, $puzzlersCount);

            if ($ppm >= 100) {
                throw new SuspiciousPpm($totalTime, $ppm);
            }
        }
    }
}
