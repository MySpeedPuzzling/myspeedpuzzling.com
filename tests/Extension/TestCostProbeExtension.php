<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Extension;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * MEASUREMENT ONLY (branch ci/test-timing): per test - wall time, GC collector time, GC runs, memory after the test.
 * Written as TSV to var/profile/cost-<pid>.tsv when MSP_EXCIMER_PROFILE=1.
 */
final class TestCostProbeExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        if (getenv('MSP_EXCIMER_PROFILE') !== '1' && !is_file(__DIR__ . '/../../var/probe-on')) {
            return;
        }

        @mkdir(__DIR__ . '/../../var/profile', 0777, true);
        $handle = fopen(__DIR__ . '/../../var/profile/cost-' . getmypid() . '.tsv', 'a');
        assert($handle !== false);
        $state = new \stdClass();
        $state->start = 0.0;
        $state->gc = gc_status();
        $state->n = 0;

        $facade->registerSubscriber(new class ($state) implements PreparationStartedSubscriber {
            public function __construct(private \stdClass $state)
            {
            }

            public function notify(PreparationStarted $event): void
            {
                $this->state->start = hrtime(true);
                $this->state->gc = gc_status();
            }
        });

        $facade->registerSubscriber(new class ($state, $handle) implements FinishedSubscriber {
            /** @param resource $handle */
            public function __construct(private \stdClass $state, private mixed $handle)
            {
            }

            public function notify(Finished $event): void
            {
                $gc = gc_status();
                $this->state->n++;
                fwrite($this->handle, implode("\t", [
                    $this->state->n,
                    $event->test()->id(),
                    round((hrtime(true) - $this->state->start) / 1e9, 4),
                    round($gc['collector_time'] - $this->state->gc['collector_time'], 4),
                    $gc['runs'] - $this->state->gc['runs'],
                    round($gc['destructor_time'] - $this->state->gc['destructor_time'], 4),
                    memory_get_usage(),
                    $gc['roots'],
                ]) . "\n");
            }
        });
    }
}
