<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real controller of "Copy link" (assets/controllers/copy_link_controller.js, real Stimulus) in jsdom on a virtual
 * clock (tests/copy-link-harness.mjs): the button says "Link copied" for 2.5 seconds and then always its own words and
 * sign again.
 */
final class CopyLinkScriptTest extends TestCase
{
    private const string WITH_WORDS = '<i class="bi bi-copy"></i><span>Copy link</span>';
    private const string SIGN_ONLY = '<i class="bi bi-link-45deg"></i>';

    public function testTheButtonAlwaysGetsItsOwnWordsBack(): void
    {
        $facts = $this->scenarios(['once', 'twice', 'sign', 'cached', 'left', 'refused']);

        self::assertSame([
            'written' => ['https://example.test/a?b=1&c=2'],
            'said' => 'Link copied',
            'before' => 'Link copied',
            'after' => self::WITH_WORDS,
        ], $facts['once']);
        self::assertSame(
            ['copies' => 2, 'said' => 'Link copied', 'after' => self::WITH_WORDS, 'pending' => 0],
            $facts['twice'],
            'A second click within the moment',
        );
        self::assertSame(['said' => 'Link copied', 'after' => self::SIGN_ONLY], $facts['sign']);
        self::assertSame(['kept' => self::WITH_WORDS, 'pending' => 0], $facts['cached'], 'The page Turbo keeps for Back');
        self::assertSame(['kept' => self::WITH_WORDS, 'pending' => 0], $facts['left'], 'The page left in between');
        self::assertSame(
            ['hidden' => false, 'focused' => true, 'selected' => 30, 'length' => 30, 'button' => self::WITH_WORDS],
            $facts['refused'],
        );
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/copy-link-harness.mjs']);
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
