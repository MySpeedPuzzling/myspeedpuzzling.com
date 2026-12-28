<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A page the browser brings back whole (its back/forward cache) is loaded again, so it is never stale - but not over
 * something typed and not sent: people look a time up on another site and come back to what they wrote
 * (assets/unsaved_typing.js, pwa_lifecycle_controller.js). The same for a light page once a dark look was chosen.
 */
final class UnsavedTypingTest extends TestCase
{
    private const string FORM = '<form method="post"><textarea></textarea><input type="checkbox"></form>';

    /**
     * @param list<array{0: string, 1: string, 2?: array<string, mixed>}> $steps
     */
    #[DataProvider('providePages')]
    public function testWhichPagesAreLoadedAgain(string $html, array $steps, bool $loadedAgain, bool $persisted = true): void
    {
        $process = new Process(['node', __DIR__ . '/unsaved-typing-harness.mjs', json_encode([
            'html' => $html,
            'steps' => $steps,
            'persisted' => $persisted,
        ], JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        self::assertSame($loadedAgain ? '1' : '0', $process->getOutput());
    }

    /**
     * A light page has no dark sheet to turn with (the other way round it turns in place: KeptLookTest)
     *
     * @param array<string, mixed> $page
     */
    #[DataProvider('provideLightPages')]
    public function testALightPageFromBeforeTheChoiceIsLoadedAgain(array $page, bool $loadedAgain): void
    {
        $foot = '<a class="footer-appearance"></a>';
        $process = new Process(['node', __DIR__ . '/unsaved-typing-harness.mjs', json_encode($page + [
            'html' => $foot . self::FORM,
            'steps' => [],
            'persisted' => false,
            'type' => 'back_forward',
            'cookie' => 'msp_look=dark',
        ], JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        self::assertSame($loadedAgain ? '1' : '0', $process->getOutput());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideLightPages(): iterable
    {
        yield 'Back takes it from the cache, dark was chosen' => [[], true];
        yield 'a tab that comes in front' => [['inFront' => true, 'type' => 'navigate'], true];
        yield 'light is still chosen' => [['cookie' => 'msp_look=light'], false];
        yield 'automatic, and the device is dark' => [['cookie' => 'msp_look=auto', 'isDark' => true], true];
        yield 'automatic, and the device is light: it looks right' => [['cookie' => 'msp_look=auto'], false];
        yield 'loaded again already: never a loop' => [['type' => 'reload'], false];
        yield 'just loaded' => [['type' => 'navigate'], false];
        yield 'something is typed' => [['steps' => [['input', 'textarea']]], false];
        yield 'something is typed in the tab' => [['inFront' => true, 'steps' => [['input', 'textarea']]], false];
        yield 'a page that never turns' => [['html' => self::FORM], false];
        yield 'a page that turns by itself' => [['html' => '<meta name="theme-color" media="all"><a class="footer-appearance"></a>'], false];
        yield 'a clock runs on it' => [['inFront' => true, 'html' => '<a class="footer-appearance"></a><div data-controller="stopwatch"></div>'], false];
    }

    /**
     * @return iterable<string, array{0: string, 1: list<array{0: string, 1: string, 2?: array<string, mixed>}>, 2: bool, 3?: bool}>
     */
    public static function providePages(): iterable
    {
        yield 'nothing typed' => [self::FORM, [], true];
        yield 'an ordinary load' => [self::FORM, [], false, false];
        yield 'typed' => [self::FORM, [['input', 'textarea']], false];
        yield 'ticked or picked' => [self::FORM, [['change', '[type=checkbox]']], false];
        yield 'typed and sent' => [self::FORM, [['input', 'textarea'], ['submit', 'form']], true];
        yield 'sending failed' => [self::FORM, [['input', 'textarea'], ['submit', 'form'], ['turbo:submit-end', 'form', ['success' => false]]], false];
        yield 'sent, then typed again' => [self::FORM, [['input', 'textarea'], ['submit', 'form'], ['input', 'textarea']], false];
        yield 'the answer has mistakes to correct' => ['<form method="post"><input class="is-invalid"></form>', [], false];
        yield 'a step of a wizard asks back and marks no field' => ['<form method="post" data-wizard-step-refused-value="true"><input type="text"></form>', [], false];
        yield 'a step of a wizard as it opens' => ['<form method="post" data-wizard-step-refused-value="false"><input type="text"></form>', [], true];
        yield 'its window was closed' => [self::FORM, [['input', 'textarea'], ['remove', 'form']], true];
        yield 'a form a script sends' => ['<form><input type="text"></form>', [['input', 'input']], false];
        yield 'a search or filter' => ['<form method="GET"><input type="search"></form>', [['input', 'input']], true];
        yield 'a text field on its own' => ['<textarea></textarea>', [['input', 'textarea']], false];
        yield 'a search field on its own' => ['<input type="search">', [['input', 'input']], true];
    }
}
