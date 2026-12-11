<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A group card's rows carry their result's applause and comments as counts only (Jan 2026-12-11: "this could have
 * applause / comment too"): "👏 2 💬 1" beside the person, only above 0, nothing while the features are hidden.
 */
final class HomeFeedGroupCountsTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAPuzzleGroupRowShowsItsApplauseAndComments(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $browser = self::createClient();
        $applauded = $this->seedGroup();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        $group = $crawler->filter('.hf-card-group');
        self::assertGreaterThan(0, $group->count(), 'No puzzle group - no test.');
        self::assertSame('2', trim($group->filter('[data-testid="row-applause"] [aria-hidden="true"]')->first()->text()));
        self::assertSame('1', trim($group->filter('[data-testid="row-comments"] [aria-hidden="true"]')->first()->text()));
        self::assertCount(1, $group->filter('.result-social-counts'), 'Only the row with applause or comments');
        self::assertStringNotContainsString($applauded, (string) $group->filter('.result-social-counts')->html());
    }

    public function testNothingWhileTheFeaturesAreHidden(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', false);
        $browser = self::createClient();
        $this->seedGroup();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.hf-card-group')->count(), 'No puzzle group - no test.');
        self::assertCount(0, $crawler->filter('.result-social-counts'));
    }

    /**
     * Three finishes of one puzzle close together (a puzzle group); the fastest gets 2 applause and a comment
     */
    private function seedGroup(): string
    {
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $fastest = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2100, 20);
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_01, 2600, 15);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_01, 3000, 10);
        self::backfillHomeFeed($container);

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $player) {
            $database->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'time' => $fastest, 'player' => $player],
            );
        }

        $database->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $fastest, 'player' => PlayerFixture::PLAYER_ADMIN, 'content' => 'Wow'],
        );

        return $fastest;
    }
}
