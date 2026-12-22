<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/puzzle-approvals.md "Turning the picture" - the real controller of the turn buttons in "Suggest a change"
 * (assets/controllers/picture_turn_controller.js, real Stimulus) in jsdom (tests/picture-turn-harness.mjs): what the
 * form posts and what the preview shows.
 */
final class PictureTurnScriptTest extends TestCase
{
    public function testTheButtonsTurnThePreviewAndTheFormGetsTheDegrees(): void
    {
        ['turns' => $facts, 'circle' => $circle] = $this->scenarios(['turns', 'circle']);

        $untouched = ['degrees' => '', 'transform' => '', 'turned' => false, 'hint' => true];
        self::assertSame($untouched, $facts['start']);
        self::assertSame(['degrees' => '90', 'transform' => 'rotate(90deg)', 'turned' => true, 'hint' => false], $facts['right']);
        self::assertSame($untouched, $facts['back']);
        self::assertSame(['degrees' => '270', 'transform' => 'rotate(-90deg)', 'turned' => true, 'hint' => false], $facts['left']);

        // All the way round proposes nothing - and the preview does not spin back
        self::assertSame(['degrees' => '270', 'transform' => 'rotate(270deg)', 'turned' => true, 'hint' => false], $circle['threeQuarters']);
        self::assertSame(['degrees' => '', 'transform' => 'rotate(360deg)', 'turned' => false, 'hint' => true], $circle['full']);
    }

    public function testARefusedFormComesBackTurned(): void
    {
        ['refused' => $facts] = $this->scenarios(['refused']);

        self::assertSame(['degrees' => '270', 'transform' => 'rotate(270deg)', 'turned' => true, 'hint' => false], $facts['start']);
        self::assertSame(['degrees' => '', 'transform' => 'rotate(360deg)', 'turned' => false, 'hint' => true], $facts['right']);
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/picture-turn-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }
}
