<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Chromium makes a size container (`container-type`) inside a `<fieldset>` 0 px high when something above it comes or goes in the
 * moment something inside it changes: in the registration settings all rounds were gone after a second tick. The same box in a
 * `<div>` stays (.claude/rules/frontend.md). So a new one is tried in a browser before it stands in the list here.
 *
 * Found by assets/build/containers-in-fieldsets.js, from the templates: a class put in by a script is not seen.
 */
final class ContainersInFieldsetsGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /**
     * Container | template => why it may stand in a fieldset
     */
    private const array TRIED = [
        'names-editor | admin/_puzzle_change_request_review.html.twig' => 'in a fieldset only while it is locked, and then nobody types',
        'names-editor | admin/puzzle_approval_detail.html.twig' => 'in a fieldset only while it is locked, and then nobody types',
        'names-editor | admin/puzzle_box_card.html.twig' => 'nothing above it comes or goes',
        'names-editor | admin/puzzle_box_change.html.twig' => 'above it only the mark beside "Names" changes: tried with names added, removed and put back',
        'swp-kinds | stopwatch_people/_kinds.html.twig' => 'is the fieldset itself: tried with the kind switched and people added',
    ];

    public function testASizeContainerInAFieldsetWasTried(): void
    {
        $found = self::found();

        self::assertSame([], array_values(array_diff($found, array_keys(self::TRIED))), 'Chromium can lose such a box. Make what stands around the fieldset the container (`<div>`, card), or try it in Chrome - something above it comes and goes while something inside changes - and write here why it stays');
        self::assertSame([], array_values(array_diff(array_keys(self::TRIED), $found)), 'No such container any more: take it out');
    }

    /**
     * @return list<string>
     */
    private static function found(): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, self::ROOT . '/assets/build/containers-in-fieldsets.js']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<string> $found */
        $found = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $found;
    }
}
