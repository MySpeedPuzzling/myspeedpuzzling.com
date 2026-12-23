<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\OwnIconFinder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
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
}
