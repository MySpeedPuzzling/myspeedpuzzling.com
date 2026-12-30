<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * One puzzle's times as the browser holds them after taps on the gap row, "Show more" and "Show all" (PuzzleTimesRowsController):
 * the forms are sent as they stand and the Turbo Streams applied to the page, a row that is already there dropped first
 * (times_board_controller.js).
 */
final class PuzzleTimesOnScreen
{
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    private HTMLDocument $page;

    /** Every answer's text, for the canaries */
    public string $answers = '';

    public function __construct(Crawler $times)
    {
        $this->page = self::parse('<body>' . $times->outerHtml() . '</body>');
    }

    /**
     * The canaries: what a tap brings when only the first row is on screen - up to 100 rows, and the unfinished ones after the last
     *
     * @param 'solo'|'duo'|'group' $category
     */
    public static function rowsAfterTheFirst(KernelBrowser $client, string $puzzleId, string $category = 'solo'): string
    {
        $client->request(
            'GET',
            "/en/puzzle/{$puzzleId}/times-rows/{$category}",
            ['step' => 'more', 'limit' => 1, 'total' => 1000, 'list' => '0123abcd'],
            server: ['HTTP_ACCEPT' => self::STREAM],
        );
        Assert::assertContains($client->getResponse()->getStatusCode(), [200, 204]);

        return (string) $client->getResponse()->getContent();
    }

    /**
     * @param 'down'|'up'|'more'|'all' $step
     */
    public function tap(KernelBrowser $client, string $step): void
    {
        $button = match ($step) {
            'down', 'up' => $this->page->querySelector('.lb-gap-row input[name="step"][value="' . $step . '"]'),
            default => $this->page->querySelector('.show-more button[type="submit"][name="step"][value="' . $step . '"]'),
        };
        Assert::assertNotNull($button, "Nothing to tap for {$step}");
        $form = $button->closest('form');
        Assert::assertNotNull($form);
        Assert::assertTrue($form->hasAttribute('data-turbo-stream'));
        $params = ['step' => $step];

        foreach ($form->querySelectorAll('input[type="hidden"]') as $input) {
            $params[(string) $input->getAttribute('name')] = (string) $input->getAttribute('value');
        }

        $client->request('GET', (string) $form->getAttribute('action'), $params, server: ['HTTP_ACCEPT' => self::STREAM]);
        Assert::assertSame(200, $client->getResponse()->getStatusCode());
        Assert::assertStringStartsWith('text/vnd.turbo-stream.html', (string) $client->getResponse()->headers->get('Content-Type'));

        $this->apply((string) $client->getResponse()->getContent());
    }

    /**
     * @return list<string> each row's HTML, the gap row left out
     */
    public function rows(): array
    {
        return $this->each('#puzzle-times > tbody > tr:not(.lb-gap-row)', fn (Element $row): string => trim((string) preg_replace('/\s+/', ' ', $this->page->saveHtml($row))));
    }

    /**
     * @return list<string> the ids of the rows
     */
    public function rowIds(): array
    {
        return $this->each('#puzzle-times > tbody > tr[id^="leaderboard-row-"]', static fn (Element $row): string => (string) $row->getAttribute('id'));
    }

    /**
     * @return list<int>
     */
    public function ranks(): array
    {
        return $this->each('#puzzle-times > tbody > tr[id^="leaderboard-row-"] > .times-place', static fn (Element $place): int => (int) str_replace([',', "\u{a0}"], '', trim((string) $place->textContent)));
    }

    /**
     * What stands in place of the gap and under the list, in words
     *
     * @return list<string>
     */
    public function controls(): array
    {
        return $this->each('.lb-gap-button, .lb-gap-count, .show-more-button, [data-show-more-count], .show-more-all', static fn (Element $part): string => trim((string) preg_replace('/\s+/', ' ', (string) $part->textContent)));
    }

    public function keptRows(): null|string
    {
        $kept = $this->each('[data-kept-rows]', static fn (Element $element): string => (string) $element->getAttribute('data-kept-rows'));
        Assert::assertLessThan(2, count($kept), 'One list says one thing');

        return $kept[0] ?? null;
    }

    /** The row the last tap on the gap row moved the focus to, and what a screen reader heard */
    public function announced(string $what): null|string
    {
        return $this->page->querySelector('[data-controller="leaderboard-window"]')?->getAttribute("data-leaderboard-window-{$what}-value");
    }

    private function apply(string $answer): void
    {
        $this->answers .= $answer;
        $streams = self::parse('<body>' . $answer . '</body>')->querySelectorAll('turbo-stream');
        Assert::assertGreaterThan(0, $streams->length, 'No stream actions in the answer');

        foreach ($streams as $stream) {
            $action = (string) $stream->getAttribute('action');
            $target = $this->page->getElementById((string) $stream->getAttribute('target'));

            // Turbo leaves an action out whose target is not there
            if ($target === null) {
                continue;
            }

            // Read the way the browser does it: rows are rows only inside a table's body
            $place = in_array($action, ['before', 'after', 'replace'], true) ? $target->parentElement : $target;
            Assert::assertNotNull($place);
            $came = $this->page->createElement($place->localName);
            $came->innerHTML = $stream->querySelector('template')->innerHTML ?? '';
            $new = [];

            foreach ([...$came->childNodes] as $node) {
                if ($node instanceof Element && in_array($action, ['before', 'after', 'append'], true) && $node->id !== '' && $this->page->getElementById($node->id) !== null) {
                    continue;
                }

                $new[] = $node;
            }

            match ($action) {
                'before' => $target->before(...$new),
                'after' => $target->after(...$new),
                'append' => $target->append(...$new),
                'replace' => $target->replaceWith(...$new),
                'update' => $target->replaceChildren(...$new),
                'remove' => $target->remove(),
                default => Assert::fail("Unexpected stream action {$action}"),
            };
        }
    }

    /**
     * @template T
     * @param callable(Element): T $read
     * @return list<T>
     */
    private function each(string $selector, callable $read): array
    {
        $all = [];

        foreach ($this->page->querySelectorAll($selector) as $element) {
            $all[] = $read($element);
        }

        return $all;
    }

    private static function parse(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><head><meta charset="utf-8"></head>' . $html . '</html>', LIBXML_NOERROR);
    }
}
