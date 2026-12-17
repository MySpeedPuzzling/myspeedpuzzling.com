<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueRankingTakenOut;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingPeople;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RemoveRankingImportedPointsHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $rankingPeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws RankingPersonNotFound
     */
    public function __invoke(RemoveRankingImportedPoints $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $person = $this->repository->person($league, $message->personId);
        $now = $this->clock->now();
        $lines = [];
        /** @var array<string, array{name: string, scopes: list<string>, countries?: array<string, true>}> $out */
        $out = [];
        $others = [];

        foreach ($this->repository->points($league) as $line) {
            if ($line->import !== null && $line->person === $person) {
                $this->repository->delete($line);
                $out[$line->nameKey]['name'] = $line->name;
                $out[$line->nameKey]['scopes'][] = (string) $line->importScope;

                if ($line->country !== null) {
                    $out[$line->nameKey]['countries'][$line->country] = true;
                }

                continue;
            }

            $lines[] = $line;

            if ($line->person !== $person) {
                $others[$line->nameKey] = true;
            }
        }

        // The list grows and comes again, with them in it
        foreach ($out as $nameKey => $of) {
            $countries = array_keys($of['countries'] ?? []);
            $this->repository->save(new LeagueRankingTakenOut(Uuid::uuid7(), $league, $of['name'], isset($others[$nameKey]) ? null : (string) $nameKey, $of['scopes'], $now, count($countries) === 1 ? (string) $countries[0] : null));
        }

        $this->rankingPeople->settle($league, $lines);
        $league->rankingChanged($now);
    }
}
