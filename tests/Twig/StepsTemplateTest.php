<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Steps with numbers (docs/design-system/progress.md): done, where you are and what waits are told by a sign or words,
 * never by the colour alone.
 */
final class StepsTemplateTest extends KernelTestCase
{
    public function testAStepSaysWhatItIsWithoutItsColour(): void
    {
        $steps = $this->steps();

        self::assertCount(1, $steps->eq(0)->filter('.bi-check-lg'), 'A step that is done has a tick');
        self::assertSame(['2', '3', '4'], $steps->slice(1)->filter('.step-row__mark')->each(static fn (Crawler $mark): string => trim($mark->text())));

        self::assertSame('step', $steps->eq(2)->filter('a')->attr('aria-current'));
        self::assertCount(1, $this->page()->filter('[aria-current]'));

        self::assertSame('2 waiting', trim($steps->eq(1)->filter('.step-row__waiting')->text()));
        self::assertSame('Check, 2 waiting', $steps->eq(1)->filter('a')->attr('aria-label'));
    }

    public function testAStepThatCanNotBeOpenedIsNoLink(): void
    {
        $last = $this->steps()->eq(3);

        self::assertCount(0, $last->filter('a'));
        self::assertStringContainsString('is-closed', (string) $last->attr('class'));
        self::assertSame('Add', $last->filter('[role="img"]')->attr('aria-label'));
    }

    public function testTheWordsStandInALineBelowWhenTheyDoNotFitUnderTheCircle(): void
    {
        $page = $this->page(true);

        self::assertCount(0, $page->filter('.step-row__waiting'));
        self::assertSame(['/check'], $page->filter('.step-row__waits a')->each(static fn (Crawler $link): null|string => $link->attr('href')));
        self::assertSame('Check: 2 waiting', trim($page->filter('.step-row__waits a')->text()));
    }

    public function testAWizardHasNoLinksButStillShowsWhichStepsAreAhead(): void
    {
        $page = new Crawler(self::getContainer()->get(Environment::class)->render('event_wizard/_steps.html.twig', [
            'items' => [
                ['label' => 'Basics', 'url' => '/basics', 'done' => true],
                ['label' => 'Extras', 'url' => '/extras', 'done' => false],
                ['label' => 'Puzzles', 'url' => '/puzzles', 'done' => false],
                ['label' => 'Review', 'url' => null, 'done' => false],
            ],
            'position' => 3,
            'hook' => 'event-wizard',
            'part' => 'progress',
        ]));
        $steps = $page->filter('.step-row__step');

        self::assertCount(0, $page->filter('a'), 'A tap beside a field would throw away what was typed');
        self::assertSame([false, false, false, true], $steps->each(static fn (Crawler $step): bool => str_contains((string) $step->attr('class'), 'is-closed')));
        self::assertSame('Step 2 of 4, Extras, later', $steps->eq(1)->filter('[role="img"]')->attr('aria-label'));
    }

    private function steps(): Crawler
    {
        return $this->page()->filter('.step-row__step');
    }

    private function page(bool $below = false): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('_steps.html.twig', [
            'items' => [
                ['label' => 'File', 'url' => '/file', 'done' => true],
                ['label' => 'Check', 'spoken' => 'Check, 2 waiting', 'url' => '/check', 'open' => true, 'waiting' => '2 waiting'],
                ['label' => 'People', 'url' => '/people', 'current' => true],
                ['label' => 'Add', 'url' => null],
            ],
            'title' => 'People',
            'side' => 'Step 3 of 4',
            'waits_below' => $below,
        ]));
    }
}
