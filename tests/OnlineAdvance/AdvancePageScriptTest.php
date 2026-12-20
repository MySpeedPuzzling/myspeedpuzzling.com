<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The page of a solve recorded in advance (venue-parts.md §7), as the server makes it and with its own script
 * (tests/online-advance-page-harness.mjs): the consent of this very try, another try given while the phone was offline - in
 * both orders - and a page that lets go of the camera whatever fails.
 */
final class AdvancePageScriptTest extends WebTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        $this->scene()->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testEveryScenarioOfThePagePasses(): void
    {
        $this->browser->request('GET', '/en/compete/' . AdvanceRunScene::TOKEN . '/advance/' . AdvanceRunScene::ROUND);
        self::assertResponseIsSuccessful();

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../online-advance-page-harness.mjs'], input: (string) $this->browser->getResponse()->getContent());
        $process->setTimeout(240);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(9, count($results));
        self::assertSame([], array_filter($results, static fn (string $result): bool => $result !== 'ok'));
    }
}
