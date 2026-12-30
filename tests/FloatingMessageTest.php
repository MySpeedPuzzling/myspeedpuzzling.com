<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * The one floating message (templates/_floating_message.html.twig, DESIGN.md "The Message Rule"): every type a page hands
 * over has a look, trouble is read out at once, one action at most, and the script keeps it long enough to be read.
 */
final class FloatingMessageTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, null|string}>
     */
    public static function types(): iterable
    {
        yield 'success' => ['success', 'done', null];
        yield 'info' => ['info', 'info', null];
        yield 'warning' => ['warning', 'trouble', 'alert'];
        yield 'danger' => ['danger', 'trouble', 'alert'];
        yield 'primary' => ['primary', 'done', null];
        yield 'error' => ['error', 'trouble', 'alert'];
    }

    #[DataProvider('types')]
    public function testEveryTypeHasItsLook(string $type, string $kind, null|string $role): void
    {
        $message = $this->message(['message' => 'Tom & <b>Jerry</b>', 'type' => $type]);

        self::assertSame($kind, $message->attr('data-kind'));
        self::assertSame($role, $message->attr('role'), 'Results are read by the container (role="status"), trouble at once');
        self::assertSame('Tom & <b>Jerry</b>', $message->filter('[data-floating-message-text]')->text());
        self::assertCount(1, $message->filter('.floating-message-icon'));
        self::assertCount(0, $message->filter('[data-floating-message-action]'));
        self::assertSame('Close', $message->filter('button.floating-message-close')->attr('aria-label'));
    }

    public function testATypeWrittenInATemplateIsKnown(): void
    {
        $known = array_column(iterator_to_array(self::types(), false), 0);
        $unknown = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../templates')->name('*.twig')->contains('_toast_stream.html.twig') as $file) {
            preg_match_all("~_toast_stream\.html\.twig', \{[^}]*?\btype: [^,}]*~", $file->getContents(), $includes);

            foreach ($includes[0] as $include) {
                preg_match_all("~'([a-z]+)'~", explode('type:', $include, 2)[1], $types);
                $unknown = [...$unknown, ...array_diff($types[1], $known)];
            }
        }

        self::assertSame([], $unknown);
    }

    public function testTheLinkIsTheOneAction(): void
    {
        $link = $this->message(['message' => 'Saved', 'link_url' => '/en/collection', 'link_label' => 'Open', 'link_frame' => 'modal-frame'])->filter('[data-floating-message-action] a');

        self::assertCount(1, $link);
        self::assertSame('Open', $link->text());
        self::assertSame('modal-frame', $link->attr('data-turbo-frame'));
        self::assertCount(1, $link->closest('.floating-message')?->filter('[data-floating-message-action] + .floating-message-close') ?? [], 'The × comes after the action');
    }

    public function testItStaysLongEnoughAndOneAtATime(): void
    {
        $kinds = implode('', array_map(fn (string $type): string => $this->message(['message' => '', 'type' => $type])->outerHtml(), ['success', 'info', 'danger']));

        $page = (string) file_get_contents(__DIR__ . '/../templates/base.html.twig');
        self::assertSame(1, preg_match('~id="toast-container"[^>]*? data-action="([^"]+)"~', $page, $actions));

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/floating-message-harness.mjs', $actions[1]]);
        $process->setInput($kinds);
        $process->mustRun();

        self::assertSame([
            'kinds' => [
                'success' => ['done: <b>Puzzle</b>'],
                'info' => ['info: <b>Puzzle</b>'],
                'warning' => ['trouble: <b>Puzzle</b>'],
                'danger' => ['trouble: <b>Puzzle</b>'],
                'error' => ['trouble: <b>Puzzle</b>'],
                'none' => ['done: <b>Puzzle</b>'],
            ],
            // 6 s and 10 s, then the fade
            'short' => 6250,
            'withAction' => 10250,
            'drawn' => [['done: Left the line-up'], 10250],
            'focused' => ['done: Moved'],
            'afterFocus' => 10250,
            'used' => [],
            'swiped' => [],
            'pressed' => ['done: Saved'],
            'afterPress' => 6250,
            // Without an action, with one, its ×, words marked, the × on one without an action,
            // on a page of an online event
            'tapped' => [[], ['done: Moved'], [], ['done: Saved'], [], ['done: Saved']],
            'focusAfter' => ['field', 0, 'first', 0],
            'longer' => [10250, 10250],
            'withPage' => [[], ['done: Saved'], ['done: Not moved']],
            'newer' => ['done: second'],
            'sameAnswer' => [['done: Saved'], ['done: Not moved']],
            'undoes' => [['done: Off wishlist'], [], ['done: On wishlist']],
            'refused' => [[true, ['trouble: Not undone']], [false, []], [false, []], [false, []]],
            'dialog' => ['dialog, fades in', 'page, still', ['done: Saved']],
            'afterDialog' => 6250,
            // Before the menu, opened, a minute later (still there), closed (the same element)
            'under' => [false, true, 1, true, false, true],
            'afterMenu' => 4250,
            'underSheet' => true,
            'afterSheet' => 9250,
            'intoWindow' => [false, true, false, ['done: Off wishlist']],
            'question' => ['page, fades in', true, 'page, fades in', false],
            // 8 px above the upper edge of the buttons; where nothing is in the way it does not move
            'overFeet' => [
                'foot' => '110px',
                'endOfTheForm' => '98px',
                'filters' => '64px',
                'dialog' => '64px',
                'keyboard' => '446px',
                'keyboardLater' => '110px, then 446px',
                'higherUp' => 'at rest',
                'beside' => 'at rest',
                'page' => 'at rest',
                'closed' => 'at rest',
                'noRoom' => 'at rest',
                'onlineEvent' => 'at rest',
            ],
            'left' => [],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Whatever opens after the message lies over it - which every kind of sheet has to say to the script. The styles name
     * them already (the mixin sheet-behind-the-menu, BottomSheetEdgeTest).
     */
    public function testTheMessageKnowsEverySheet(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../assets/controllers/toast_controller.js');
        self::assertSame(1, preg_match('~const LAYERS = \[(.*?)\]\.join~s', $script, $layers));
        $known = $layers[1] . ' .action-list'; // a .dropdown-menu of its own look
        $unknown = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../assets/styles')->name('*.scss') as $file) {
            preg_match_all("~@include sheet-behind-the-menu\('(\.[a-z-]+)~", $file->getContents(), $sheets);
            $unknown = [...$unknown, ...array_filter($sheets[1], static fn (string $sheet): bool => str_contains($known, $sheet) === false)];
        }

        self::assertSame([], $unknown);
    }

    /**
     * A message lies above the buttons of an open window and never moves back down: one that comes before its window closes would
     * stay in the middle of the page.
     */
    public function testAWindowClosesBeforeTheMessageComes(): void
    {
        $tooEarly = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../templates')->name('*.twig')->contains('_modal_close_stream.html.twig') as $file) {
            $source = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());
            $message = strpos($source, '_toast_stream.html.twig');

            if ($message !== false && $message < (int) strpos($source, '_modal_close_stream.html.twig')) {
                $tooEarly[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $tooEarly);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function message(array $parameters): Crawler
    {
        $html = self::getContainer()->get(Environment::class)->render('_toast_stream.html.twig', $parameters);
        self::assertStringContainsString('<turbo-stream action="append" target="toast-container">', $html);

        return new Crawler($html)->filter('.floating-message');
    }
}
