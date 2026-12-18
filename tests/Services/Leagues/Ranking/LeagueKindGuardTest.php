<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueOfAnotherKind;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Message\PublishLeagueWizard;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Services\Leagues\LeagueKindGuard;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;

/**
 * Nothing of a season reaches a ranking over time and the other way round: every message and every route that names a
 * league is in one list of LeagueKindGuard.
 */
final class LeagueKindGuardTest extends WebTestCase
{
    use InternalApiRequests;
    use WithRankingData;

    /**
     * Only tells open pages that something changed
     */
    private const array NOT_A_CHANGE = ['AnnounceRankingChange'];

    public function testEveryLeagueMessageIsOfOneKindOrOfBoth(): void
    {
        $listed = [...LeagueKindGuard::SEASON_MESSAGES, ...LeagueKindGuard::RANKING_MESSAGES, ...LeagueKindGuard::SHARED_MESSAGES];
        self::assertSame(array_unique($listed), $listed);

        foreach (glob(__DIR__ . '/../../../../src/Message/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            $class = 'SpeedPuzzling\\Web\\Message\\' . $name;

            if (!class_exists($class) || (!str_contains($name, 'League') && !str_contains($name, 'Ranking')) || in_array($name, self::NOT_A_CHANGE, true)) {
                continue;
            }

            self::assertContains($class, $listed, sprintf('%s is a change of a league: say in LeagueKindGuard whether of a season, of a ranking over time or of both.', $name));
            self::assertTrue(property_exists($class, 'leagueId') || $class === PublishLeagueWizard::class || in_array($class, LeagueKindGuard::SHARED_MESSAGES, true), sprintf('%s names no leagueId, so LeagueKindGuard cannot check it.', $name));
        }
    }

    public function testEveryLeagueRouteIsOfOneKindOrOfBoth(): void
    {
        self::bootKernel();
        $listed = [...array_keys(LeagueKindGuard::SEASON_ROUTES), ...LeagueKindGuard::SHARED_ROUTES];
        self::assertSame(array_unique($listed), $listed);
        $seen = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route => $definition) {
            $name = explode('.', (string) $route)[0];

            if (!str_contains($name, 'league') || isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            self::assertContains($name, $listed, sprintf('The route %s is of a league: say in LeagueKindGuard whether of a season or of both kinds.', $name));
        }

        self::assertSame([], array_values(array_diff($listed, array_keys($seen))), 'LeagueKindGuard lists routes that are gone.');

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route => $definition) {
            if (str_starts_with((string) $route, LeagueKindGuard::RANKING_ROUTE_PREFIX)) {
                self::assertSame(LeagueKind::Rolling, LeagueKindGuard::kindOfRoute((string) $route));
            }
        }
    }

    public function testAChangeOfTheOtherKindIsRefused(): void
    {
        self::bootKernel();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $ranking = $this->rankingData()->ranking();

        foreach ([new SetLeagueGroups($ranking, []), new NameRankingPerson(LeagueFixture::LEAGUE_PAIRS, Uuid::uuid7()->toString(), 'Nobody')] as $message) {
            try {
                $bus->dispatch($message);
                $refused = null;
            } catch (Throwable $exception) {
                $refused = $exception;
            }

            self::assertInstanceOf(LeagueOfAnotherKind::class, $refused, $message::class . ' went through.');
            self::assertSame($message instanceof SetLeagueGroups ? LeagueKind::Rolling : LeagueKind::Season, $refused->kind);
        }
    }

    public function testAPageOfTheOtherKindLeadsToItsOwnOrNowhere(): void
    {
        $browser = self::createClient();
        $ranking = $this->rankingData()->ranking();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/manage-league/' . $ranking);
        self::assertResponseRedirects('/en/manage-ranking/' . $ranking);
        $browser->request('GET', '/en/manage-league/' . $ranking . '/settings');
        self::assertResponseRedirects('/en/manage-ranking/' . $ranking . '/settings');
        $browser->request('GET', '/en/manage-league/' . $ranking . '/weeks');
        self::assertResponseStatusCodeSame(404);

        // Somebody else is told nothing
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/manage-league/' . $ranking);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheInternalApiReadsNoRankingAsASeason(): void
    {
        $browser = self::createClient();
        $league = '/internal-api/leagues/' . $this->rankingData()->ranking();

        foreach (['', '/divisions', '/weeks', '/entrants', '/links', '/standings', '/puzzles', '/puzzle-plan', '/roster/' . str_repeat('a', 32)] as $read) {
            self::callInternalApi($browser, 'GET', $league . $read);
            self::assertResponseStatusCodeSame(404, $read);
        }

        self::callInternalApi($browser, 'PUT', $league . '/groups', ['groups' => [['name' => 'North']]]);
        self::assertResponseStatusCodeSame(404);
    }
}
