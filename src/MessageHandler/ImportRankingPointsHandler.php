<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\LeagueRankingTakenOut;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingListsChanged;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Query\GetPlayerIdsOfCodes;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingListComparison;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A list for the first time, or the same one again: compared with its lines (RankingListComparison), only what differs is
 * written. A line that stays keeps its person, and what the organiser said about it moves along when its event or name was
 * put right.
 */
#[AsMessageHandler]
readonly final class ImportRankingPointsHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private PlayerRepository $playerRepository,
        private GetPlayerIdsOfCodes $getPlayerIdsOfCodes,
        private RankingPeople $rankingPeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingListsChanged
     */
    public function __invoke(ImportRankingPoints $message): void
    {
        $league = $this->repository->ranking($message->leagueId);

        // The same list sent twice
        if ($message->replaces === false && $this->repository->import($league, $message->importId) !== null) {
            return;
        }

        // Only now, under the lock, it is certain: two people may be adding the same new list at one moment
        if ($message->seenLists !== null && $message->seenLists !== LeagueRankingImport::keyOf($this->repository->imports($league))) {
            // "Put it in place" tapped twice: the list says it all already
            if ($message->replaces && $this->isThereAlready($league, $message)) {
                return;
            }

            throw new RankingListsChanged();
        }

        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;
        $now = $this->clock->now();
        $import = $message->replaces ? $this->repository->import($league, $message->importId) : null;
        $lines = [];
        $stored = [];

        foreach ($this->repository->points($league) as $line) {
            if ($import !== null && $line->import === $import) {
                $stored[] = $line;
            } else {
                $lines[] = $line;
            }
        }

        if ($import !== null) {
            $import->importedAgain($message->fileName, $now, $by);
        } else {
            $import = new LeagueRankingImport($message->replaces ? Uuid::uuid7() : Uuid::fromString($message->importId), $league, $message->fileName, $now, $by);
            $this->repository->save($import);
        }

        $import->showNames($message->namesMayBeShown, $now);
        $takenOut = $this->repository->takenOut($league);
        $diff = RankingListComparison::of($stored, array_filter($message->lines, static fn (RankingImportedLine $line): bool => !array_any($takenOut, static fn (LeagueRankingTakenOut $person): bool => $person->leavesOut($line))));
        $decisions = $this->repository->decisions($league);
        // A code nobody has was told about on the preview - the name still counts
        $playerIds = $this->getPlayerIdsOfCodes->of(array_values(array_unique(array_filter(array_column($message->lines, 'code')))));
        $answers = [];

        foreach ($diff->lines as $row => $imported) {
            $playerId = $imported->code !== null ? $playerIds[$imported->code] ?? null : null;
            $player = $playerId !== null ? $this->repository->reference(Player::class, $playerId) : null;
            $line = $diff->points[$row] ?? null;

            if ($line === null) {
                $line = LeagueRankingPoint::imported(Uuid::uuid7(), $import, $imported, $player);
                $this->repository->save($line);
            } else {
                $person = $line->person;
                $decided = ($decisions[(string) $line->importScope] ?? null)?->person;
                $line->importedAgain($imported, $player);

                if ($person !== null && $person === $decided && !isset($decisions[$imported->scope()])) {
                    $this->repository->save(new LeagueRankingDecision(Uuid::uuid7(), $league, $imported->scope(), $person));
                    $answers[$imported->scope()] = $person;
                }
            }

            $lines[] = $line;
        }

        // A person whose name was deleted for good keeps the points
        $lines = [...$lines, ...array_values($diff->nameless)];

        foreach ($diff->gone as $line) {
            $this->repository->delete($line);
        }

        $this->rankingPeople->settle($league, $lines, $diff->renamed, $diff->moved, answers: $answers);
        $league->rankingChanged($now);
    }

    private function isThereAlready(League $league, ImportRankingPoints $message): bool
    {
        $import = $this->repository->import($league, $message->importId);

        if ($import === null || $import->fileName !== mb_substr($message->fileName, 0, LeagueRankingImport::FILE_NAME_MAX_LENGTH) || ($import->namesPublicAt !== null) !== $message->namesMayBeShown) {
            return false;
        }

        $takenOut = $this->repository->takenOut($league);
        $stored = array_values(array_filter($this->repository->points($league), static fn (LeagueRankingPoint $line): bool => $line->import === $import));
        $diff = RankingListComparison::of($stored, array_filter($message->lines, static fn (RankingImportedLine $line): bool => !array_any($takenOut, static fn (LeagueRankingTakenOut $person): bool => $person->leavesOut($line))));
        $playerIds = $this->getPlayerIdsOfCodes->of(array_values(array_unique(array_filter(array_column($message->lines, 'code')))));

        if ($diff->gone !== [] || count($diff->points) !== count($diff->lines)) {
            return false;
        }

        foreach ($diff->points as $row => $line) {
            $imported = $diff->lines[$row];

            if (!$line->says($imported, $imported->code !== null ? $playerIds[$imported->code] ?? null : null)) {
                return false;
            }
        }

        return true;
    }
}
