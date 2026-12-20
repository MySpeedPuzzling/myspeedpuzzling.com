<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The results desk with a result held until the round has ended (venue-parts.md §7), its own page and its own script
 * together (tests/results-desk-page-harness.mjs): the desk starts, and the question before publishing says "comes in by
 * itself" of whoever it waits for - never "missing". A line in the wrong method once kept the whole desk from starting.
 */
final class AdvanceDeskScriptTest extends WebTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const string TEAM = '018d0077-0000-7000-8000-0000000000e1';

    private KernelBrowser $browser;
    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        $this->scene = $this->scene();
        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testTheQuestionBeforePublishingWaitsForAHeldResult(): void
    {
        $before = $this->desk();
        self::assertNull($before['held']);
        self::assertIsString($before['missing']);
        self::assertStringContainsString('Arthur Anonymous', $before['missing']);

        $this->scene->accept($this->scene->sent());
        $after = $this->desk();
        self::assertTrue($after['heldEntriesInside'], 'the list of awaited entries lies where the script looks for it');
        self::assertSame('1 more result comes in by itself once the round has ended.', $after['held']);
        self::assertStringNotContainsString('Arthur Anonymous', (string) $after['missing']);
        self::assertSame($before['refs'], $after['refs']);
    }

    /**
     * Sent, and nobody has looked at it: "not checked yet", with the way to the recording - never "no time yet"
     */
    public function testARecordingNobodyCheckedIsNamedAsSuch(): void
    {
        $before = $this->desk();
        self::assertNull($before['unchecked']);

        $run = $this->scene->sent();
        $desk = $this->desk();
        self::assertStringNotContainsString('Arthur Anonymous', (string) $desk['missing']);
        self::assertNull($desk['held']);
        self::assertSame('1 recording is not checked yet: Arthur Anonymous. Solved in advance', $desk['unchecked']);
        self::assertSame('/en/online-rounds/' . AdvanceRunScene::ROUND . '/advance', $desk['checkAt']);
        self::assertSame($before['confirm'], $desk['confirm'], 'without a result all the same');

        // Refused: there is no time
        $this->scene->refuse($run);
        $desk = $this->desk();
        self::assertNull($desk['unchecked']);
        self::assertStringContainsString('Arthur Anonymous', (string) $desk['missing']);
    }

    public function testAPairIsKnownByItsOwnRow(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => AdvanceRunScene::ROUND]);
        $database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => self::TEAM, 'round' => AdvanceRunScene::ROUND, 'name' => 'Two Corners']);
        $database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id IN (:first, :second)', ['team' => self::TEAM, 'first' => OnlineRoundsFixture::ENTRY_ANONYMOUS, 'second' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $database->executeStatement('UPDATE competition_team SET online_captain_round_id = :captain WHERE id = :team', ['team' => self::TEAM, 'captain' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->scene->accept($this->scene->sent());

        $desk = $this->desk();
        self::assertContains('team:' . self::TEAM, $desk['refs']);
        self::assertSame('1 more result comes in by itself once the round has ended.', $desk['held']);
        self::assertStringNotContainsString('Two Corners', (string) $desk['missing']);
    }

    /**
     * @return array{errors: list<string>, rows: int, refs: list<string>, asked: bool, heldEntriesInside: bool, held: null|string, missing: null|string, unchecked: null|string, checkAt: null|string, confirm: null|string}
     */
    private function desk(): array
    {
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $this->browser->request('GET', '/en/manage-round-results/' . AdvanceRunScene::ROUND);
        self::assertResponseIsSuccessful();

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../results-desk-page-harness.mjs'], input: (string) $this->browser->getResponse()->getContent());
        $process->mustRun();

        /** @var array{errors: list<string>, rows: int, refs: list<string>, asked: bool, heldEntriesInside: bool, held: null|string, missing: null|string, unchecked: null|string, checkAt: null|string, confirm: null|string} $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $facts['errors']);
        self::assertTrue($facts['asked']);
        self::assertGreaterThanOrEqual(count($facts['refs']), $facts['rows'], 'the desk has drawn its entries');
        self::assertNotSame([], $facts['refs']);

        return $facts;
    }
}
