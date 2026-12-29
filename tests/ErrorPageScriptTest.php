<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A link or a form inside the site that ends at an error page (assets/error_page.js), with the real Turbo: our bundle runs
 * once per document, whatever the visitor meets. Turbo alone runs it again with every error page - two sessions, two of every
 * controller - and drops the styles that were
 * loaded later and the site's letters (`font-display: optional`). Only Turbo's public events and attributes are used; this test
 * fails when a new version changes one of them. The tags of the real pages: ErrorPagesTest.
 */
final class ErrorPageScriptTest extends TestCase
{
    private const array ONCE = ['runs' => 1, 'late' => 2, 'waits' => 1, 'loads' => 0];

    public function testAnErrorPageRunsNoScriptAgainAndKeepsTheStyles(): void
    {
        self::assertSame([
            'link' => ['title' => 'Not found', 'at' => '/gone', ...self::ONCE],
            'back' => ['title' => 'List', 'at' => '/list', ...self::ONCE, 'visits' => ['restore']],
            'on' => ['title' => 'Other', 'at' => '/other', ...self::ONCE],
            'form' => ['title' => 'Broken', 'at' => '/list', ...self::ONCE, 'sent' => 1],
            'mistakes' => ['title' => 'Please look again', 'at' => '/list', ...self::ONCE],
        ], $this->walk('same'));
    }

    public function testAnErrorPageOfAnotherBuildAndABlankOneLoadInFull(): void
    {
        foreach (['/deployed', '/nothing'] as $address) {
            self::assertSame(
                ['link' => ['title' => 'List', 'at' => $address, 'runs' => 1, 'late' => 0, 'waits' => 0, 'loads' => 1]],
                $this->walk($address),
                $address,
            );
        }
    }

    /** The server's own 502: Turbo stays there for Back, a full load would leave a page Back cannot get away from */
    public function testSomebodyElsesErrorPageIsShownAndTheNextLinkLoadsInFull(): void
    {
        self::assertSame([
            'link' => ['title' => '502', 'at' => '/gateway', 'runs' => 1, 'late' => 0, 'waits' => 0, 'loads' => 0],
            'on' => ['title' => '502', 'at' => '/gateway', 'runs' => 1, 'late' => 0, 'waits' => 0, 'loads' => 1],
        ], $this->walk('/gateway'));
    }

    public function testAFormThatMeetsADeploySaysSoAndTheNextLinkLoadsInFull(): void
    {
        self::assertSame([
            'form' => ['title' => 'Broken', 'at' => '/list', 'runs' => 1, 'late' => 0, 'waits' => 0, 'loads' => 0],
            'on' => ['title' => 'Broken', 'at' => '/list', 'runs' => 1, 'late' => 0, 'waits' => 0, 'loads' => 1],
        ], $this->walk('form'));
    }

    /** @return array<mixed> */
    private function walk(string $walk): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/error-page-harness.mjs', $walk]);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }
}
