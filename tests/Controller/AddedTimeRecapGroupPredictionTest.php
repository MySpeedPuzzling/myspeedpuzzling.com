<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapGroupPredictionCardBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\PredictorKind;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;

/**
 * The recap of a pair/team result (D6, docs/features/pair-team-predictions/README.md): what was predicted for it (its
 * frozen `group_shown` row, written by the add) and the next try together - the whole card for a member of the line-up,
 * the prediction with a neutral headline for another member of MSP, nothing for anybody else when a member of the
 * line-up keeps out of the rankings or is private to the viewer, the locked teaser for a player without membership.
 *
 * The pair: PLAYER_ADMIN (a member) + PLAYER_REGULAR (no membership); PLAYER_WITH_STRIPE = another member.
 */
final class AddedTimeRecapGroupPredictionTest extends WebTestCase
{
    use FitsThePredictionModel;

    private const string IOS_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1200; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button top-bar]';

    public function testEachViewerSeesWhatTheyMay(): void
    {
        $browser = self::createClient();
        $timeId = $this->addPairWithAPrediction();

        // A member of the line-up (and an admin): the prediction, what it rested on, the next try together
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="recap-group-prediction"]');
        self::assertCount(1, $card);
        self::assertContains($card->attr('data-texts'), ['wow', 'great', 'pace', 'within', 'long', 'rough_guess']);
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction-message"]'));
        self::assertStringContainsString('Your time together', $card->text());
        self::assertStringContainsString('you two', $card->filter('.recap-prediction__eyebrow')->text());
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction-basis"]'));
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction-next"]'));
        self::assertStringContainsString('Your next try together', $crawler->filter('[data-testid="recap-group-prediction-next"]')->text());
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('1 in 2', $content, 'No hit rate is quoted before live rows confirm the windows');
        self::assertCount(0, $crawler->filter('[data-testid="recap-prediction"]'), 'Never the solo card for a pair');

        if ($card->attr('data-rough') === 'true') {
            self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction-bar"]'), 'A rough estimate has no "likely" window');
            self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction-rough"]'));
        } else {
            self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction-bar"]'));
        }

        // The same card in the apps (plain HTML - no sheet route, no web-only control)
        $browser->request('GET', '/en/time-added/' . $timeId, server: ['HTTP_USER_AGENT' => self::IOS_USER_AGENT]);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('data-testid="recap-group-prediction"', (string) $browser->getResponse()->getContent());

        // Another member of MSP: the prediction and a neutral headline - nothing of the line-up's basis, no next try
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="recap-group-prediction"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('this pair', $card->filter('.recap-prediction__eyebrow')->text());
        self::assertSame('other', $card->attr('data-texts'));
        self::assertStringStartsWith('Finished in ', $crawler->filter('[data-testid="recap-group-prediction-headline"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction-message"], [data-testid="recap-group-prediction-good-news"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction-basis"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction-next"]'));

        // A member of the line-up without membership: the locked teaser, no real number
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-locked"]'));
        self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction"]'));
    }

    public function testNothingOfALineUpWithAMemberOutOfTheRankingsForOthers(): void
    {
        $browser = self::createClient();
        $timeId = $this->addPairWithAPrediction();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid^="recap-group-prediction"]'));
        self::assertCount(0, $crawler->filter('[data-testid^="recap-prediction"]'));

        // The line-up's own member still sees the whole card
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction"]'));
    }

    public function testTheViewersOwnSwitchDecides(): void
    {
        $browser = self::createClient();
        $timeId = $this->addPairWithAPrediction();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        // D8: a partner's switch is about what that partner sees - the viewer still sees the line-up's number
        $database->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction"]'));

        $database->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        $crawler = $browser->request('GET', '/en/time-added/' . $timeId);
        self::assertCount(0, $crawler->filter('[data-testid="recap-group-prediction"]'));
        self::assertCount(1, $crawler->filter('[data-testid="recap-prediction-opted-out"]'));
    }

    /**
     * A stored rough prediction says why when the result's line-up has a guest - by name, "… you add together" for the
     * line-up, neutral for another member; a pair of registered players with few results together hears that. The stored flag
     * decides rough (a row written straight - no fit needed), the result's own line-up only the reason.
     */
    public function testARoughPredictionNamesTheGuestOfTheLineUp(): void
    {
        $browser = self::createClient();
        $withGuest = $this->addPairWithAStoredRoughPrediction(['Grandma']);
        $registered = $this->addPairWithAStoredRoughPrediction(['#player1']);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/time-added/' . $withGuest);
        $this->assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('[data-testid="recap-group-prediction"]')->attr('data-rough'));
        $rough = $crawler->filter('[data-testid="recap-group-prediction-rough"] [data-rough-reason]');
        self::assertSame('guest', $rough->attr('data-rough-reason'));
        self::assertSame('Only a rough guess: Grandma is a guest, so we have no solo times for them. It gets better with every result you add together.', trim($rough->text()));

        $crawler = $browser->request('GET', '/en/time-added/' . $registered);
        $rough = $crawler->filter('[data-testid="recap-group-prediction-rough"] [data-rough-reason]');
        self::assertSame('together', $rough->attr('data-rough-reason'));
        self::assertSame('Only a rough guess: there were too few results together.', trim($rough->text()));

        // 42 min inside our rough 30-50: nothing to grade and nothing guessed short, and no zones to draw - only the range
        self::assertSame('within', $crawler->filter('[data-testid="recap-group-prediction"]')->attr('data-texts'));
        self::assertMatchesRegularExpression('/^Our rough guess ?\d+–\d+ min$/', $crawler->filter('[data-testid="recap-group-prediction-rough-range"]')->text());
        self::assertSame('Your time together: 42:00.', $crawler->filter('[data-testid="recap-group-prediction-detail"]')->text());
        self::assertCount(0, $crawler->filter('.range-bar--rough .range-bar__zone, [data-testid="recap-group-prediction-bar"]'));

        // Another member of MSP: the guest too, in neutral words
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/time-added/' . $withGuest);
        $this->assertResponseIsSuccessful();
        self::assertSame('Only a rough guess: Grandma is a guest, so there are no solo times for them. It gets better with every result added together.', trim($crawler->filter('[data-testid="recap-group-prediction-rough"] [data-rough-reason]')->text()));
    }

    /**
     * The frozen row alone knows that the puzzle was the reason (its window bucket) - and the count is on the card once
     */
    public function testAWellKnownPairOnAPuzzleNobodyTriedAlone(): void
    {
        $browser = self::createClient();
        $timeId = $this->addPairWithAStoredRoughPrediction(['#player1'], 'first|e10+|u0|none|2|firm', 211);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $card = $browser->request('GET', '/en/time-added/' . $timeId)->filter('[data-testid="recap-group-prediction"]');
        self::assertSame('puzzle', $card->filter('[data-rough-reason]')->attr('data-rough-reason'));
        self::assertSame('Only a rough guess: we learn how hard a puzzle is from people’s first solo tries, and this one had too few.', trim($card->filter('[data-rough-reason]')->text()));
        self::assertSame('Puzzle number 212 together!', trim($card->filter('[data-testid="recap-group-prediction-good-news"]')->text()));
        self::assertStringNotContainsString('211', $card->text());
    }

    /**
     * The only range of a card is drawn on its zones; a rough one has none, and under the result's own bar a box is enough
     */
    public function testTheNextTryAloneIsDrawnOnItsZones(): void
    {
        $container = self::getContainer();
        $twig = $container->get(Environment::class);
        $builder = $container->get(RecapGroupPredictionCardBuilder::class);
        $estimate = static fn (bool $rough): LineUpEstimate => new LineUpEstimate('018d0002-0000-0000-0000-000000000001', 5670, 5280, 6060, 4800, 6600, $rough, LineUpEstimateBasis::Together, 3);
        $card = static fn (null|LineUpEstimate $predicted, LineUpEstimate $nextTry): Crawler => new Crawler(
            $twig->render('added_time_recap/_group_prediction_card.html.twig', ['card' => $builder->build($predicted, 5700, 2, $nextTry, full: true)]),
        );
        $next = static fn (null|LineUpEstimate $predicted, LineUpEstimate $nextTry): Crawler => $card($predicted, $nextTry)->filter('[data-testid="recap-group-prediction-next"]');

        $alone = $next(null, $estimate(false));
        self::assertSame('1:28–1:41 h', $alone->filter('.range-bar .range-bar__range')->text());
        self::assertGreaterThan(1, $alone->filter('.range-bar__zone')->count());
        self::assertCount(0, $alone->filter('.range-chip'));

        self::assertCount(1, $next($estimate(true), $estimate(false))->filter('.range-bar'), 'a rough prediction had no bar');
        self::assertCount(0, $next($estimate(false), $estimate(false))->filter('.range-bar'));
        self::assertCount(1, $next(null, $estimate(true))->filter('.range-chip--rough'));

        // "Our prediction" is said once: in the bar where the next try is all there is, above the card elsewhere
        self::assertCount(0, $card(null, $estimate(false))->filter('.recap-prediction__eyebrow'));
        self::assertCount(1, $card($estimate(false), $estimate(false))->filter('.recap-prediction__eyebrow'));
        self::assertCount(1, $card(null, $estimate(true))->filter('.recap-prediction__eyebrow'));
    }

    /**
     * A pair of PLAYER_ADMIN with these people, added today, and its frozen prediction stored as a rough one
     *
     * @param list<string> $groupPlayers
     */
    private function addPairWithAStoredRoughPrediction(array $groupPlayers, string $bucket = 'rough', int $together = 0): string
    {
        $container = self::getContainer();
        $timeId = Uuid::uuid7();
        /** @var MessageBusInterface $bus */
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: 'auth0|admin003',
            puzzleId: PuzzleFixture::PUZZLE_1000_01,
            competitionId: null,
            time: '00:42:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: TestClock::now()->setTime(0, 0),
            firstAttempt: false,
            unboxed: false,
        ));
        $container->get(EntityManagerInterface::class)->clear();

        /** @var Connection $database */
        $database = $container->get(Connection::class);
        $database->executeStatement('DELETE FROM solving_time_prediction WHERE time_id = :time AND predictor = :p', ['time' => $timeId->toString(), 'p' => PredictorKind::GroupShown->value]);
        $database->executeStatement(
            "INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high, difficulty_source, window_bucket, rough, basis, results_together, fingerprint, computed_at)
            VALUES (gen_uuid_v7(), :time, :p, 2, 'live', true, 'statistical', 2400, 2000, 2900, 1700, 3400, 'solves', :bucket, true, :basis, :together, 'test', TIMESTAMP '2026-10-01 12:00:00')",
            ['time' => $timeId->toString(), 'p' => PredictorKind::GroupShown->value, 'bucket' => $bucket, 'basis' => $together > 0 ? 'together' : 'members', 'together' => $together],
        );

        return $timeId->toString();
    }

    /**
     * The add, as the add form saves it, after the daily jobs ran - the pair's prediction is stored on the way
     */
    private function addPairWithAPrediction(): string
    {
        $container = self::getContainer();

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->fitPredictionModel();

        /** @var MessageBusInterface $bus */
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new FitGroupPredictionModel());
        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        // The fixtures' few results fit no windows: give the stored fit some (nothing is shown - nor stored - without one)
        $connection->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );

        $timeId = Uuid::uuid7();
        $bus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: 'auth0|admin003',
            puzzleId: PuzzleFixture::PUZZLE_1000_01,
            competitionId: null,
            time: '00:31:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: ['#player1'],
            finishedAt: TestClock::now()->setTime(0, 0),
            firstAttempt: false,
            unboxed: false,
        ));
        $container->get(EntityManagerInterface::class)->clear();

        /** @var Connection $database */
        $database = $container->get(Connection::class);
        self::assertNotFalse(
            $database->fetchOne('SELECT id FROM solving_time_prediction WHERE time_id = :id AND predictor = :p', ['id' => $timeId->toString(), 'p' => PredictorKind::GroupShown->value]),
            'The add stored the pair\'s prediction - else the cards below prove nothing',
        );

        return $timeId->toString();
    }
}
