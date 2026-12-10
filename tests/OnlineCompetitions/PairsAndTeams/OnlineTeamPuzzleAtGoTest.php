<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The puzzle at GO in a pair/team round (join-link.md §3.5 + §3.3): every member's link shows the same puzzle card -
 * the round's puzzle is the round's, not the person's - and a secret one stays out of every member's state and page
 */
final class OnlineTeamPuzzleAtGoTest extends WebTestCase
{
    use CompeteApiRequests;
    use OnlineTeamSeeding;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testEveryMemberSeesTheSamePuzzleAndNoneSeesASecretOneBeforeGo(): void
    {
        $team = $this->seedTeam(RoundCategory::Team, ['Alice Aster', 'Bob Birch', 'Cecil Cedar']);
        $this->forgetLinks($team);

        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertIsString($name);

        $puzzles = [];

        foreach ($team['members'] as $member) {
            $round = $this->round($member['token']);
            self::assertIsArray($round['puzzle']);
            self::assertSame($name, $round['puzzle']['name']);
            self::assertNull($round['puzzleReveal']);
            $puzzles[] = $round['puzzle'];
        }

        self::assertCount(1, array_unique(array_map('serialize', $puzzles)), 'one puzzle card for the whole team');

        // Hidden entirely until the stopwatch starts: no member's state or page carries it
        $this->database()->executeStatement(
            'UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = :mode, reveal_mode = :reveal WHERE round_id = :round',
            ['mode' => PuzzleHideMode::Entirely->value, 'reveal' => RoundPuzzleReveal::Stopwatch->value, 'round' => $team['roundId']],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->forgetLinks($team);
        self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::ROUND_HASH_KEY_PREFIX . $team['roundId']);

        foreach ($team['members'] as $member) {
            $round = $this->round($member['token']);
            self::assertNull($round['puzzle']);
            self::assertSame(['held' => 'name', 'atMs' => null, 'atGo' => true], $round['puzzleReveal']);

            foreach ([self::api($member['token'], 'state'), '/en/compete/' . $member['token']] as $url) {
                $this->browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $content = stripslashes(html_entity_decode((string) $this->browser->getResponse()->getContent(), ENT_QUOTES | ENT_HTML5));
                self::assertStringNotContainsString($name, $content, $url);
                self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_01, $content, $url);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function round(string $token): array
    {
        $this->browser->request('GET', self::api($token, 'state'));
        self::assertResponseIsSuccessful();
        $round = self::json($this->browser)['round'] ?? null;
        self::assertIsArray($round);

        /** @var array<string, mixed> $round */
        return $round;
    }

    /**
     * @param array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>} $team
     */
    private function forgetLinks(array $team): void
    {
        $cache = self::getContainer()->get(CacheInterface::class);

        foreach ($team['members'] as $member) {
            $cache->delete(OnlineAccessLight::cacheKey($member['token']));
            $cache->delete(OnlineAccessLight::GENERATION_KEY_PREFIX . $member['token']);
            $cache->delete(OnlineAccessLight::UNKNOWN_KEY_PREFIX . $member['token']);
        }
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
