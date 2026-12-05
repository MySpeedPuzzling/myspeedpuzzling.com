<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the apps' inline navigation timing script of base.html.twig, exactly as an app page rendered it, in a fake WebView
 * on a fake clock (tests/native-nav-timing-harness.js) - a mistake in it would otherwise be silent: no sample ever comes.
 */
final class NativeNavTimingScriptTest extends WebTestCase
{
    public function testTheScriptTimesVisitsAndTheFirstPageAndSendsThemInBatches(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::android()]);
        self::assertSame(
            1,
            preg_match('~<script data-native-nav-timing>(.*?)</script>~s', (string) $browser->getResponse()->getContent(), $matches),
        );

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, dirname(__DIR__, 2) . '/native-nav-timing-harness.js']);
        $process->setInput((string) json_encode(['script' => $matches[1]]));
        $process->mustRun();

        /** @var array{listeners: array<string, int>, beacons: list<array{url: string, type: string, payload: array{samples: list<array<string, mixed>>}}>, afterFlip: int, afterBackground: int, beforeTimer: int, afterTimer: int, afterPagehide: int, samplesInAll: int, largestBatch: int, backgroundBeacons: list<array{payload: array{samples: list<array<string, mixed>>}}>, elsewhereBeacons: list<mixed>, latePaintSamples: list<mixed>, neverPaintsBeforeLastTry: int, neverPaintsSamples: list<mixed>} $did */
        $did = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                'pagehide' => 1,
                'load' => 1,
                'document:turbo:click' => 1,
                'document:turbo:submit-start' => 1,
                'document:turbo:submit-end' => 1,
                'document:turbo:visit' => 1,
                'document:turbo:render' => 1,
                'document:turbo:load' => 1,
                'document:visibilitychange' => 1,
            ],
            $did['listeners'],
            'Turbo re-runs the script: still one listener each',
        );

        $first = $did['beacons'][0];
        self::assertSame('/native/nav-timing', $first['url']);
        self::assertSame('application/json', $first['type']);
        self::assertSame(0, $did['afterFlip'], 'A web view hidden for a moment while the shell moves it: nothing sent');
        self::assertSame(1, $did['afterBackground'], 'The app in the background: what was gathered is sent 3 s later');
        self::assertSame(
            [
                // The web view's first page; its own turbo:load is no visit
                ['kind' => 'cold', 'type' => 'navigate', 'path' => '/en/hub', 'response' => 120.4, 'dom' => 480.2, 'fcp' => 510.7, 'hidden' => 0],
                // A tapped link: tap → visit start, request, render, all of it
                ['kind' => 'visit', 'action' => 'advance', 'source' => 'tap', 'path' => '/en/puzzle/018d0002-0000-0000-0000-000000000001', 'tap' => 50, 'fetch' => 248, 'render' => 100, 'preview' => null, 'total' => 400, 'hidden' => 0],
                // Back: never timed from an earlier tap
                ['kind' => 'visit', 'action' => 'restore', 'source' => 'other', 'path' => '/en/hub', 'tap' => null, 'fetch' => 199, 'render' => 60, 'preview' => null, 'total' => 260, 'hidden' => 0],
                // A form: from its submission, the POST included
                ['kind' => 'visit', 'action' => 'advance', 'source' => 'form', 'path' => '/en/added-time-recap/0190aaaa', 'tap' => 600, 'fetch' => 0, 'render' => 99, 'preview' => null, 'total' => 700, 'hidden' => 0],
                // A redirect followed: one wait, from the tap to the final page; the request split is unknown
                ['kind' => 'visit', 'action' => 'advance', 'source' => 'tap', 'path' => '/en/puzzle/018d0002-0000-0000-0000-000000000002', 'tap' => 10, 'fetch' => null, 'render' => null, 'preview' => null, 'total' => 400, 'hidden' => 0],
                // Hidden for 40 ms while the shell moved the web view: timed, and it says so
                ['kind' => 'visit', 'action' => 'advance', 'source' => 'tap', 'path' => '/en/puzzle/018d0002-0000-0000-0000-000000000002', 'tap' => 10, 'fetch' => 289, 'render' => 100, 'preview' => null, 'total' => 400, 'hidden' => 40],
            ],
            $first['payload']['samples'],
        );

        [$background, $frameFormThenTap, $preview] = array_slice($did['beacons'][1]['payload']['samples'], 0, 3);
        self::assertSame(['total' => 4500, 'hidden' => 3900], ['total' => $background['total'], 'hidden' => $background['hidden']], 'In the background mid-visit: kept, to be filtered by hidden_ms');
        self::assertSame(['source' => 'tap', 'tap' => 10, 'total' => 100], ['source' => $frameFormThenTap['source'], 'tap' => $frameFormThenTap['tap'], 'total' => $frameFormThenTap['total']], 'A form without a visit, then a tap: timed from the tap');
        self::assertSame(['tap' => 10, 'preview' => 25, 'total' => 301], ['tap' => $preview['tap'], 'preview' => $preview['preview'], 'total' => $preview['total']]);

        self::assertSame(1, $did['beforeTimer'], 'Ten gathered: sent 2 s later, not during the visit that filled the batch');
        self::assertSame(2, $did['afterTimer']);
        self::assertSame(2, $did['afterPagehide'], 'Nothing left to send');
        self::assertSame(10, $did['largestBatch']);
        self::assertSame(100, $did['samplesInAll'], 'At most 100 in a web view\'s life');

        self::assertSame(
            [['kind' => 'cold', 'type' => 'navigate', 'path' => '/en/puzzle', 'response' => 120.4, 'dom' => null, 'fcp' => 700, 'hidden' => 1500]],
            $did['backgroundBeacons'][0]['payload']['samples'] ?? null,
            'A tab loaded in the background: sent, and it says it was hidden',
        );
        self::assertSame([], $did['elsewhereBeacons'], 'The document was first loaded at another page');

        $cold = ['kind' => 'cold', 'type' => 'navigate', 'path' => '/en/hub', 'response' => 120.4, 'dom' => 300];
        $visible = ['hidden' => 0];
        self::assertSame([[[...$cold, 'fcp' => 900, ...$visible]]], $did['latePaintSamples'], 'A first paint after the load is waited for');
        self::assertSame(0, $did['neverPaintsBeforeLastTry']);
        self::assertSame([[[...$cold, 'fcp' => null, ...$visible]]], $did['neverPaintsSamples'], 'No first paint at all: taken without it after 5 s');
    }
}
