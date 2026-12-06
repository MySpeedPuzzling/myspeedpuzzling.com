<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * In the apps, the add form that comes back after a saved time - Back from the recap, a re-tap of the Add tab - starts
 * at the top, not where Turbo's restore visit put it (the old form's offset at Save); every other load keeps its place
 * (assets/native_add_form_scroll.js in jsdom, tests/native-add-form-scroll-harness.mjs).
 */
final class NativeAddFormScrollScriptTest extends TestCase
{
    public function testTheFormAfterASaveStartsAtTheTop(): void
    {
        // Save → the recap (no form) → Back / re-tap → the fresh form
        $facts = $this->scenario(['steps' => [['load', 'form'], ['submit', true], ['load', 'recap'], ['load', 'form']]]);

        self::assertSame([[0, 0]], $facts['scrolls']);
        self::assertNull($facts['error']);
    }

    public function testOnlyTheFirstFormAfterASave(): void
    {
        $facts = $this->scenario(['steps' => [['load', 'form'], ['submit', true], ['load', 'recap'], ['load', 'form'], ['scroll', null], ['load', 'recap'], ['load', 'form']]]);

        self::assertSame([[0, 0], 'player'], $facts['scrolls'], 'a later Back to the form keeps the place the player left it');
    }

    public function testARefusedSaveKeepsThePlace(): void
    {
        // 422: the form comes back with its errors where the player was
        $facts = $this->scenario(['steps' => [['load', 'form'], ['submit', false], ['load', 'form']]]);

        self::assertSame([], $facts['scrolls']);
    }

    public function testOtherFormsAndPagesKeepTheirPlace(): void
    {
        $facts = $this->scenario(['steps' => [['load', 'other'], ['submit', true], ['load', 'recap'], ['load', 'form']]]);

        self::assertSame([], $facts['scrolls']);
    }

    public function testOnlyTheAddPagesForm(): void
    {
        // An edit saved (the edit page, the edit modal, My data's row form share the time form): no mark, and an edit
        // form shown after a saved add keeps its place too
        $editSaved = $this->scenario(['steps' => [['load', 'edit'], ['submit', true], ['load', 'recap'], ['load', 'form']]]);
        self::assertSame([], $editSaved['scrolls']);

        $editAfterAdd = $this->scenario(['steps' => [['load', 'form'], ['submit', true], ['load', 'edit']]]);
        self::assertSame([], $editAfterAdd['scrolls']);
    }

    public function testWithoutStorageNothingBreaks(): void
    {
        $denied = $this->scenario(['storageThrows' => true, 'steps' => [['load', 'form'], ['submit', true], ['load', 'form']]]);
        self::assertNull($denied['error']);
        self::assertSame([], $denied['scrolls']);

        $full = $this->scenario(['storageWriteThrows' => true, 'steps' => [['load', 'form'], ['submit', true], ['load', 'form']]]);
        self::assertNull($full['error']);
        self::assertSame([], $full['scrolls']);
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array{scrolls: list<mixed>, error: null|string}
     */
    private function scenario(array $scenario): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-add-form-scroll-harness.mjs']);
        $process->setInput(json_encode([$scenario], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array{scrolls: list<mixed>, error: null|string}> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);

        return $results[0];
    }
}
