<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What a browser does with an announcement modal (announcement_modal_controller.js): opens the page and, when the page
 * carries the marker, asks for the modal. The answer is the modal - or nothing at all.
 */
trait OpensAnnouncementModal
{
    /**
     * @param array<string, string> $server
     */
    private function announcementOn(KernelBrowser $browser, string $page, array $server = []): Crawler
    {
        $marker = $browser->request('GET', $page, server: $server)->filter('[data-controller="announcement-modal"]');
        // A redirect carries no modal either; an error page must not pass for "no modal"
        self::assertLessThan(400, $browser->getResponse()->getStatusCode(), $page);

        if ($marker->count() === 0) {
            return new Crawler();
        }

        $browser->request('POST', (string) $marker->attr('data-announcement-modal-url-value'), ['page' => $page], server: $server);
        self::assertResponseIsSuccessful();

        return new Crawler((string) $browser->getResponse()->getContent());
    }
}
