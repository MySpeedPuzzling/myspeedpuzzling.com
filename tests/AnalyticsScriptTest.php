<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PrivateAddress;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Google Analytics hears only addresses we built (assets/analytics_address.js, .claude/rules/frontend.md "Private
 * addresses"): on the first page, on every Turbo visit and in what its script sends by itself - and nothing at all while a
 * personal link or an error page is shown. tests/analytics-harness.mjs runs the real controller under node.
 */
final class AnalyticsScriptTest extends TestCase
{
    public function testItHearsOnlyAddressesWeBuilt(): void
    {
        $heard = $this->visit();

        $site = 'https://example.test';
        $hit = static fn (string $name, string $path, string $title, string $referrer = 'https://example.test/', mixed ...$more): array => ['name' => $name, 'dl' => $site . $path, 'dr' => $referrer, 'dt' => $title, ...$more];

        self::assertSame([
            'the first page, after a touch' => [
                $hit('view_search_results', '/en/events?utm_source=qr_code&gclid=Click1', 'Events', 'https://search.test/results'),
                $hit('page_view', '/en/events?utm_source=qr_code&gclid=Click1', 'Events', 'https://search.test/results'),
            ],
            'a Turbo visit' => [
                $hit('page_view', '/en/puzzle', 'Puzzles'),
                $hit('scroll', '/en/puzzle', 'Puzzles'),
            ],
            'what the page and Google\'s script send themselves' => [
                $hit('events_filter', '/en/puzzle', 'Puzzles', value: 'cz'),
                $hit('form_submit', '/en/puzzle', 'Puzzles', form_destination: $site . '/'),
                $hit('form_submit', '/en/puzzle', 'Puzzles', form_destination: $site . '/'),
                $hit('click', '/en/puzzle', 'Puzzles', link_url: 'https://meet.test/room?utm_source=us'),
                $hit('click', '/en/puzzle', 'Puzzles', link_url: 'mailto:'),
            ],
            // Nothing from the personal links, the copy shown before one and the error page
            'a public page after it' => [
                $hit('page_view', '/en/events', 'Events'),
                $hit('page_view', '/en/faq', 'Questions'),
                $hit('scroll', '/en/faq', 'Questions'),
            ],
            'a refresh that keeps the page' => [
                $hit('scroll', '/en/faq', 'Questions'),
            ],
            'a download, the page stays' => [
                $hit('page_view', '/en/hub', 'Hub'),
                $hit('scroll', '/en/hub', 'Hub'),
            ],
            // Turbo shows the page in the same document: nobody else would tell it
            'Back' => [
                $hit('page_view', '/en/puzzle', 'Puzzles'),
                $hit('scroll', '/en/puzzle', 'Puzzles'),
            ],
            'a page with a token in its query' => [
                $hit('page_view', '/register/social', 'Finish'),
            ],
            'its form shown again' => [
                $hit('scroll', '/register/social', 'Finish'),
            ],
        ], $heard['hits']);

        self::assertSame([
            $site . '/en/claim-voucher?code=S3cret' => $site . '/en/claim-voucher',
            $site . '/login?return=/en/claim/S3cret&utm_campaign=a%20b&utm_campaign=c#S3cret' => $site . '/login?utm_campaign=a+b&utm_campaign=c',
            $site . '/de/%C3%BCber' => $site . '/de/%C3%BCber',
        ], $heard['addresses']);

        self::assertSame([
            $site . '/en/claim/S3cret' => $site . '/',
            $site => $site . '/',
            'https://example.test.other.test/page' => 'https://example.test.other.test/page',
            'https://mail.test/read?url=https://example.test/en/claim/S3cret' => 'https://mail.test/read',
            '' => '',
        ], $heard['referrers']);

        self::assertSame([], array_intersect($heard['measured'], PrivateAddress::QUERY_PARAMETERS));
    }

    /**
     * Without the switch (back_in_place.js) the browser loads the page again: its new document tells the view, not this one
     */
    public function testABackThatLoadsThePageAgainIsNotToldTwice(): void
    {
        $told = static fn (array $hits): array => array_column(array_filter($hits, static fn (array $hit): bool => $hit['name'] === 'page_view'), 'dl');

        self::assertSame([], $told($this->visit('back-loads-again')['hits']['Back']));
        self::assertCount(1, $told($this->visit()['hits']['Back']));
    }

    /**
     * Google may rename its own events any day: the switch alone keeps the addresses in
     */
    public function testItIsOffDuringAVisitWhateverGoogleCallsItsEvents(): void
    {
        $sent = static fn (array $hits): array => array_filter(array_map(
            static fn (array $step): array => array_values(array_filter($step, static fn (array $hit): bool => !in_array($hit['name'], ['form_submit', 'click'], true))),
            $hits,
        ));

        self::assertSame($sent($this->visit()['hits']), $sent($this->visit('renamed')['hits']));
    }

    public function testTheFirstPageIsToldEvenWhenTheFirstTapLeavesIt(): void
    {
        self::assertSame(['a public page after it' => [
            ['name' => 'page_view', 'dl' => 'https://example.test/en/events?utm_source=qr_code&gclid=Click1', 'dr' => 'https://search.test/results', 'dt' => 'Events'],
            ['name' => 'page_view', 'dl' => 'https://example.test/en/puzzle', 'dr' => 'https://example.test/', 'dt' => 'Puzzles'],
        ]], $this->visit('first-tap')['hits']);
    }

    /**
     * @return array{hits: array<string, list<array<string, string>>>, measured: list<string>, addresses: array<string, string>, referrers: array<string, string>}
     */
    private function visit(string ...$mode): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/analytics-harness.mjs', ...array_values($mode)]);
        $process->mustRun();

        /** @var array{hits: array<string, list<array<string, string>>>, measured: list<string>, addresses: array<string, string>, referrers: array<string, string>} $heard */
        $heard = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $heard;
    }
}
