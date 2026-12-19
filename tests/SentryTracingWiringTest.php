<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Sentry\SentryBundle\Tracing\Twig\TwigTracingExtension;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use SpeedPuzzling\Web\Twig\TemplateTracingTwigExtension;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The application as it is wired: a real page is a few template spans, its queries are all there
 * (docs/features/tracing.md, config/packages/sentry.php)
 */
final class SentryTracingWiringTest extends WebTestCase
{
    public function testAPageIsTracedWithABoundedNumberOfTemplateSpans(): void
    {
        $browser = self::createClient();
        $twig = self::getContainer()->get('twig');
        self::assertTrue($twig->hasExtension(TemplateTracingTwigExtension::class));
        self::assertFalse($twig->hasExtension(TwigTracingExtension::class), 'The bundle\'s extension makes a span of every partial');

        // Only the recording transport: the request starts a runtime context of its own, whose isolation scope has no
        // client, so the SDK uses the global scope's - swapped for this request
        $sentry = new TracedSentry();
        TracedSentry::endAll();
        $before = SentrySdk::getGlobalScope()->getClient();
        $sentry->sentry->bindClient(TracedSentry::client($sentry));

        try {
            $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        } finally {
            $sentry->sentry->bindClient($before);
        }

        self::assertResponseIsSuccessful();
        self::assertCount(1, $sentry->sent);

        $trace = $sentry->sent[0]->getContexts()['trace']['data'] ?? null;
        self::assertIsArray($trace);
        self::assertGreaterThan(50, $trace['twig.templates']);
        self::assertGreaterThan(0, $trace['twig.render_ms']);

        $operations = array_count_values(array_map(static fn (Span $span): string => (string) $span->getOp(), $sentry->sent[0]->getSpans()));
        $templates = $operations['view.render'] ?? 0;
        self::assertGreaterThan(0, $templates);
        self::assertLessThanOrEqual(TemplateTracingTwigExtension::MAX_SPANS, $templates);
        self::assertGreaterThan(0, $operations['db.sql.execute'] ?? 0);
    }
}
