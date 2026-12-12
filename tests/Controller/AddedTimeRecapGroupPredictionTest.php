<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PredictorKind;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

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
        self::assertContains($card->attr('data-outcome'), ['inside', 'ahead', 'past']);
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
