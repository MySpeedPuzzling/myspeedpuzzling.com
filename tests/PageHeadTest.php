<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The name of a page with its buttons and the name of a part (DESIGN.md "The Page Title Rule"). How the buttons give up
 * their words in a narrow row is CSS (assets/styles/_page-head.scss).
 */
final class PageHeadTest extends KernelTestCase
{
    public function testTheFirstButtonKeepsItsWordsAndTheLastOneGivesThemUpFirst(): void
    {
        $head = $this->render("{{ include('_page_head.html.twig', {
            title: 'Wish List',
            state: 'New',
            facts: ['3 puzzles', '', null, 'Public'],
            buttons: [
                null,
                {label: 'Scan', icon: 'bi-upc-scan', url: '/scan', badge: 'New'},
                {label: 'Manage', icon: ['event'], url: '/manage', count: 8, class: 'hook', attr: {'data-testid': 'manage'}},
                {label: 'Edit', icon: ['edit'], url: '/edit'},
            ],
        }, with_context = false) }}");

        self::assertSame('Wish List New', $head->filter('h1')->text());
        self::assertSame('3 puzzles · Public', $head->filter('.page-head-facts')->text());
        self::assertSame(['/scan', '/manage', '/edit'], $head->filter('a.btn')->each(static fn (Crawler $button): string => (string) $button->attr('href')));
        self::assertCount(0, $head->filter('.page-head-fold a[href="/scan"]'));
        self::assertCount(1, $head->filter('.page-head-fold:not(.page-head-fold--last) a.hook[data-testid="manage"]'));
        self::assertCount(1, $head->filter('.page-head-fold--last a[href="/edit"][title="Edit"]'));
        // The unseen twin says nothing to a screen reader and is exactly as wide as the button
        self::assertSame(['Manage 8', 'Edit'], $head->filter('.page-head-twin[aria-hidden="true"]')->each(static fn (Crawler $twin): string => (string) $twin->attr('data-word')));
        self::assertCount(0, $head->filter('.page-head-more'));
        // With large letters the others go under the first one together: how many of them a phone shows says when
        self::assertCount(2, $head->filter('.page-head-buttons > a:first-child + .page-head-rest[style="--rest: 2"] > .page-head-fold'));
        self::assertCount(1, $head->filter('.page-head-buttons--three'));
    }

    public function testOneButtonAloneHasNoGroupAndALabelMayBreakAfterItsSlash(): void
    {
        $alone = $this->html("{{ include('_page_head.html.twig', {title: 'Offers', buttons: [{label: 'Sell/swap <requests>', url: '/requests'}]}, with_context = false) }}");
        self::assertStringNotContainsString('page-head-rest', $alone);
        self::assertStringContainsString("<span class=\"page-head-word\">Sell/\u{200B}swap &lt;requests&gt;</span>", $alone);

        // The button only a computer shows is not counted, the ⋯ is
        $head = $this->render("{% set more %}<li>Import</li>{% endset %}{{ include('_page_head.html.twig', {
            title: 'Shelf',
            buttons: [{label: 'Add', url: '/add'}, {label: 'Edit', icon: ['edit'], url: '/edit'}],
            on_computer: {label: 'History', icon: ['period'], url: '/history'},
            menu: more,
        }, with_context = false) }}");
        self::assertCount(1, $head->filter('.page-head-rest[style="--rest: 2"] > .dropdown:last-child'));
        self::assertCount(2, $head->filter('.page-head-rest > .page-head-fold'));
    }

    public function testAComputerHasRoomForOneMoreButton(): void
    {
        $head = $this->render("{{ include('_page_head.html.twig', {
            title: 'Shelf',
            buttons: [{label: 'Add', icon: ['plus'], url: '/add'}, {label: 'Edit', icon: ['edit'], url: '/edit'}],
            on_computer: {label: 'History', icon: ['period'], url: '/history'},
        }, with_context = false) }}");

        self::assertSame(['/add', '/edit', '/history'], $head->filter('a.btn')->each(static fn (Crawler $button): string => (string) $button->attr('href')));
        self::assertCount(1, $head->filter('.page-head-fold--computer:not(.page-head-fold--last) a[href="/history"]'));
        self::assertCount(1, $head->filter('.page-head-fold--last:not(.page-head-fold--computer) a[href="/edit"]'), 'The last of the usual ones still gives way first on a phone');
    }

    public function testOneMoreButtonStandsBesideTheTitleBeforeTheOthers(): void
    {
        $head = $this->render("{{ include('_page_head.html.twig', {
            title: 'Offers',
            beside: {label: 'Manage', attr: {'data-bs-toggle': 'modal'}},
            buttons: [{label: 'How', icon: ['help'], url: '/how'}],
        }, with_context = false) }}");

        self::assertSame(['Manage', 'How'], $head->filter('.page-head--beside .page-head-buttons .btn')->each(static fn (Crawler $button): string => $button->text()));
        self::assertCount(1, $head->filter('.page-head-text + .page-head-beside > button.btn-hit[data-bs-toggle="modal"]'));
    }

    public function testAHiddenTitleIsStillTheOneH1(): void
    {
        $head = $this->render("{% set more %}<li>Import</li>{% endset %}{{ include('_page_head.html.twig', {title: 'Library', title_hidden: true, menu: more}, with_context = false) }}");

        self::assertSame('Library', $head->filter('h1.visually-hidden')->text());
        self::assertCount(1, $head->filter('h1'));
        self::assertCount(1, $head->filter('.dropdown-menu > li'));
        self::assertNotSame('', (string) $head->filter('.page-head-more')->attr('aria-label'));

        // Nothing else to show: no empty box with its distance below
        $alone = $this->html("{{ include('_page_head.html.twig', {title: 'Library', title_hidden: true, buttons: [null]}, with_context = false) }}");
        self::assertSame('<h1 class="visually-hidden">Library</h1>', trim($alone));
    }

    public function testWhatAPlayerTypedIsEscaped(): void
    {
        $html = $this->html("{{ include('_page_head.html.twig', {title: typed, state: typed, facts: [typed], buttons: [{label: 'One', url: typed}, {label: typed, icon: ['edit'], attr: {title: typed}}]}, with_context = false) }}{{ include('_part_head.html.twig', {title: typed, note: typed, link: {url: '/', label: typed}}, with_context = false) }}");

        self::assertStringNotContainsString('<b>', $html);
    }

    public function testNoLineBeginsWithTheDashAndTheNameStaysEscaped(): void
    {
        self::assertStringContainsString(
            ">&lt;b&gt;Brand&lt;\u{a0}– Solve Times</h1>",
            $this->html("{{ include('_page_head.html.twig', {title: '<b>Brand< – Solve Times'}, with_context = false) }}"),
        );
    }

    public function testALongNameMayGoOnAfterItsSlash(): void
    {
        self::assertStringContainsString('>Sell/<wbr>swap &amp; lend</h1>', $this->html("{{ include('_page_head.html.twig', {title: 'Sell/swap & lend'}, with_context = false) }}"));

        // Markup of the page itself stays as it is
        self::assertStringContainsString('>Czechia <i class="fi"></i></h1>', $this->html("{% set title %}Czechia <i class=\"fi\"></i>{% endset %}{{ include('_page_head.html.twig', {title: title}, with_context = false) }}"));
    }

    public function testThePartsNameTakesTheLevelOfThePage(): void
    {
        $head = $this->render("{{ include('_part_head.html.twig', {title: 'Popular', level: 3, id: 'popular', link: {url: '/all'}}, with_context = false) }}");

        self::assertSame('Popular', $head->filter('h3#popular.part-title')->text());
        self::assertSame('Show all - Popular', $head->filter('a.show-all-link[href="/all"]')->text());
    }

    private function render(string $template): Crawler
    {
        return new Crawler($this->html($template));
    }

    private function html(string $template): string
    {
        return self::getContainer()->get(Environment::class)
            ->createTemplate($template)
            ->render(['typed' => 'x"><b>bold</b>']);
    }
}
