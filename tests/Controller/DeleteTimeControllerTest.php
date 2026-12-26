<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Deleting a result is a POST that asks first, from every Delete button: a stray tap in the ☰ menu of a result deleted it
 * on production (2026-12-10) - the menu item was a plain link and the route deleted on GET.
 */
final class DeleteTimeControllerTest extends WebTestCase
{
    // TIME_06: PLAYER_REGULAR's own solo time
    private const string TIME_ID = PuzzleSolvingTimeFixture::TIME_06;

    public function testGetDeletesNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/delete-time/' . self::TIME_ID);

        self::assertResponseStatusCodeSame(405);
        self::assertTrue($this->timeExists(), 'A GET must never delete a result');
    }

    public function testPostDeletesTheTrackersTime(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/delete-time/' . self::TIME_ID);

        self::assertResponseRedirects('/en/player-results/' . PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($this->timeExists());
    }

    public function testTheResultMenuOnTheOwnProfileAsksBeforeDeleting(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();

        $deleteButtons = $crawler->filter('[data-testid="time-actions-delete"]');
        self::assertGreaterThan(0, $deleteButtons->count(), 'The own results offer Delete');

        foreach ($deleteButtons as $button) {
            $form = $button->parentNode;
            self::assertInstanceOf(\DOMElement::class, $form);
            self::assertSame('form', $form->nodeName);
            self::assertSame('post', $form->getAttribute('method'));
            self::assertStringContainsString('/en/delete-time/', $form->getAttribute('action'));
            // Which one: the puzzle, and the time as the row shows it
            self::assertMatchesRegularExpression('/^Delete (\d+:\d\d(:\d\d)?|this result) on .+\? This can\'t be undone\.$/', $form->getAttribute('data-turbo-confirm'), 'Delete asks first');
        }

        $row = $crawler->filter('tr:has([data-testid="time-actions-delete"]):contains(":")')->first();
        $time = trim($row->filter('.ps-time-value')->first()->text());
        self::assertStringStartsWith('Delete ' . $time . ' on ', (string) $row->filter('form[action*="/delete-time/"]')->attr('data-turbo-confirm'));

        self::assertCount(0, $crawler->filter('a[href*="/delete-time/"]'), 'No Delete is a plain link');
    }

    private function timeExists(): bool
    {
        $connection = self::getContainer()->get(Connection::class);

        return $connection->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME_ID]) !== false;
    }
}
