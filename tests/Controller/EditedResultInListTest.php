<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A result edited in the window over a list: the list stays under it and is asked for again in its place
 * (assets/stay_in_place.js, BackOnTheWebTest). When a filter leaves the edited result out now, the message says so, once.
 */
final class EditedResultInListTest extends WebTestCase
{
    // TIME_06: PLAYER_REGULAR alone on PUZZLE_500_02, 36:40
    private const string EDIT_URL = '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_06 . '?context=profile';
    private const string SAVED = 'Edited information has been saved.';
    private const string LEFT_OUT = self::SAVED . ' It is no longer in this list because of your filter.';

    #[DataProvider('provideLists')]
    public function testTheMessageSaysWhenAFilterLeavesTheResultOut(string $list, string $filter): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->edit($browser);
        self::assertSame([self::LEFT_OUT], $this->messagesOn($browser, $list . '?' . $filter));
        self::assertSame([], $this->messagesOn($browser, $list . '?' . $filter), 'said once');

        $this->edit($browser);
        self::assertSame([self::SAVED], $this->messagesOn($browser, $list), 'it is in the list');

        // Refreshed was a page without such a list: the edited result is forgotten with it
        foreach (['/en/recent-activity', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, '/en/result/' . PuzzleSolvingTimeFixture::TIME_06] as $page) {
            $this->edit($browser);
            self::assertSame([self::SAVED], $this->messagesOn($browser, $page), $page);
            self::assertSame([], $this->messagesOn($browser, $list . '?' . $filter), $page);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLists(): iterable
    {
        yield 'own results' => ['/en/player-results/' . PlayerFixture::PLAYER_REGULAR, 'search=no-such-puzzle'];
        yield 'My data' => ['/en/my-data', 'q=no-such-puzzle'];
        yield 'My data, another filter' => ['/en/my-data', 'type=team'];
    }

    public function testRecentActivityAndMyDataOpenTheWindow(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $links = $browser->request('GET', '/en/recent-activity')->filter('.result-rows a[href*="/en/edit-time/"]');
        self::assertGreaterThan(0, $links->count());
        self::assertSame(['modal-frame'], array_values(array_unique($links->each(static fn (Crawler $link): string => (string) $link->attr('data-turbo-frame')))));

        $link = $browser->request('GET', '/en/my-data/result/' . PuzzleSolvingTimeFixture::TIME_06)->filter('[data-testid="my-data-row-full-form"]');
        self::assertSame('modal-frame', $link->attr('data-turbo-frame'));
    }

    private function edit(KernelBrowser $browser): void
    {
        $form = $browser->request('GET', self::EDIT_URL, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        $browser->request('POST', self::EDIT_URL, ['edit_puzzle_solving_time_form' => [
            '_token' => (string) $form->filter('input[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_02,
            'timeHours' => '0',
            'timeMinutes' => '36',
            'timeSeconds' => '40',
            'finishedAt' => '12.07.2026',
        ]], [], ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $browser->getResponse()->getContent());
    }

    /**
     * @return list<string>
     */
    private function messagesOn(KernelBrowser $browser, string $url): array
    {
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $page->filter('#toast-container [data-floating-message-text]')->each(static fn (Crawler $message): string => trim($message->text()));
    }
}
