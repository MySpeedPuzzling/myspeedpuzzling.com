<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingLeftOutRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\EditRanking;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueSlugs;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRounds;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditRankingHandler
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private CompetitionRoundRepository $roundRepository,
        private LeagueSlugs $leagueSlugs,
        private RankingRuleBook $ruleBook,
        private RankingRounds $rankingRounds,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueSlugTaken
     * @throws InvalidLeagueRules
     */
    public function __invoke(EditRanking $message): void
    {
        $league = $this->repository->ranking($message->leagueId);
        $name = League::cleanName($message->name);
        $description = League::cleanDescription($message->description);
        $rules = $this->ruleBook->validate($message->rules);
        $slug = $message->slug !== null ? $this->leagueSlugs->checkedFree($message->slug, $league->id->toString()) : null;
        $before = $league->rankingRules();

        if ($slug !== null) {
            $league->changeSlug($slug);
        }

        $league->editRanking($name, $description, $rules);
        $roundsChanged = $this->leaveOut($league, $message->leftOutRoundIds);

        if ($rules->toArray() !== $this->ruleBook->validate($before)->toArray()) {
            $league->rankingChanged($this->clock->now());
        }

        if ($roundsChanged || $rules->scoring != $before->scoring) {
            $this->rankingRounds->countAgain($league, leftOut: array_map(strtolower(...), $message->leftOutRoundIds));
        }
    }

    /**
     * @param list<string> $roundIds
     *
     * @return bool whether the list changed
     */
    private function leaveOut(League $league, array $roundIds): bool
    {
        $wanted = array_fill_keys(array_map(strtolower(...), $roundIds), true);
        $changed = false;

        foreach ($this->repository->leftOutRounds($league) as $leftOut) {
            $roundId = $leftOut->round->id->toString();

            if (isset($wanted[$roundId])) {
                unset($wanted[$roundId]);
            } else {
                $this->repository->delete($leftOut);
                $changed = true;
            }
        }

        foreach (array_keys($wanted) as $roundId) {
            try {
                $this->repository->save(new LeagueRankingLeftOutRound(Uuid::uuid7(), $league, $this->roundRepository->get((string) $roundId)));
                $changed = true;
            } catch (CompetitionRoundNotFound) {
                // Deleted since the page was opened
            }
        }

        return $changed;
    }
}
