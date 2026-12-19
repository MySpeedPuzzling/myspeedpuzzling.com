<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\Transaction;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\Profiler\NodeVisitor\ProfilerNodeVisitor;
use Twig\Profiler\Profile;

/**
 * Twig in the Sentry traces, bounded (docs/features/tracing.md). The Sentry bundle's own extension (switched off in
 * config/packages/sentry.php) makes a span of every partial, block and macro: a collection of 1,000 puzzles filled the
 * SDK's 1,000 spans per transaction with 5-microsecond avatars, every query after them was missing, and Sentry refused the
 * whole transaction as too large.
 *
 * Here a transaction gets a span for each template rendered from PHP and for what took SLOW_MS or more inside it, the
 * slowest first, MAX_SPANS in all. Everything else is only counted: `twig.render_ms` (the time of the templates rendered
 * from PHP, their queries included) and `twig.templates` on the transaction itself are complete whatever was left out.
 */
final class TemplateTracingTwigExtension extends AbstractExtension implements ResetInterface
{
    public const float SLOW_MS = 5.0;

    public const int MAX_SPANS = 50;

    /**
     * What is being rendered right now, outermost first. Weak: compiled templates do not leave() after an exception, so
     * a failed render's entries are known by their profile being gone.
     *
     * @var list<\WeakReference<Profile>>
     */
    private array $open = [];

    /**
     * What was slow inside the template rendered from PHP, until that one is done
     *
     * @var list<array{start: float, end: float, name: string}>
     */
    private array $slow = [];

    private int $templates = 0;

    /** @var \WeakMap<Transaction, array{spans: int, seconds: float, templates: int}> */
    private \WeakMap $totals;

    public function __construct(
        private readonly Sentry $sentry,
        private readonly float $slowMs = self::SLOW_MS,
    ) {
        $this->totals = new \WeakMap();
    }

    /**
     * @return array<ProfilerNodeVisitor>
     */
    public function getNodeVisitors(): array
    {
        return [new ProfilerNodeVisitor(self::class)];
    }

    /**
     * Called by the compiled templates before a template, a block or a macro
     */
    public function enter(Profile $profile): void
    {
        if ($this->sentry->getTransaction()?->getSampled() !== true) {
            return;
        }

        while ($this->open !== [] && $this->open[count($this->open) - 1]->get() === null) {
            array_pop($this->open);
        }

        if ($this->open === []) {
            $this->slow = [];
            $this->templates = 0;
        }

        $this->open[] = \WeakReference::create($profile);
    }

    /**
     * Called by the compiled templates after a template, a block or a macro
     */
    public function leave(Profile $profile): void
    {
        if ($this->open === []) {
            return;
        }

        do {
            $left = array_pop($this->open);
        } while ($left !== null && $left->get() !== $profile);

        if ($left === null) {
            return;
        }

        if ($profile->isTemplate()) {
            $this->templates++;
        }

        $start = $profile->getStartTime();
        $end = microtime(true);

        if ($this->open === []) {
            $this->record(['start' => $start, 'end' => $end, 'name' => self::name($profile)]);
        } elseif (($end - $start) * 1000 >= $this->slowMs) {
            $this->slow[] = ['start' => $start, 'end' => $end, 'name' => self::name($profile)];
        }
    }

    public function reset(): void
    {
        $this->open = [];
        $this->slow = [];
        $this->templates = 0;
    }

    /**
     * @param array{start: float, end: float, name: string} $rendered a template rendered from PHP
     */
    private function record(array $rendered): void
    {
        $transaction = $this->sentry->getTransaction();
        $slow = $this->slow;
        $this->slow = [];

        if ($transaction === null) {
            return;
        }

        $totals = $this->totals[$transaction] ?? ['spans' => 0, 'seconds' => 0.0, 'templates' => 0];
        $room = self::MAX_SPANS - $totals['spans'];

        if (count($slow) >= $room) {
            usort($slow, static fn (array $a, array $b): int => $b['end'] - $b['start'] <=> $a['end'] - $a['start']);
        }

        $spans = array_slice([$rendered, ...$slow], 0, max(0, $room));

        foreach ($spans as $span) {
            // A child of the transaction, as the queries are
            $transaction->startChild(
                SpanContext::make()
                    ->setOp('view.render')
                    ->setOrigin('auto.view')
                    ->setDescription($span['name'])
                    ->setStartTimestamp($span['start'])
                    ->setEndTimestamp($span['end']),
            );
        }

        $totals['spans'] += count($spans);
        $totals['seconds'] += $rendered['end'] - $rendered['start'];
        $totals['templates'] += $this->templates;
        $this->totals[$transaction] = $totals;

        $transaction->setData([
            'twig.render_ms' => round($totals['seconds'] * 1000, 2),
            'twig.templates' => $totals['templates'],
        ]);
    }

    private static function name(Profile $profile): string
    {
        return $profile->isTemplate()
            ? $profile->getTemplate()
            : sprintf('%s::%s(%s)', $profile->getTemplate(), $profile->getType(), $profile->getName());
    }
}
