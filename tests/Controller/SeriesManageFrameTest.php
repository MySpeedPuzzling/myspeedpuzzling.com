<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The pages that set up one series share one frame: its head, its three tabs and why not everybody sees it yet.
 */
final class SeriesManageFrameTest extends WebTestCase
{
    public function testEveryPageOfASeriesIsOneOfItsTabs(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['dates' => 'manage-series', 'page' => 'manage-series-page', 'details' => 'edit-series'] as $tab => $path) {
            $crawler = $browser->request('GET', sprintf('/en/%s/%s', $path, EventsPageFixture::SERIES_OLD_MILL_REJECTED));
            self::assertResponseIsSuccessful($path);

            self::assertSame(['dates', 'page', 'details'], $crawler->filter('[data-series-tab]')->each(static fn ($link): string => (string) $link->attr('data-series-tab')));
            self::assertSame($tab, $crawler->filter('[data-series-tab][aria-current="page"]')->attr('data-series-tab'));
            self::assertCount(1, $crawler->filter('[data-event-state="rejected"]'));
        }

        // Said once, with its reason and the way on
        $crawler = $browser->request('GET', '/en/manage-series/' . EventsPageFixture::SERIES_OLD_MILL_REJECTED);
        self::assertCount(1, $crawler->filter('[data-state-rejected]'));
        self::assertStringContainsString('Duplicate of another series.', $crawler->filter('[data-state-rejected]')->text());
    }

    public function testADraftSeriesSaysWhoSeesItAndCanBePublished(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/manage-series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-state-draft]'));
        self::assertCount(1, $crawler->filter('[data-publish-series]'));
    }

    public function testAnotherPlayerMayNotOpenIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/manage-series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT);
        self::assertResponseStatusCodeSame(403);
    }

    public function testADraftDateIsMarkedAndPublishedFromTheList(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/manage-series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-edition-draft]');
        $publish = $crawler->filter('form[action="/en/publish-event/' . OrganizationFixture::EDITION_LANTERN_DRAFT . '"]');
        self::assertCount(1, $publish);
        // The question names the date - its button is one word
        self::assertSame('Publish', $publish->attr('data-mng-confirm-yes'));
        self::assertCount(0, $crawler->filter('form[action="/en/publish-event/' . OrganizationFixture::EDITION_LANTERN_1 . '"]'));
    }
}
