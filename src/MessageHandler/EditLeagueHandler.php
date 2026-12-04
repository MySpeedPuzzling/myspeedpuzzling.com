<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueSlugs;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueSlugs $leagueSlugs,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueSlugTaken
     * @throws LeagueCategoryLocked
     */
    public function __invoke(EditLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $name = League::cleanName($message->name);
        $description = League::cleanDescription($message->description);

        // Its rounds are of the league's category - a league with rounds keeps it
        if ($message->category !== $league->category && $this->leagueWeekRoundRepository->ofLeague($league) !== []) {
            throw new LeagueCategoryLocked();
        }

        if ($message->slug !== null) {
            $league->changeSlug($this->leagueSlugs->checkedFree($message->slug, $league->id->toString()));
        }

        $league->edit($name, $description, $message->category, $message->rules);
    }
}
