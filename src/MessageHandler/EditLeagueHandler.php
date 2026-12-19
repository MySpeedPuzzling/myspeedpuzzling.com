<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Services\Leagues\LeagueDivisionsFromSwitch;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Services\Leagues\LeagueSlugs;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueSlugs $leagueSlugs,
        private LeagueRulesValidator $leagueRulesValidator,
        private LeagueDivisionsFromSwitch $leagueDivisionsFromSwitch,
        private LeagueDivisionRepository $leagueDivisionRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueSlugTaken
     * @throws LeagueCategoryLocked
     * @throws InvalidLeagueRules
     * @throws LeagueLinkRefused TEAMS_IN_SEVERAL_DIVISIONS - switching to divisions from the event
     */
    public function __invoke(EditLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $name = League::cleanName($message->name);
        $description = League::cleanDescription($message->description);
        $rules = $this->leagueRulesValidator->validate(
            $message->rules,
            array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $this->leagueDivisionRepository->ofLeague($league)),
        );

        // Its rounds are of the league's category - a league with rounds keeps it
        if ($message->category !== $league->category && $this->leagueWeekRoundRepository->ofLeague($league) !== []) {
            throw new LeagueCategoryLocked();
        }

        $slug = $message->slug !== null ? $this->leagueSlugs->checkedFree($message->slug, $league->id->toString()) : null;

        // Last of the checks: it maps the events' divisions once nothing else can refuse the save
        $this->leagueDivisionsFromSwitch->beforeChange($league, $rules);

        if ($slug !== null) {
            $league->changeSlug($slug);
        }

        $league->edit($name, $description, $message->category, $rules);
    }
}
