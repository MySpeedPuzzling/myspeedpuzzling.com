<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * Replacing saved results (docs/features/competitions-management/live-results.md "Replacing a saved result"): what the
 * live entry, the results desk and the participants sheet count as replacing, when they ask, and the words of the
 * question in every language - tests/results-replace-harness.mjs, run by node with the pages' own texts
 * (official_results/_replace_texts.html.twig). Every scenario must report "ok".
 */
final class ResultsReplaceScriptTest extends KernelTestCase
{
    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $switcher = self::getContainer()->get(LocaleSwitcher::class);
        $texts = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $texts[$locale] = $switcher->runWithLocale($locale, static fn (): mixed => json_decode(
                $twig->render('official_results/_replace_texts.html.twig'),
                true,
                flags: JSON_THROW_ON_ERROR,
            ));
        }

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/results-replace-harness.mjs', json_encode($texts, JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(15, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }
}
