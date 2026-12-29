<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

/**
 * puzzle_card() is the one place that makes a tap on a puzzle open its card (docs/features/puzzle-card.md "The tap")
 */
final class PuzzleCardTwigExtensionTest extends KernelTestCase
{
    public function testItPrintsTheAddressAndWhatTheRowKnows(): void
    {
        $this->onPage('player_results');

        // A guest has no box
        self::assertSame(
            ' data-opens-puzzle-card="/en/puzzle-card/' . PuzzleFixture::PUZZLE_500_01 . '" data-card-name="Cat &quot;&lt;b&gt;&quot;" data-card-facts="500' . "\u{a0}" . 'pieces · Trefl &amp; Co"',
            $this->render('{{ puzzle_card(id, "Cat \"<b>\"", 500, "Trefl & Co") }}'),
        );
        self::assertStringEndsWith(' data-card-facts="99' . "\u{a0}" . 'pieces"', $this->render('{{ puzzle_card(id, "No brand", 99, null) }}'));
    }

    public function testThePagesOfOnlineEventsAndEmailsGetNothing(): void
    {
        self::assertSame('', $this->render('{{ puzzle_card(id, "Cat", 500, null) }}'), 'No page, so an e-mail');

        $this->onPage('online_watch');
        self::assertSame('', $this->render('{{ puzzle_card(id, "Cat", 500, null) }}'), 'They stay as they are until March 2027 (docs/TODO.md)');
    }

    public function testTheLinesOfAListAreTheViewers(): void
    {
        $lines = '{% set lines = puzzle_card_lines(ids) %}{{ lines|keys|join(",") }}';
        $ids = [PuzzleFixture::PUZZLE_500_01, null, PuzzleFixture::PUZZLE_500_01];
        $this->onPage('xp_history');
        $twig = self::getContainer()->get(Environment::class);

        self::assertSame('', $twig->createTemplate($lines)->render(['ids' => $ids]), 'A guest has none');

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);

        self::assertSame(PuzzleFixture::PUZZLE_500_01, $twig->createTemplate($lines)->render(['ids' => $ids]));
        self::assertSame('', $twig->createTemplate($lines)->render(['ids' => [null]]));
    }

    public function testNoTemplateWritesTheAttributeByHand(): void
    {
        $uses = 0;

        foreach (Finder::create()->files()->in(__DIR__ . '/../../templates')->name('*.twig') as $file) {
            self::assertStringNotContainsString('data-opens-puzzle-card=', $file->getContents(), $file->getRelativePathname());
            $uses += substr_count($file->getContents(), ' puzzle_card(');
        }

        self::assertGreaterThanOrEqual(2, $uses);
    }

    private function onPage(string $route): void
    {
        self::getContainer()->get(RouterInterface::class)->getContext()->setParameter('_locale', 'en');
        $request = Request::create('/');
        $request->setLocale('en');
        $request->attributes->set('_canonical_route', $route);
        self::getContainer()->get(RequestStack::class)->push($request);
    }

    private function render(string $template): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate($template)->render(['id' => PuzzleFixture::PUZZLE_500_01]);
    }
}
