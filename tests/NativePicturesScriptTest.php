<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/mobile-apps/share-studio.md: the real assets/native_pictures.js hands pictures to an app in parts, in jsdom
 * (tests/native-pictures-harness.mjs).
 */
final class NativePicturesScriptTest extends TestCase
{
    /** @var null|array<string, array{value?: mixed, error?: string, asked: int, parts: int, largest: int, kept: int, left: int, urls: list<string>}> */
    private static null|array $facts = null;

    public function testPicturesArriveWholeOnePartAfterAnother(): void
    {
        $facts = self::facts('parts');
        self::assertSame([['image/jpeg', true], ['image/png', true]], $facts['value'] ?? null);
        self::assertSame(4, $facts['parts'], 'a megabyte in three parts, the label in one');
        self::assertSame(524_288, $facts['largest'], 'a message stays small');
        self::assertSame([1, 0], [$facts['kept'], $facts['left']], 'the next part only after the answer, and nothing stays in memory');
        self::assertSame(['https://msp.test/en/result/1/picture'], $facts['urls'], 'the shells drop a message without its page');
    }

    public function testARefusalOrSilenceIsSaid(): void
    {
        self::assertSame('The app does not take the picture (refused)', self::facts('refused')['error'] ?? null);
        self::assertSame(2, self::facts('refused')['parts'], 'nothing more is sent');
        self::assertSame('The app did not answer picture-share picture', self::facts('silent')['error'] ?? null, 'a silent app can still be asked what it can do');
    }

    public function testNothingMoreIsSentFromAPageThatWasLeft(): void
    {
        $facts = self::facts('left');
        self::assertArrayHasKey('value', $facts);
        self::assertNull($facts['value']);
        self::assertSame([1, 0], [$facts['parts'], $facts['asked']]);
    }

    public function testOnlyAnAppThatSaysSoIsAsked(): void
    {
        self::assertSame(['saves' => false, 'stories' => true], self::facts('can')['value'] ?? null);
        self::assertSame([[false, []], 0, []], [self::facts('old')['value'] ?? null, self::facts('old')['kept'], self::facts('old')['urls']], 'an app before 1.2.0 hears nothing of it');
        self::assertSame([false], self::facts('web')['value'] ?? null);
    }

    /**
     * @return array{value?: mixed, error?: string, asked: int, parts: int, largest: int, kept: int, left: int, urls: list<string>}
     */
    private static function facts(string $name): array
    {
        if (self::$facts === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertNotNull($node, 'Node.js is needed for the script tests');
            $process = new Process([$node, __DIR__ . '/native-pictures-harness.mjs'], timeout: 60);
            $process->mustRun();
            /** @var array<string, array{value?: mixed, error?: string, asked: int, parts: int, largest: int, kept: int, left: int, urls: list<string>}> $facts */
            $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$facts = $facts;
        }

        return self::$facts[$name];
    }
}
