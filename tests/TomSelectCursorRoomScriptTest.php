<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A picker of one thing keeps its height when it loses the cursor (assets/tom_select_cursor_room.js): its input takes only
 * the room of what is typed, nothing beside a chosen entry. Before, the brand field got lower under the finger and the tap
 * on Puzzle missed. The real Tom Select in jsdom, tests/tom-select-cursor-room-harness.mjs.
 */
final class TomSelectCursorRoomScriptTest extends TestCase
{
    public function testAPickerOfOneThingGivesItsInputOnlyTheRoomOfWhatIsTyped(): void
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/tom-select-cursor-room-harness.mjs']);
        $process->mustRun();

        self::assertSame([
            'an input for one' => ['plugins' => ['input_autogrow'], 'widths' => ['0px', '30px', '0px']],
            'a select for one' => ['plugins' => ['clear_button', 'input_autogrow'], 'widths' => ['0px']],
            'an input for more' => ['plugins' => [], 'widths' => ['']],
            'a select for more' => ['plugins' => [], 'widths' => ['']],
            // Until the online events of February 2027 are over
            'an input for one on a page that stays as it is' => ['plugins' => [], 'widths' => ['']],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
