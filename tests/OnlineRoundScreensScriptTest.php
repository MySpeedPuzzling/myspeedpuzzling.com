<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * The round's screens of the compete page (docs/features/online-competitions/venue-parts.md §2 "As built: screens") run
 * under node + jsdom: tests/online-round-screens-harness.mjs - "While I puzzle" (the switches' defaults and storage,
 * which device sees them, the microphone test opened and closed, nothing sent), the lobby's "96 of 150 people are
 * ready", the practice in four steps (robots in its own list only, "I tapped by mistake", the lounge; no request, no
 * storage, no state; closes on the real countdown), the window after Done (its order and content per state, Back /
 * Escape / the iOS back swipe close it, "My result" opens it again, the board and time-lapse elements lent and given
 * back) - with the texts the page renders in all six locales, none with a `%` left. One kernel for the six renders,
 * one node process.
 */
final class OnlineRoundScreensScriptTest extends KernelTestCase
{
    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];
    private const array PANELS = ['settings', 'lobby', 'practice', 'result', 'options'];

    public function testEveryScenarioOfTheHarnessPasses(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/online-round-screens-harness.mjs']);
        $process->setInput(json_encode($this->texts(), JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertGreaterThanOrEqual(20, count($results));

        foreach ($results as $scenario => $result) {
            self::assertSame('ok', $result, $scenario);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function texts(): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $twig = $container->get(Environment::class);
        $localeSwitcher = $container->get(LocaleSwitcher::class);
        $texts = [];

        foreach (self::LOCALES as $locale) {
            $request = Request::create("/{$locale}/compete/x");
            $request->setLocale($locale);
            $container->get('request_stack')->push($request);
            $localeSwitcher->setLocale($locale);

            $texts[$locale] = ['page' => $this->decode($twig->render('compete/_texts.html.twig'))];

            foreach (self::PANELS as $panel) {
                $texts[$locale][$panel] = $this->decode($twig->render("compete/panels/_{$panel}_texts.html.twig"));
            }

            $container->get('request_stack')->pop();
        }

        $localeSwitcher->reset();

        return $texts;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
