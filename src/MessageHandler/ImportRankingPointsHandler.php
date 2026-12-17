<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ImportRankingPointsHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private PlayerRepository $playerRepository,
        private RankingPeople $rankingPeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(ImportRankingPoints $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $by = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;
        $now = $this->clock->now();

        // The same list sent twice
        if ($message->replaces === false && $this->repository->import($league, $message->importId) !== null) {
            return;
        }

        $import = $message->replaces ? $this->repository->import($league, $message->importId) : null;
        $lines = $this->repository->points($league);

        if ($import !== null) {
            $import->importedAgain($message->fileName, $now, $by);

            foreach ($lines as $index => $line) {
                if ($line->import === $import) {
                    $this->repository->delete($line);
                    unset($lines[$index]);
                }
            }
        } else {
            $import = new LeagueRankingImport($message->replaces ? Uuid::uuid7() : Uuid::fromString($message->importId), $league, $message->fileName, $now, $by);
            $this->repository->save($import);
        }

        foreach ($message->lines as $imported) {
            $player = null;

            try {
                $player = $imported->code !== null ? $this->playerRepository->getByCode($imported->code) : null;
            } catch (PlayerNotFound) {
                // The preview told about it - the name still counts
            }

            $line = LeagueRankingPoint::imported(Uuid::uuid7(), $import, $imported, $player);
            $this->repository->save($line);
            $lines[] = $line;
        }

        $this->rankingPeople->settle($league, array_values($lines));

        if ($message->namesMayBeShown) {
            $league->showImportedNames($now);
        }

        $league->rankingChanged($now);
    }
}
