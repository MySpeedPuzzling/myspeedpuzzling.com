<?php

declare(strict_types=1);

// EXPERIMENT arm C: Symfony collects cycles after every test (KernelTestCase::ensureKernelShutdown) and after every
// kernel reboot between two BrowserKit requests (KernelBrowser::doRequest) - one full collection over a 100-300 MB heap
// each time. Both call gc_collect_cycles() unqualified, so these namespaced functions answer first: a real collection
// every 50th call, PHP's automatic collector stays on as the safety net.

namespace SpeedPuzzling\Web\Tests {
    final class ThinnedKernelGarbageCollection
    {
        public static int $calls = 0;

        public static function collect(): int
        {
            return ++self::$calls % 50 === 0 ? \gc_collect_cycles() : 0;
        }
    }
}

namespace Symfony\Bundle\FrameworkBundle\Test {
    function gc_collect_cycles(): int
    {
        return \SpeedPuzzling\Web\Tests\ThinnedKernelGarbageCollection::collect();
    }
}

namespace Symfony\Bundle\FrameworkBundle {
    function gc_collect_cycles(): int
    {
        return \SpeedPuzzling\Web\Tests\ThinnedKernelGarbageCollection::collect();
    }
}
