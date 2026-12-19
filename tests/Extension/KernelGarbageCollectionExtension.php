<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Extension;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Destroys a test's kernel and container as soon as the test is over, as Symfony did itself until 8.1.
 *
 * Symfony 8.2 dropped the gc_collect_cycles() from KernelTestCase::ensureKernelShutdown(). A shut-down kernel is
 * garbage in cycles, and PHP's automatic collector runs by the number of possible cycle roots, not by bytes: a few
 * large graphs never trigger it. With the cache cold - every CI run starts with an empty var/cache - a test kernel
 * (debug or not) left ~24 MB behind, and the ParaTest workers hit their 512 MB one class into the run
 * (PuzzledGateTest, FeatureRequestEmailTemplatesTest, CompeteTextsTest, 2026-12-19). Only for kernel tests: a plain
 * unit test boots no kernel.
 */
final class KernelGarbageCollectionExtension implements Extension, FinishedSubscriber
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber($this);
    }

    public function notify(Finished $event): void
    {
        $test = $event->test();

        if ($test instanceof TestMethod && is_a($test->className(), KernelTestCase::class, true)) {
            gc_collect_cycles();
        }
    }
}
