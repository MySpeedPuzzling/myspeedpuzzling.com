<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseRenderer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * How long one time-lapse video takes to render (docs/features/online-competitions/venue.md §5 "Rendering - measured"):
 * made-up chunks only, never real pictures - for each round length (default 30, 60 and 120 minutes) one picture every
 * 3 s at 1280 × 720 (2 hours = 2,400 pictures in 120 chunks of 20), then the renderer's own composer and ffmpeg
 * (OnlineTimelapseRenderer::composeAndRun(), the same arguments as a real video: the clock, the final time, two logos,
 * H.264 at 30 fps) with `ONLINE_TIMELAPSE_THREADS` threads. Prints the seconds, ffmpeg's CPU seconds and peak memory,
 * and the MP4's size per length. Writes nothing but its temporary directory (removed); reads no database.
 *
 * The pictures: SAMPLES different JPEGs (quality 70, ~120 KB like a phone's - a fixed noisy "mat", coloured blocks that
 * grow as the "puzzle" fills, a little noise of their own), used again in turn. Run it where the worker runs, with the
 * worker's CPUs and memory, e.g. `docker compose run --rm --cpus 2 timelapse-worker bin/console
 * myspeedpuzzling:online-timelapse:benchmark` - and only when the machine is quiet: it uses those CPUs fully for minutes.
 */
#[AsCommand(
    name: 'myspeedpuzzling:online-timelapse:benchmark',
    description: 'Render made-up time-lapse videos (30, 60, 120 minutes) and print the seconds, CPU and memory each took',
)]
final class OnlineTimelapseBenchmarkCommand extends Command
{
    public const int SAMPLES = 120;
    private const int EVERY_MS = 3_000;
    private const int FRAMES_PER_CHUNK = 20;

    public function __construct(
        private readonly OnlineTimelapseRenderer $renderer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('minutes', null, InputOption::VALUE_REQUIRED, 'Round lengths in minutes, comma separated', '30,60,120');
        $this->addOption('keep', null, InputOption::VALUE_REQUIRED, 'Copy each video into this directory (to look at it)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $minutesOption = $input->getOption('minutes');
        $lengths = array_values(array_filter(array_map(intval(...), explode(',', is_string($minutesOption) ? $minutesOption : '')), static fn (int $minutes): bool => $minutes > 0 && $minutes <= 600));

        if ($lengths === []) {
            $io->error('Give round lengths in minutes, e.g. --minutes=30,60,120');

            return self::INVALID;
        }

        $io->text(sprintf('Making %d sample pictures (1280 × 720, JPEG q70)…', self::SAMPLES));
        $samples = self::samples();
        $average = (int) round(array_sum(array_map(strlen(...), $samples)) / count($samples));
        $io->text(sprintf('Average picture: %d KB. ffmpeg threads: %d. CPUs seen: %s. Machine: %s.', intdiv($average, 1024), $this->renderer->threads(), self::cpus(), php_uname('m')));

        $keep = $input->getOption('keep');
        $rows = [];

        foreach ($lengths as $minutes) {
            $rows[] = $this->measure($samples, $minutes, is_string($keep) && $keep !== '' ? $keep : null);
        }

        $io->table(['round', 'pictures', 'video', 'render (s)', 'ffmpeg CPU (s)', 'peak memory (MB)', 'MP4 (MB)'], $rows);
        $io->note('Peak memory is the largest ffmpeg process so far (getrusage) - with growing lengths, the latest one.');

        return self::SUCCESS;
    }

    /**
     * Children's user + system CPU seconds so far (getrusage(1))
     *
     * @param array<mixed>|false $usage
     */
    private static function cpuSeconds(array|false $usage): float
    {
        return self::usage($usage, 'ru_utime.tv_sec') + self::usage($usage, 'ru_utime.tv_usec') / 1e6
            + self::usage($usage, 'ru_stime.tv_sec') + self::usage($usage, 'ru_stime.tv_usec') / 1e6;
    }

    /**
     * @param array<mixed>|false $usage
     */
    private static function usage(array|false $usage, string $key): float
    {
        $value = $usage === false ? null : ($usage[$key] ?? null);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * @param list<string> $samples
     * @return list<string>
     */
    private function measure(array $samples, int $minutes, null|string $keep): array
    {
        $directory = $this->renderer->workDirectory('benchmark-' . $minutes);
        $start = 1_766_000_000_000;
        $pictures = intdiv($minutes * 60_000, self::EVERY_MS);
        $chunks = [];

        try {
            foreach (array_chunk(range(0, $pictures - 1), self::FRAMES_PER_CHUNK) as $number => $indexes) {
                $path = sprintf('%s/chunk-%05d.mjpeg', $directory, $number);
                $file = fopen($path, 'wb');
                assert($file !== false);
                /** @var list<array{offset: int, length: int, captureMs: int}> $manifest */
                $manifest = [];
                $offset = 0;

                foreach ($indexes as $index) {
                    $jpeg = $samples[$index % count($samples)];
                    fwrite($file, $jpeg);
                    $manifest[] = ['offset' => $offset, 'length' => strlen($jpeg), 'captureMs' => $start + 1_500 + $index * self::EVERY_MS];
                    $offset += strlen($jpeg);
                }

                fclose($file);
                $chunks[] = ['path' => $path, 'manifest' => $manifest];
            }

            $before = getrusage(1);
            $began = hrtime(true);
            $composition = $this->renderer->composeAndRun(
                $directory,
                $chunks,
                $start,
                $minutes * 60_000 - 7_000,
                [$this->projectFile('/public/img/speedpuzzling-logo.png'), $this->projectFile('/public/img/speedpuzzling-logo-square.png')],
                'Benchmark Open 2027 · Round 1',
            );
            $seconds = (hrtime(true) - $began) / 1e9;
            $after = getrusage(1);

            if ($keep !== null && is_dir($keep)) {
                copy($composition->outputPath, sprintf('%s/timelapse-benchmark-%dmin.mp4', rtrim($keep, '/'), $minutes));
            }

            $cpu = self::cpuSeconds($after) - self::cpuSeconds($before);

            return [
                sprintf('%d min', $minutes),
                (string) $composition->frames,
                sprintf('%.1f s', $composition->durationMs / 1000),
                sprintf('%.1f', $seconds),
                sprintf('%.1f', $cpu),
                sprintf('%.0f', self::usage($after, 'ru_maxrss') / 1024),
                sprintf('%.1f', (int) filesize($composition->outputPath) / 1024 / 1024),
            ];
        } finally {
            OnlineTimelapseRenderer::remove($directory);
        }
    }

    private function projectFile(string $path): string
    {
        return dirname(__DIR__, 2) . $path;
    }

    /**
     * @return list<string>
     */
    private static function samples(): array
    {
        mt_srand(20261218);
        $width = 1280;
        $height = 720;
        $mat = imagecreatetruecolor($width, $height);

        // A green cutting mat with a fine texture and its grid
        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                $shade = mt_rand(0, 16);
                imagefilledrectangle($mat, $x, $y, $x + 1, $y + 1, (int) imagecolorallocate($mat, 30 + $shade, 90 + $shade, 60 + $shade));
            }
        }

        for ($x = 0; $x < $width; $x += 64) {
            imageline($mat, $x, 0, $x, $height, (int) imagecolorallocate($mat, 120, 170, 140));
        }

        $samples = [];

        for ($sample = 0; $sample < self::SAMPLES; $sample++) {
            $frame = imagecreatetruecolor($width, $height);
            imagecopy($frame, $mat, 0, 0, 0, 0, $width, $height);
            // The "puzzle" fills up: more pieces with every sample
            $pieces = 40 + $sample * 6;
            mt_srand(7);

            for ($piece = 0; $piece < $pieces; $piece++) {
                $x = 240 + mt_rand(0, 760);
                $y = 120 + mt_rand(0, 440);
                imagefilledrectangle($frame, $x, $y, $x + 38, $y + 30, (int) imagecolorallocate($frame, mt_rand(40, 255), mt_rand(40, 255), mt_rand(40, 255)));
            }

            // Hands and the camera's own noise: a little different on every picture
            mt_srand(1000 + $sample);

            for ($dot = 0; $dot < 1500; $dot++) {
                $x = mt_rand(0, $width - 3);
                $y = mt_rand(0, $height - 3);
                $shade = mt_rand(0, 255);
                imagefilledrectangle($frame, $x, $y, $x + 2, $y + 2, (int) imagecolorallocate($frame, $shade, $shade, $shade));
            }

            imagefilledellipse($frame, 300 + ($sample * 37) % 700, 500 - ($sample * 23) % 300, 220, 160, (int) imagecolorallocate($frame, 225, 180, 150));

            ob_start();
            imagejpeg($frame, null, 70);
            $samples[] = (string) ob_get_clean();
        }

        return $samples;
    }

    private static function cpus(): string
    {
        $cpus = @file_get_contents('/sys/fs/cgroup/cpu.max');

        if (is_string($cpus) && preg_match('/^(\d+) (\d+)/', $cpus, $match) === 1) {
            return sprintf('%.1f (cgroup)', (int) $match[1] / (int) $match[2]);
        }

        return (string) (int) shell_exec('nproc 2>/dev/null');
    }
}
