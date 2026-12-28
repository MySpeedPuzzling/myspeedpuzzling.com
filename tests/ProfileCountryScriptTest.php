<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Choose your country" in the Nationality field is a hint and an entry of the list at once. It steps aside while something is
 * typed, as a chosen country does, and comes back when the input is empty or left. The form sends the same as the plain
 * <select> would (assets/controllers/profile_country_controller.js, the real Tom Select in jsdom: tests/profile-country-harness.mjs).
 */
final class ProfileCountryScriptTest extends TestCase
{
    public function testTheHintStepsAsideWhileTypingAndNeverChangesWhatIsSent(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/profile-country-harness.mjs']);
        $process->mustRun();

        // An entry in the field leaves the input's own hint out, so the two never stand there together
        self::assertSame([
            'nothing chosen' => ['entry' => '', 'hint' => null, 'searching' => false, 'sent' => ['']],
            'the entry stays in the list' => 'Choose your country',
            'the cursor in the field' => ['entry' => '', 'hint' => '', 'searching' => false, 'sent' => ['']],
            'while typing' => ['entry' => '', 'hint' => '', 'searching' => true, 'sent' => ['']],
            'left without choosing' => ['entry' => '', 'hint' => null, 'searching' => false, 'sent' => ['']],
            'a country picked' => ['entry' => 'fr', 'hint' => null, 'searching' => false, 'sent' => ['fr']],
            'typing over a chosen country' => ['entry' => 'fr', 'hint' => '', 'searching' => true, 'sent' => ['fr']],
            'the typed letter deleted' => ['entry' => 'fr', 'hint' => '', 'searching' => false, 'sent' => ['fr']],
            'left, the chosen country stays' => ['entry' => 'fr', 'hint' => null, 'searching' => false, 'sent' => ['fr']],
            'cleared by the entry' => ['entry' => '', 'hint' => null, 'searching' => false, 'sent' => ['']],
            'the entry deleted by Backspace' => ['entry' => null, 'hint' => 'Choose your country', 'searching' => false, 'sent' => ['']],
            'a guessed country' => ['entry' => 'cz', 'hint' => null, 'searching' => false, 'sent' => ['cz']],
            'a saved country' => ['entry' => 'fr', 'hint' => null, 'searching' => false, 'sent' => ['fr']],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
