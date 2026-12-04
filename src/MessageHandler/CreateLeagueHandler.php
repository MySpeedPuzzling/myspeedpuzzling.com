<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use SpeedPuzzling\Web\Services\Leagues\LeagueSlugs;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class CreateLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private PlayerRepository $playerRepository,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueSlugs $leagueSlugs,
        private LeagueRulesValidator $leagueRulesValidator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueHomeInvalid
     * @throws LeagueAccessDenied
     * @throws LeagueInputRefused
     * @throws LeagueSlugTaken
     * @throws InvalidLeagueRules
     */
    public function __invoke(CreateLeague $message): void
    {
        [$series, $organization] = $this->leagueHomeAccess->resolve($message->seriesId, $message->organizationId);
        $this->leagueHomeAccess->assertCanEdit($message->actingPlayerId, $series, $organization);

        $name = League::cleanName($message->name);
        $slug = $message->slug !== null
            ? $this->leagueSlugs->checkedFree($message->slug, null)
            : $this->leagueSlugs->freeFromName($name);
        $rules = $this->leagueRulesValidator->validate($message->rules ?? new LeagueRules());

        $this->leagueRepository->save(new League(
            id: $message->leagueId,
            name: $name,
            slug: $slug,
            series: $series,
            organization: $organization,
            category: $message->category,
            rules: $rules,
            createdAt: $this->clock->now(),
            createdByPlayer: $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null,
            description: League::cleanDescription($message->description),
        ));
    }
}
