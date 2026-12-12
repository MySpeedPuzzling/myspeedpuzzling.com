<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * One long-lived node process per jsdom harness for the script tests (`node tests/<name>-harness.mjs --serve`,
 * tests/harness-serve.mjs): node, jsdom and the libraries load once per test class instead of once per scenario. Each
 * scenario is one JSON line in and one line out; the harness gives every scenario a fresh jsdom window and runs it on a
 * virtual clock (tests/harness-clock.mjs), so nothing of one scenario reaches the next.
 *
 * A scenario that failed in the harness fails its own test with the harness's message; a process that ended fails the
 * scenario it was running, and the next scenario starts a new one.
 */
final class ScriptHarnessProcess
{
    private const string RESULT = 'HARNESS_RESULT ';
    private const string ERROR = 'HARNESS_ERROR ';
    // No answer (no output at all) for this long: the scenario hangs
    private const float IDLE_TIMEOUT_SECONDS = 90;
    // A harness that imports its modules afresh for every scenario keeps each copy (a few MB): a new process after this many
    private const int SCENARIOS_PER_PROCESS = 40;

    /** @var array<string, self> */
    private static array $running = [];

    private int $answered = 0;

    private function __construct(
        private readonly string $script,
        private readonly Process $process,
        private readonly InputStream $input,
    ) {
    }

    /**
     * @param array<mixed> $scenario
     */
    public static function run(string $script, array $scenario): mixed
    {
        if ((self::$running[$script] ?? null)?->answered >= self::SCENARIOS_PER_PROCESS) {
            self::stop($script);
        }

        $harness = self::$running[$script] ??= self::start($script);

        try {
            return $harness->send($scenario);
        } finally {
            if (!$harness->process->isRunning()) {
                unset(self::$running[$script]);
            }
        }
    }

    public static function stop(string $script): void
    {
        $harness = self::$running[$script] ?? null;
        unset(self::$running[$script]);

        if ($harness !== null) {
            $harness->input->close();
            $harness->process->wait();
        }
    }

    private static function start(string $script): self
    {
        $node = new ExecutableFinder()->find('node');

        Assert::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $input = new InputStream();
        $process = new Process([$node, $script, '--serve']);
        $process->setInput($input);
        $process->setTimeout(null);
        $process->setIdleTimeout(self::IDLE_TIMEOUT_SECONDS);
        $process->start();

        return new self($script, $process, $input);
    }

    /**
     * @param array<mixed> $scenario
     */
    private function send(array $scenario): mixed
    {
        $this->process->clearOutput();
        $this->process->clearErrorOutput();
        $this->input->write(json_encode($scenario, JSON_THROW_ON_ERROR) . "\n");

        // Read by polling, not Process::waitUntil(): with stdin kept open for the next scenario, waitUntil() would not
        // notice that the process ended (only the idle timeout would end the wait)
        $buffer = '';

        while (true) {
            $running = $this->process->isRunning();
            $buffer .= $this->process->getIncrementalOutput();
            $line = self::answerIn($buffer);

            if ($line !== null || !$running) {
                break;
            }

            $this->process->checkTimeout();
            usleep(500);
        }

        if (!is_string($line)) {
            throw new \RuntimeException(sprintf(
                "The harness %s ended (exit code %s) before it answered the scenario %s:\n%s",
                basename($this->script),
                var_export($this->process->getExitCode(), true),
                json_encode($scenario, JSON_THROW_ON_ERROR),
                $this->process->getErrorOutput(),
            ));
        }

        if (str_starts_with($line, self::ERROR)) {
            $message = json_decode(substr($line, strlen(self::ERROR)), true, flags: JSON_THROW_ON_ERROR);

            throw new \RuntimeException(sprintf(
                "The harness %s failed the scenario %s:\n%s\n%s",
                basename($this->script),
                json_encode($scenario, JSON_THROW_ON_ERROR),
                is_string($message) ? $message : '',
                $this->process->getErrorOutput(),
            ));
        }

        $this->answered++;

        return json_decode(substr($line, strlen(self::RESULT)), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The harness's answer once a whole line of it is in the buffer (lines before it - anything else a module printed -
     * are dropped)
     */
    private static function answerIn(string &$buffer): null|string
    {
        while (($end = strpos($buffer, "\n")) !== false) {
            $candidate = substr($buffer, 0, $end);
            $buffer = substr($buffer, $end + 1);

            if (str_starts_with($candidate, self::RESULT) || str_starts_with($candidate, self::ERROR)) {
                return $candidate;
            }
        }

        return null;
    }
}
