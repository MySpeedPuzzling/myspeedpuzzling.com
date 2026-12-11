<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/mobile-apps/polish.md "Hover on touch": the build's PostCSS step (assets/build/postcss-hover-only.js,
 * webpack.config.js) moves every `:hover` rule into `@media (hover: hover)` - a tap on a touch screen left hover stuck
 * (event titles turned red while scrolling, Android tester 2026-12-09). Run on small stylesheets in node
 * (tests/postcss-hover-only-harness.mjs).
 */
final class PostcssHoverOnlyScriptTest extends TestCase
{
    public function testAHoverRuleAppliesOnlyWhereSomethingHovers(): void
    {
        $css = $this->css();

        self::assertSame('.a{color:red}@media (hover: hover){.a:hover{color:blue}}', $css['plain']);
        // A desktop-only rule keeps its own query around the new one
        self::assertSame('@media (min-width:992px){@media (hover: hover){.nav .dropdown:hover>.dropdown-menu{display:block}}}', $css['nested']);
    }

    public function testASelectorListKeepsItsOtherHalvesWhereTheyWere(): void
    {
        $css = $this->css();

        self::assertSame('a:focus{color:blue}@media (hover: hover){a:hover{color:blue}}', $css['list']);
        // Same cascade order: the hover half comes right after the rest of its list, before any later rule
        self::assertSame('.e{color:red}.e.active{color:blue}@media (hover: hover){.e:hover{color:blue}}.e.later{color:green}', $css['order']);
    }

    public function testWhatChoseOnPurposeIsLeftAlone(): void
    {
        $css = $this->css();

        self::assertSame('@media (hover:hover) and (pointer:fine){.b:hover{color:blue}}@media (any-hover:hover){.c:hover{color:blue}}', $css['guarded']);
        self::assertSame('.d:hover{opacity:1}', $css['optOut']);
        self::assertSame('@keyframes k{from{opacity:0}to{opacity:1}}', $css['keyframes']);
        // Nothing hovers on touch, so :not(:hover) matches there all the time - it must stay as written
        self::assertSame('.f:not(:hover){opacity:.5}.g:focus-visible{outline:1px}', $css['notHover']);
    }

    /**
     * @return array<string, string>
     */
    private function css(): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/postcss-hover-only-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, string> $css */
        $css = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $css;
    }
}
