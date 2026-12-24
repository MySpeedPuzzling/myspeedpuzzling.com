<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The owner's buttons in "Hidden for now" (docs/features/hidden-results.md §6) through real requests: POST + stateless
 * CSRF, a redirect back to the block (never a 200), somebody else's row = 404, a refused new time = 422.
 */
final class HiddenResultProfileActionsTest extends WebTestCase
{
    use HiddenResultScenario;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    public function testShowNowReleasesAndGoesBackToTheBlock(): void
    {
        $id = $this->saveHidden($this->inDays(3));

        $this->post('/en/hidden-results/' . $id . '/show-now');

        self::assertResponseRedirects('/en/my-profile#hidden-results', 303);
        self::assertNotNull($this->resultRow($id));
        self::assertNull($this->hiddenRow($id));
    }

    public function testDeleteRemovesIt(): void
    {
        $id = $this->saveHidden();

        $this->post('/en/hidden-results/' . $id . '/delete');

        self::assertResponseRedirects('/en/my-profile#hidden-results', 303);
        self::assertNull($this->hiddenRow($id));
        self::assertNull($this->resultRow($id));
    }

    public function testShowNowAndDeleteAskFirstOnTheProfileToo(): void
    {
        $id = $this->saveHidden();

        $crawler = $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-hidden-result-id="' . $id . '"]');

        self::assertStringContainsString('everybody now', (string) $row->filter('form[action="/en/hidden-results/' . $id . '/show-now"]')->attr('data-turbo-confirm'));
        $delete = $row->filter('form[action="/en/hidden-results/' . $id . '/delete"]');
        self::assertStringContainsString('never be shown', (string) $delete->attr('data-turbo-confirm'));
        self::assertSame('destructive', $delete->attr('data-native-confirm-style'));
    }

    public function testFromThePuzzlePageEveryActionGoesBackThere(): void
    {
        $back = '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_02;
        $query = '?return=' . rawurlencode($back);

        $shown = $this->saveHidden($this->inDays(3), payloadOverrides: ['firstAttempt' => false]);
        $this->post('/en/hidden-results/' . $shown . '/show-now' . $query);
        self::assertResponseRedirects($back, 303);
        self::assertNotNull($this->resultRow($shown));

        $deleted = $this->saveHidden(payloadOverrides: ['firstAttempt' => false]);
        $this->post('/en/hidden-results/' . $deleted . '/delete' . $query);
        self::assertResponseRedirects($back, 303);
        self::assertNull($this->hiddenRow($deleted));

        // A refused token goes back there too, with nothing done
        $kept = $this->saveHidden(payloadOverrides: ['firstAttempt' => false]);
        $this->browser->request('POST', '/en/hidden-results/' . $kept . '/delete' . $query, ['_token' => 'wrong'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($back, 303);
        self::assertNotNull($this->hiddenRow($kept));

        // Change time keeps the way back in its form and its back link, then goes there
        $crawler = $this->browser->request('GET', '/en/hidden-results/' . $kept . '/change-time' . $query);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/hidden-results/' . $kept . '/change-time?return=' . $back, $crawler->filter('form[action*="/change-time"]')->attr('action'));
        self::assertCount(1, $crawler->filter('.web-back a[href="' . $back . '"]'));
        self::assertCount(1, $crawler->filter('.form-end-cancel[href="' . $back . '"]'));
        $this->post('/en/hidden-results/' . $kept . '/change-time' . $query, ['hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-20T18:30', 'timezone' => 'UTC']]);
        self::assertResponseRedirects($back, 303);
    }

    public function testAReturnToAnotherSiteIsIgnored(): void
    {
        $id = $this->saveHidden();

        $this->post('/en/hidden-results/' . $id . '/delete?return=' . rawurlencode('https://evil.example/phish'));

        self::assertResponseRedirects('/en/my-profile#hidden-results', 303);
        self::assertNull($this->hiddenRow($id));
    }

    public function testSomebodyElsesRowIsNotFound(): void
    {
        $id = $this->saveHidden(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach (['show-now', 'delete', 'not-first-try'] as $action) {
            $this->post('/en/hidden-results/' . $id . '/' . $action);
            self::assertResponseStatusCodeSame(404, $action);
        }

        $this->browser->request('GET', '/en/hidden-results/' . $id . '/change-time');
        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->hiddenRow($id));
        self::assertNull($this->resultRow($id));
    }

    public function testChangeTimeShowsTheMomentAndSavesANewOne(): void
    {
        $id = $this->saveHidden($this->inDays(2));

        $crawler = $this->browser->request('GET', '/en/hidden-results/' . $id . '/change-time');
        self::assertResponseIsSuccessful();
        self::assertSame('/en/hidden-results/' . $id . '/change-time', $crawler->filter('form[action$="/change-time"]')->attr('action'));
        self::assertSame('Europe/Prague', $crawler->filter('select[name="hidden_until[timezone]"] option[selected]')->attr('value'));

        $this->post('/en/hidden-results/' . $id . '/change-time', ['hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-20T18:30', 'timezone' => 'UTC']]);
        self::assertResponseRedirects('/en/my-profile#hidden-results', 303);
        self::assertSame('2026-10-20 18:30:00', $this->hiddenRow($id)['release_at'] ?? null);

        $crawler = $this->post('/en/hidden-results/' . $id . '/change-time', ['hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2027-03-01T10:00', 'timezone' => 'UTC']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('within the next 90 days', $crawler->filter('[data-testid="hidden-until"]')->text());
        self::assertSame('#hidden-until-at', $crawler->filter('.form-end-wrong a')->attr('href'));
        self::assertSame('2026-10-20 18:30:00', $this->hiddenRow($id)['release_at'] ?? null);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $url, array $fields = []): \Symfony\Component\DomCrawler\Crawler
    {
        return $this->browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }
}
