<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseRenderFailed;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real ffmpeg (`ONLINE_TIMELAPSE_FFMPEG`, default `ffmpeg` on the PATH - Debian's package in the production image),
 * as a child process in the work directory, with a timeout (a hung encode never holds the worker). Its error output is
 * kept short in the exception's message - it names only our own work files.
 */
final readonly class ProcessOnlineTimelapseFfmpeg implements OnlineTimelapseFfmpeg
{
    public function __construct(
        #[Autowire(env: 'ONLINE_TIMELAPSE_FFMPEG')]
        private string $binary,
    ) {
    }

    public function run(array $arguments, string $workDirectory, int $timeoutSeconds): void
    {
        $process = new Process([$this->binary(), ...$arguments], $workDirectory, timeout: $timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new OnlineTimelapseRenderFailed('timeout', $e);
        }

        if ($process->isSuccessful() === false) {
            throw new OnlineTimelapseRenderFailed('ffmpeg', new \RuntimeException(mb_substr(trim($process->getErrorOutput()), 0, 500)));
        }
    }

    public function isAvailable(): bool
    {
        return str_contains($this->binary(), '/') ? is_executable($this->binary()) : new ExecutableFinder()->find($this->binary()) !== null;
    }

    private function binary(): string
    {
        return trim($this->binary) !== '' ? trim($this->binary) : 'ffmpeg';
    }
}
