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
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingRuleBook;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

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
        private RankingRuleBook $rankingRuleBook,
        private MessageBusInterface $messageBus,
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
        $createdBy = $message->actingPlayerId !== null ? $this->playerRepository->get($message->actingPlayerId) : null;

        if ($message->rankingRules !== null) {
            $this->leagueRepository->save(League::ranking(
                id: $message->leagueId,
                name: $name,
                slug: $slug,
                series: $series,
                organization: $organization,
                rules: $this->rankingRuleBook->validate($message->rankingRules),
                createdAt: $this->clock->now(),
                createdByPlayer: $createdBy,
                description: League::cleanDescription($message->description),
            ));

            // The results published so far are its first lines - once it is committed
            $this->messageBus->dispatch(new RecalculateRanking($message->leagueId->toString()), [new DispatchAfterCurrentBusStamp(), new TransportNamesStamp(['sync'])]);

            return;
        }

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
            createdByPlayer: $createdBy,
            description: League::cleanDescription($message->description),
        ));
    }
}
