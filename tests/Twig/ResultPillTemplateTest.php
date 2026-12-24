<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\OwnIconFinder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Twig\Environment;

/**
 * The shared pill of a result's attributes (docs/features/result-badges.md): each kind has one icon and its words.
 */
final class ResultPillTemplateTest extends KernelTestCase
{
    public function testEveryKindHasOneIconAndTheFirstTryIsTheTarget(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        foreach (['first_try', 'unboxed', 'relax', 'relay', 'attempts', 'team', 'photos', 'verification'] as $kind) {
            $pill = new Crawler($twig->render('_result_pill.html.twig', ['kind' => $kind, 'count' => 3, 'label' => $kind === 'team' ? 'The Corner Pieces' : null]));

            self::assertCount(1, $pill->filter('.result-pill > i.bi[aria-hidden]'), $kind);
            self::assertNotSame('', trim($pill->filter('.result-pill')->text()), $kind);
            self::assertCount($kind === 'unboxed' ? 1 : 0, OwnIconFinder::find($pill, 'unboxed'), $kind);
            self::assertCount($kind === 'first_try' ? 1 : 0, OwnIconFinder::find($pill, 'first'), $kind);
        }
    }

    /** The switches "1st try" and "Unboxed" of the forms: the pill is a part of the label, so a tap on it turns the switch */
    public function testASwitchShowsThePillOfItsResultInsideItsLabel(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        foreach ([true, false] as $checked) {
            $switch = new Crawler($twig->render('form/_choice.html.twig', ['kind' => 'switch', 'id' => 'first', 'name' => 'first', 'words' => 'Your first time', 'pill' => 'first_try', 'checked' => $checked]));

            self::assertCount(1, $switch->filter('label[for="first"] > span.result-pill-first-try'));
            self::assertCount(0, $switch->filter('label a, label button, label [data-bs-toggle], label [title]'));
            self::assertSame('1st try . Your first time', $switch->filter('label')->text());
        }

        self::assertCount(0, (new Crawler($twig->render('form/_choice.html.twig', ['id' => 'other', 'words' => 'Something else'])))->filter('.result-pill'));
    }

    /**
     * `label`, `title`, `href` … are common names: a pill that sees the page's own variables shows them (Compare's cards
     * said the player's name instead of "1st try")
     */
    public function testThePillNeverSeesTheVariablesOfThePageAroundIt(): void
    {
        $root = dirname(__DIR__, 2);
        $pills = 0;
        $open = [];

        foreach (new Finder()->files()->in($root . '/templates')->name('*.twig')->sortByName() as $file) {
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());
            preg_match_all('/_result_pill\.html\.twig.*?(?:\}\}|%\})/s', $source, $tags);
            $pills += count($tags[0]);

            foreach ($tags[0] as $tag) {
                if (preg_match('/with_context\s*[=:]\s*false|\bonly\s*-?%\}/', $tag) !== 1) {
                    $open[] = $file->getRelativePathname() . ': ' . $tag;
                }
            }
        }

        self::assertGreaterThan(30, $pills, 'The guard no longer finds the pills');
        self::assertSame([], $open, 'Add with_context = false to the include of the pill');
    }
}
