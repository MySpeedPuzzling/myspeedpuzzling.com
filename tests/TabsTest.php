<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * Tabs to sister pages (DESIGN.md "The Tabs Rule"). How the row slides is scroll_tabs_controller.js and CSS.
 */
final class TabsTest extends KernelTestCase
{
    private const string ROW = "{{ include('_tabs.html.twig', {
        label: 'Messages',
        class: 'hook',
        attr: {'data-controller': 'filters', 'data-testid': 'row'},
        tabs: [
            {label: 'All', url: '/all', active: true, count: 0},
            {label: 'Requests', url: '/requests', active: false, waiting: 2, attr: {'data-testid': 'requests'}},
            {label: 'Ignored', url: '/ignored', active: false, waiting: 0, push: true, nofollow: true},
        ],
    }, with_context = false) }}";

    public function testLinksInANavWithTheOpenPageMarked(): void
    {
        $row = $this->render(self::ROW, 'Mozilla/5.0');

        self::assertCount(1, $row->filter('nav.page-tabs.hook[aria-label="Messages"][data-testid="row"]'));
        // The row slides by itself, a page adds what else it needs
        self::assertSame('scroll-tabs filters', $row->filter('nav')->attr('data-controller'));
        self::assertSame(['/all', '/requests', '/ignored'], $row->filter('a')->each(static fn (Crawler $tab): string => (string) $tab->attr('href')));
        self::assertSame('All 0', $row->filter('a.active[aria-current="page"]')->text());
        // The words by themselves: on Android the line is only as wide as they are
        self::assertSame(['All', 'Requests', 'Ignored'], $row->filter('.page-tab-words')->each(static fn (Crawler $words): string => $words->text()));
        // What waits is coral, a zero says nothing there
        self::assertSame('2', $row->filter('[data-testid="requests"] .label-count--unread')->text());
        self::assertCount(1, $row->filter('.label-count--unread'));
        self::assertCount(1, $row->filter('a[rel="nofollow"]'));
        self::assertCount(0, $row->filter('[data-turbo-action]'));
    }

    public function testInTheAppsATabTakesThePlaceOfThePage(): void
    {
        $row = $this->render(self::ROW, 'Hotwire Native iOS; Turbo Native iOS;');

        self::assertSame(['replace', 'replace', null], $row->filter('a')->each(static fn (Crawler $tab): null|string => $tab->attr('data-turbo-action')));
    }

    public function testTheOrganiserPagesUseTheSameRow(): void
    {
        $row = $this->render("{{ include('organizer/_tabs.html.twig', {label: 'Riverside Open', tabs: [
            {label: 'Overview', url: '/overview', active: false, count: null, attr: 'data-event-tab=\"overview\" data-hook'},
            {label: 'Rounds', url: '/rounds', active: true, count: 3},
        ]}, with_context = false) }}", 'Mozilla/5.0');

        self::assertCount(1, $row->filter('nav.page-tabs.mng-tabs[aria-label="Riverside Open"]'));
        self::assertCount(1, $row->filter('a[data-event-tab="overview"][data-hook]:not(.active)'));
        self::assertSame('Rounds 3', $row->filter('a.active[aria-current="page"]')->text());
    }

    private function render(string $template, string $userAgent): Crawler
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(RequestStack::class)->push(Request::create('/', server: ['HTTP_USER_AGENT' => $userAgent]));

        return new Crawler($container->get(Environment::class)->createTemplate($template)->render());
    }
}
