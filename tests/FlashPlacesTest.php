<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * Where base.html.twig says a flash message: floating, above the content, or in the old box (DESIGN.md "The Message Rule").
 */
final class FlashPlacesTest extends KernelTestCase
{
    public function testShortFloatsAndTheRestStandsAboveTheContent(): void
    {
        $page = $this->page('GET', 'faq', ['success' => ['Saved.', str_repeat('a', 121)], 'warning' => ['Tick one.'], 'stays' => ['Your membership is now active!'], 'waiting' => ['We asked Kate.']]);

        self::assertSame(['Saved.'], $page->filter('#toast-container > [data-flash="success"] [data-floating-message-text]')->each(static fn (Crawler $text): string => $text->text()));
        self::assertSame(['success', 'stays', 'waiting', 'warning'], $page->filter('#main-content > [data-flash]')->each(static fn (Crawler $notice): string => (string) $notice->attr('data-flash')));
        self::assertSame(['status', 'status', 'status', 'alert'], $page->filter('#main-content > [data-flash]')->each(static fn (Crawler $notice): string => (string) $notice->attr('role')));
    }

    public function testAFormThatComesBackFloatsNothing(): void
    {
        $page = $this->page('POST', 'claim_voucher', ['success' => ['Your photo is kept.']]);

        self::assertCount(0, $page->filter('#toast-container > *'));
        self::assertSame('Your photo is kept.', $page->filter('#main-content > [data-flash="success"] .notice')->text());
    }

    public function testARunningOnlineRoundKeepsTheOldBox(): void
    {
        $page = $this->page('GET', 'online_stage', ['success' => ['Saved.'], 'danger' => ['It did not work.']], ['competitionId' => '018d0050-0000-0000-0000-000000000001']);

        self::assertCount(0, $page->filter('#toast-container > *'));
        self::assertCount(0, $page->filter('[data-flash] .notice'));
        self::assertStringContainsString('Saved.', $page->filter('#main-content > [data-flash="success"] > .alert-dismissible.alert-success[role="alert"]')->text());
        self::assertStringContainsString('It did not work.', $page->filter('#main-content > [data-flash="danger"] > .alert-dismissible.alert-danger[role="alert"]')->text());
    }

    /**
     * @param array<string, list<string>> $flashes
     * @param array<string, string> $parameters
     */
    private function page(string $method, string $route, array $flashes, array $parameters = []): Crawler
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('http://localhost/en/faq', $method, cookies: [$session->getName() => 'a-session-of-before']);
        $request->attributes->set('_route', $route);
        $request->attributes->set('_route_params', $parameters);
        $request->setSession($session);

        foreach ($flashes as $type => $messages) {
            foreach ($messages as $message) {
                $session->getFlashBag()->add($type, $message);
            }
        }

        self::getContainer()->get(RequestStack::class)->push($request);

        return new Crawler(self::getContainer()->get(Environment::class)->render('base.html.twig'));
    }
}
