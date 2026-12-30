<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What a page tells the apps' shell about the look (assets/controllers/native_appearance_controller.js in jsdom,
 * tests/native-appearance-harness.mjs; docs/features/dark-mode.md "What the apps are told")
 */
final class NativeAppearanceScriptTest extends TestCase
{
    public function testTheShellHearsTodaysChoiceAndWhichPageStaysLight(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-appearance-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $said = static fn (string $setting, string $page): array => ['component' => 'appearance', 'event' => 'connect', 'data' => ['setting' => $setting, 'page' => $page]];

        self::assertSame([
            'sent' => [
                $said('auto', ''),
                // The copy kept from before the choice
                $said('dark', ''),
                $said('dark', 'light'),
                $said('dark', ''),
            ],
            // Once more well before the apps' 1.5 s, then the page counts as settled
            'again' => [['after' => 700, 'said' => 1], ['after' => 5000, 'said' => 0]],
            // The apps drop a word when the page rewrites its address at the same moment: said again at once
            'rewritten' => ['same' => 0, 'other' => 1, 'nextPage' => 0, 'muchLater' => 0],
            'last' => $said('dark', ''),
            'words' => [
                '' => 'auto',
                'msp_look=light' => 'light',
                'a=b; msp_look=dark; c=d' => 'dark',
                'msp_look=auto' => 'auto',
                'msp_look=Dark' => 'auto',
                'my_msp_look=dark' => 'auto',
                'msp_look=' => 'auto',
            ],
        ], $facts);
    }
}
