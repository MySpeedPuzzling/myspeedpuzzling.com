<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\After;

/**
 * The shared Times board snapshot (TimesBoardSnapshot) is off in the test environment (.env.test), so the canaries
 * read the boards live. A canary's board pages run once more with it on - the path production takes - through this
 * switch: the environment variable is read when a kernel builds the service, so it is set before the first request
 * (each request of a KernelBrowser boots a new kernel) and put back as it was after the test.
 */
trait TimesBoardSnapshotSwitch
{
    /** The value before the switch, put back after the test (a whole run may have it on) - null when not switched */
    private null|string $boardSnapshotBefore = null;

    private function useTheSharedBoardSnapshot(): void
    {
        $before = $_ENV['TIMES_BOARD_SNAPSHOT'] ?? $_SERVER['TIMES_BOARD_SNAPSHOT'] ?? '0';
        $this->boardSnapshotBefore = is_string($before) ? $before : '0';
        $_ENV['TIMES_BOARD_SNAPSHOT'] = '1';
        $_SERVER['TIMES_BOARD_SNAPSHOT'] = '1';
    }

    #[After]
    protected function restoreTheSharedBoardSnapshotSwitch(): void
    {
        if ($this->boardSnapshotBefore === null) {
            return;
        }

        $_ENV['TIMES_BOARD_SNAPSHOT'] = $this->boardSnapshotBefore;
        $_SERVER['TIMES_BOARD_SNAPSHOT'] = $this->boardSnapshotBefore;
        $this->boardSnapshotBefore = null;
    }
}
