<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Assert;
use SpeedPuzzling\Web\Component\LadderTable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A full Times board as the browser holds it after taps on its gap row and "Show more" (LadderRowsController answers
 * with Turbo Stream actions, applied here the way Turbo applies them): the rows above the gap row, the rows below it,
 * the gap row and "Show more" as they were last rendered.
 */
final class TimesBoardOnScreen
{
    /** @var list<string> each row's outer HTML, above the gap row (all of them when there is none) */
    private array $above = [];

    /** @var list<string> */
    private array $below = [];

    private null|string $gapRow = null;
    private string $showMore;

    /** The id of the row the last answer focuses (the announcer) */
    public null|string $focusId = null;

    /** Every answer's text, for the canaries */
    public string $answers = '';

    public function __construct(Crawler $board)
    {
        foreach ($board->filter('#' . LadderTable::ROWS_ID . ' > tr') as $row) {
            $html = (string) $row->ownerDocument?->saveHTML($row);

            if ($row instanceof \DOMElement && $row->getAttribute('id') === LadderTable::GAP_ROW_ID) {
                $this->gapRow = $html;
            } elseif ($this->gapRow === null) {
                $this->above[] = $html;
            } else {
                $this->below[] = $html;
            }
        }

        $this->showMore = $board->filter('#' . LadderTable::SHOW_MORE_ID)->outerHtml();
    }

    /**
     * @param 'down'|'up'|'more' $step
     */
    public function tap(KernelBrowser $client, string $step): void
    {
        $controls = match ($step) {
            'more' => new Crawler($this->showMore, 'http://localhost/'),
            default => new Crawler('<table><tbody>' . $this->gapRow . '</tbody></table>', 'http://localhost/'),
        };
        $forms = $controls->filter('form');
        Assert::assertGreaterThan(0, $forms->count(), "Nothing to tap for {$step}");
        $form = $forms->eq($step === 'up' ? 1 : 0);
        $params = [];

        foreach ($form->filter('input[type="hidden"]') as $input) {
            assert($input instanceof \DOMElement);
            $params[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        Assert::assertSame($step, $params['step'] ?? null);
        Assert::assertNotNull($form->attr('data-turbo-stream'), 'The answer must come as a Turbo Stream');
        $client->request('GET', (string) $form->attr('action'), $params, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);
        Assert::assertSame(200, $client->getResponse()->getStatusCode());
        Assert::assertStringStartsWith('text/vnd.turbo-stream.html', (string) $client->getResponse()->headers->get('Content-Type'));

        $this->apply((string) $client->getResponse()->getContent());
    }

    /**
     * Every row of the board: the gap row's first button while there is one, then "Show more"
     */
    public function revealAll(KernelBrowser $client, int $maxTaps = 10): void
    {
        for ($tap = 0; $tap < $maxTaps; $tap++) {
            if ($this->hasGapRow()) {
                $this->tap($client, 'down');
            } elseif ($this->hasShowMore()) {
                $this->tap($client, 'more');
            } else {
                return;
            }
        }
    }

    private function apply(string $answer): void
    {
        $this->answers .= $answer;
        preg_match_all('~<turbo-stream action="([a-z]+)" target="([^"]+)">(?:<template>(.*?)</template>)?</turbo-stream>~s', $answer, $streams, PREG_SET_ORDER);
        Assert::assertNotEmpty($streams, 'No stream actions in the answer');

        foreach ($streams as $stream) {
            [, $action, $target] = $stream;
            $html = $stream[3] ?? '';

            if ($target === LadderTable::GAP_ROW_ID && in_array($action, ['before', 'after'], true)) {
                $rows = $this->rowsOf($html);
                if ($action === 'before') {
                    $this->above = [...$this->above, ...$rows];
                } else {
                    $this->below = [...$rows, ...$this->below];
                }
            } elseif ($target === LadderTable::ROWS_ID && $action === 'append') {
                if ($this->gapRow === null) {
                    $this->above = [...$this->above, ...$this->rowsOf($html)];
                } else {
                    $this->below = [...$this->below, ...$this->rowsOf($html)];
                }
            } elseif ($target === LadderTable::GAP_ROW_ID && $action === 'remove') {
                $this->above = [...$this->above, ...$this->below];
                $this->below = [];
                $this->gapRow = null;
            } elseif ($target === LadderTable::GAP_ROW_ID && $action === 'replace') {
                $this->gapRow = trim($html);
            } elseif ($target === LadderTable::SHOW_MORE_ID && $action === 'replace') {
                $this->showMore = trim($html);
            } elseif ($target === LadderTable::ANNOUNCER_ID && $action === 'update') {
                $this->focusId = (new Crawler($html))->filter('[data-controller="leaderboard-window"]')->attr('data-leaderboard-window-focus-value');
            } else {
                Assert::fail("Unexpected stream action {$action} on {$target}");
            }
        }
    }

    /**
     * @return list<string>
     */
    private function rowsOf(string $html): array
    {
        $rows = [];

        foreach ((new Crawler('<table><tbody>' . $html . '</tbody></table>'))->filter('tbody > tr') as $row) {
            $rows[] = (string) $row->ownerDocument?->saveHTML($row);
        }

        return $rows;
    }

    /**
     * @return list<int>
     */
    public function ranks(): array
    {
        return $this->table()->filter('tbody > tr:not(.lb-gap-row) .lb-rank')->each(static fn (Crawler $rank): int => (int) trim($rank->text()));
    }

    public function hasGapRow(): bool
    {
        return $this->gapRow !== null;
    }

    public function gapRowText(): string
    {
        return $this->gapRow === null ? '' : trim((new Crawler('<table><tbody>' . $this->gapRow . '</tbody></table>'))->filter('tr')->text());
    }

    /**
     * @return list<string>
     */
    public function gapButtons(): array
    {
        return $this->gapRow === null ? [] : (new Crawler('<table><tbody>' . $this->gapRow . '</tbody></table>'))->filter('button')->each(static fn (Crawler $button): string => trim($button->text()));
    }

    public function hasShowMore(): bool
    {
        return (new Crawler($this->showMore))->filter('form')->count() > 0;
    }

    public function table(): Crawler
    {
        return new Crawler('<table><tbody>' . implode('', $this->above) . ($this->gapRow ?? '') . implode('', $this->below) . '</tbody></table>');
    }
}
