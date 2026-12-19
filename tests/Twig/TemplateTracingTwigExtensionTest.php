<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Sentry\Tracing\Span;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use SpeedPuzzling\Web\Twig\TemplateTracingTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

/**
 * A page of any size stays a handful of spans, and the time it took to render is never lost (docs/features/tracing.md)
 */
final class TemplateTracingTwigExtensionTest extends TestCase
{
    private const array TEMPLATES = [
        'page.html.twig' => '{% for i in 1..2000 %}{{ include("_avatar.html.twig") }}{% endfor %}',
        '_avatar.html.twig' => '{% block face %}x{% endblock %}',
        'slow.html.twig' => '{{ include("_avatar.html.twig") }}{{ include("_slow.html.twig") }}',
        '_slow.html.twig' => '{{ wait(20) }}',
        'broken.html.twig' => '{{ include("_broken.html.twig") }}',
        '_broken.html.twig' => '{{ fail() }}',
    ];

    protected function tearDown(): void
    {
        TracedSentry::endAll();
        parent::tearDown();
    }

    public function testThousandsOfFastPartialsAreOneSpanAndACount(): void
    {
        $sentry = new TracedSentry();
        // Far above SLOW_MS: a busy machine must not make a partial slow
        self::twig($sentry, 10_000.0)->render('page.html.twig');

        self::assertSame(['page.html.twig'], self::names($sentry));
        self::assertSame(2001, $sentry->transaction->getData('twig.templates'));
    }

    public function testASlowPartialIsASpanWithItsOwnTime(): void
    {
        $sentry = new TracedSentry();
        self::twig($sentry, 15.0)->render('slow.html.twig');

        self::assertSame(['slow.html.twig', '_slow.html.twig'], self::names($sentry));
        [$page, $partial] = $sentry->finishedSpans();
        self::assertSame('view.render', $partial->getOp());
        self::assertGreaterThanOrEqual(0.019, $partial->getEndTimestamp() - $partial->getStartTimestamp());
        self::assertLessThanOrEqual($partial->getStartTimestamp(), $page->getStartTimestamp());
        self::assertGreaterThanOrEqual(19.0, $sentry->transaction->getData('twig.render_ms'));
        self::assertStringContainsString('"twig.render_ms"', $sentry->serialized());
    }

    /**
     * On a machine in trouble everything is slow: the limit holds, and the slowest are kept
     */
    public function testTheSpansOfATransactionAreLimitedWhateverIsSlow(): void
    {
        $sentry = new TracedSentry();
        $twig = self::twig($sentry, 0.0);
        $twig->render('page.html.twig');

        self::assertCount(TemplateTracingTwigExtension::MAX_SPANS, $sentry->finishedSpans());
        self::assertSame('page.html.twig', self::names($sentry)[0]);

        $sentry = new TracedSentry();
        $twig = self::twig($sentry, 0.0);

        for ($i = 0; $i < 60; $i++) {
            $twig->render('_avatar.html.twig');
        }

        self::assertCount(TemplateTracingTwigExtension::MAX_SPANS, $sentry->finishedSpans());
        self::assertSame(60, $sentry->transaction->getData('twig.templates'), 'Counted past the limit');
    }

    public function testARenderAfterAFailedOneIsAgainTheOutermost(): void
    {
        $sentry = new TracedSentry();
        $twig = self::twig($sentry, 1000.0);

        try {
            $twig->render('broken.html.twig');
            self::fail('Expected the template\'s failure');
        } catch (\Throwable) {
        }

        // The error page of the same request
        $twig->render('_avatar.html.twig');

        self::assertSame(['_avatar.html.twig'], self::names($sentry));
        self::assertSame(1, $sentry->transaction->getData('twig.templates'));
    }

    public function testAnUnsampledRequestRecordsNothing(): void
    {
        $sentry = new TracedSentry(sampleRate: 0.0);
        self::assertSame(str_repeat('x', 2000), self::twig($sentry, 0.0)->render('page.html.twig'));
        self::assertNull($sentry->transaction->getData('twig.templates'));
    }

    private static function twig(TracedSentry $sentry, float $slowMs): Environment
    {
        $twig = new Environment(new ArrayLoader(self::TEMPLATES));
        $twig->addExtension(new TemplateTracingTwigExtension($sentry->sentry, $slowMs));
        $twig->addFunction(new TwigFunction('wait', static function (int $ms): string {
            usleep($ms * 1000);

            return '';
        }));
        $twig->addFunction(new TwigFunction('fail', static fn (): string => throw new \RuntimeException('broken')));

        return $twig;
    }

    /**
     * @return list<null|string>
     */
    private static function names(TracedSentry $sentry): array
    {
        return array_map(static fn (Span $span): null|string => $span->getDescription(), $sentry->finishedSpans());
    }
}
