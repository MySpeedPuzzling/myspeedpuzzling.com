<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The browser's grey box is not how the site asks or tells something: a question is `ask()` (assets/question.js), a message
 * `say()` (assets/floating_message.js), docs/design-system/windows.md. A script that still opens it stands here with its reason.
 */
final class BrowserBoxGuardTest extends TestCase
{
    private const string EVENT_DAY = "an event's day: stays as it is until after 28 February 2027";

    /** @var array<string, array{int, string}> script => [how many, why] */
    private const array STILL = [
        'controllers/claim_qr_controller.js' => [1, self::EVENT_DAY],
        'controllers/display_editor_controller.js' => [1, self::EVENT_DAY],
        'controllers/live_results_controller.js' => [3, self::EVENT_DAY],
        'controllers/online_control_controller.js' => [2, self::EVENT_DAY],
        'controllers/online_stage_controller.js' => [1, self::EVENT_DAY],
        'controllers/online_studio_controller.js' => [1, self::EVENT_DAY],
        'controllers/participants_sheet_controller.js' => [1, self::EVENT_DAY],
        'controllers/results_desk_controller.js' => [2, self::EVENT_DAY],
        'controllers/round_seating_controller.js' => [1, self::EVENT_DAY],
        'controllers/round_stopwatch_reveal_controller.js' => [1, self::EVENT_DAY],
        'online/leave_question.js' => [1, 'a browser without <dialog>'],
        'organizer_leave_guard.js' => [1, self::EVENT_DAY],
        'participants_sheet/sheet_save_queue.js' => [1, self::EVENT_DAY],
        'question.js' => [3, "the question itself: the apps keep the system's box, and so does a page without the window"],
        'replace_results_dialog.js' => [1, 'a browser without <dialog>'],
    ];

    public function testOnlyTheKnownScriptsOpenTheBrowsersBox(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../assets')->exclude(['build', 'vendor'])->name(['*.js', '*.ts'])->sortByName() as $file) {
            $count = self::boxesIn($file->getContents());

            if ($count > 0) {
                $found[str_replace('\\', '/', $file->getRelativePathname())] = $count;
            }
        }

        ksort($found);

        self::assertSame(
            array_map(static fn (array $entry): int => $entry[0], self::STILL),
            $found,
            'Ask with ask() (assets/question.js), tell with say() (assets/floating_message.js); a box that went is taken off the list',
        );
    }

    public function testTheGuardKnowsABoxFromAMethodOfTheSameName(): void
    {
        self::assertSame(4, self::boxesIn("window.confirm('a'); this.win.confirm(b); if (!confirm(message)) {}\nwindow.alert(c);"));
        self::assertSame(0, self::boxesIn("this.confirm();\n    confirm() {\n    async confirm(groupId, teams = []) {\n// confirm(x)\n * never `confirm()`:"));
    }

    private static function boxesIn(string $code): int
    {
        $code = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*(?://|\*).*$~m', '~\s//\s.*$~m'], '', $code);
        // A method or a function of its own that is only called the same
        $code = (string) preg_replace('~^\s*(?:async\s+)?(?:confirm|alert)\([^\n]*\)\s*\{\s*$~m', '', $code);

        return (int) preg_match_all('~(?:\b(?:window|win|globalThis)\.|(?<![\w.$]))(?:confirm|alert)\(~', $code);
    }
}
