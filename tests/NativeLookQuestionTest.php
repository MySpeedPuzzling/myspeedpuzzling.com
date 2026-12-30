<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * An app that hears nothing about a page's look reads it from the page's HTML (docs/features/mobile-apps/dark-mode.md "A page that says
 * nothing is asked"). The question is part of the installed apps: an element or a cookie renamed here would turn their dark
 * pages white
 */
final class NativeLookQuestionTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../templates/native/_appearance.html.twig';

    public function testBothAppsAskTheSame(): void
    {
        self::assertSame(self::androidQuestion(), self::iphoneQuestion());
    }

    #[DataProvider('providePages')]
    public function testTheAnswerIsWhatThePageSaysItself(string $value, string $behind): void
    {
        foreach (self::ask(self::element($value)) as $cookie => ['asked' => $asked, 'itself' => $itself]) {
            self::assertSame($itself . $behind, $asked, $cookie);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePages(): iterable
    {
        yield 'a page that follows the choice' => ['', ''];
        yield 'a page that stays light' => ['light', ' light'];
    }

    public function testAPageWithoutTheWordSaysSo(): void
    {
        foreach (self::ask('') as $cookie => ['asked' => $asked]) {
            self::assertSame('none', $asked, $cookie);
        }
    }

    private static function element(string $value): string
    {
        self::assertSame(1, preg_match('/<div hidden[^{]*\{\{[^}]*\}\}"><\/div>/', (string) file_get_contents(self::TEMPLATE), $found));

        return (string) preg_replace('/\{\{[^}]*\}\}/', $value, $found[0]);
    }

    private static function androidQuestion(): string
    {
        return self::textOf(__DIR__ . '/../android/app/src/main/kotlin/com/myspeedpuzzling/app/Look.kt', '/const val QUESTION = (.+?)\n\n/s');
    }

    private static function iphoneQuestion(): string
    {
        return self::textOf(__DIR__ . '/../ios/MySpeedPuzzling/Look.swift', '/static let question = (.+?)\n\n/s');
    }

    /** A text written in several parts, "…" + "…" */
    private static function textOf(string $file, string $pattern): string
    {
        self::assertSame(1, preg_match($pattern, (string) file_get_contents($file), $found), $file);
        self::assertGreaterThan(0, preg_match_all('/"([^"]*)"/', $found[1], $parts));

        return implode('', $parts[1]);
    }

    /**
     * @return array<string, array{asked: string, itself: string}>
     */
    private static function ask(string $element): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-look-question-harness.mjs']);
        $process->setInput(json_encode(['question' => self::androidQuestion(), 'element' => $element], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();
        /** @var array<string, array{asked: string, itself: string}> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(7, $answers);

        return $answers;
    }
}
