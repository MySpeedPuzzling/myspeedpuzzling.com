<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A solve recorded in advance in the browser (docs/features/online-competitions/venue-parts.md §7) run under node by
 * tests/online-advance-harness.mjs: what the page shows at each moment (advance_flow.js), the host's pictures in one line
 * of time (advance_frames.js), the cards on the personal link (advance_panel.js). Every scenario must report "ok".
 */
final class OnlineAdvanceScriptTest extends TestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-advance-harness.mjs']);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(17, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /**
     * The clock ticks ten times a second: what it does with the wake lock must be keep(), which asks once - request() is for
     * a tap (harness: "a wake lock the browser denies …")
     */
    public function testTheClocksTickNeverRequestsTheWakeLock(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../assets/controllers/advance_run_controller.js');
        self::assertSame(1, preg_match('/\n    cameraFollows\(\) \{.*?\n    \}/s', $source, $cameraFollows));
        self::assertStringContainsString('this.wakeLock.keep()', $cameraFollows[0]);
        self::assertSame(1, substr_count($source, 'this.wakeLock.request('), 'in awake(), called by taps only');
    }

    /**
     * The page stays open over the tries: whoever agreed to the first one is asked again before the next, and a browser that
     * fills forms in after a reload does not agree for them
     */
    public function testTheConsentIsNeverTickedInAdvance(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../assets/controllers/advance_run_controller.js');
        self::assertMatchesRegularExpression("/if \\(step !== this\\.step\\) \\{.*?if \\(step === 'prepare' && this\\.hasConsentTarget\\) \\{\\s*this\\.consentTarget\\.checked = false;/s", $source);
        self::assertStringNotContainsString('consentTarget.checked = true', $source);

        $template = (string) file_get_contents(__DIR__ . '/../templates/compete/advance.html.twig');
        self::assertSame(1, preg_match('/<input[^>]*id="advance-consent"[^>]*>/', $template, $box));
        self::assertStringContainsString('autocomplete="off"', $box[0]);
        self::assertStringNotContainsString('checked', $box[0]);
    }

    /**
     * Stimulus gives a controller these as getters only: writing one throws in connect(), and the page stands still
     */
    public function testNoControllerWritesAnAttributeOfStimulus(): void
    {
        $files = glob(__DIR__ . '/../assets/controllers/*_controller.js');
        self::assertIsArray($files);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/\bthis\.(?:data|element|scope|application|identifier|targets|outlets|classes)\s*=(?!=)/',
                (string) file_get_contents($file),
                basename($file),
            );
        }
    }
}
