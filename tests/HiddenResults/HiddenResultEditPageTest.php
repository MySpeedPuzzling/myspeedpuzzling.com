<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The "Edit" page of a waiting hidden result (docs/features/hidden-results.md §17) through real requests: the tracker
 * gets the form filled from the payload, everybody else 404; a refusal is a 422 with nothing changed, a save a 303
 * back to "Hidden for now" - never a 200 to a POST.
 */
final class HiddenResultEditPageTest extends WebTestCase
{
    use HiddenResultScenario;
    use SecretRoundPuzzle;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheTrackerGetsTheFormFilledFromTheStoredValues(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['comment' => 'Before the event']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/hidden-results/' . $id . '/edit');

        self::assertResponseIsSuccessful();
        self::assertSame('/en/hidden-results/' . $id . '/edit', $crawler->filter('[data-testid="hidden-result-edit"]')->attr('action'));
        self::assertSame('1', $crawler->filter('input[name="edit_hidden_result_form[timeHours]"]')->attr('value'));
        self::assertSame('10', $crawler->filter('input[name="edit_hidden_result_form[timeMinutes]"]')->attr('value'));
        self::assertSame('Before the event', $crawler->filter('textarea[name="edit_hidden_result_form[comment]"]')->text());
        self::assertStringContainsString('To change who puzzled or the photos, delete it and add it again.', $crawler->filter('[data-testid="hidden-result-edit-keeps"]')->text());
        self::assertStringContainsString('Hidden until', $crawler->filter('[data-testid="hidden-result-edit-badge"]')->text());
        // Only the time is needed
        self::assertSame('* Please fill in', $crawler->filter('[data-testid="hidden-result-edit"] .field-legend')->text());
        self::assertSame(['Time*'], $crawler->filter('[data-testid="hidden-result-edit"] .field-label:has(.field-star)')->each(static fn (Crawler $name): string => preg_replace('~\s+~', '', $name->text()) ?? ''));
    }

    public function testAnOrganisersResultOfASecretRoundPuzzleSaysItWaitsForTheReveal(): void
    {
        // P3 (§8): shown no earlier than the puzzle's reveal, whatever moment was chosen - the page says so
        $id = $this->saveHidden(puzzleId: $this->secretRoundPuzzle());
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/hidden-results/' . $id . '/edit');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Hidden until the puzzle is revealed', $crawler->filter('[data-testid="hidden-result-edit-badge"]')->text());
        self::assertCount(1, $crawler->filter('input[name="edit_hidden_result_form[timeMinutes]"]'));
    }

    public function testACoPuzzlerAndAStrangerGetNotFound(): void
    {
        $code = self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]));
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $code]]);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $this->browser->getCookieJar()->clear();
            $this->browser->restart();
            TestingLogin::asPlayer($this->browser, $viewer);

            $this->browser->request('GET', '/en/hidden-results/' . $id . '/edit');
            self::assertResponseStatusCodeSame(404, $viewer);

            $this->post($id, ['timeHours' => '0', 'timeMinutes' => '55', 'timeSeconds' => '0']);
            self::assertResponseStatusCodeSame(404, $viewer);
        }

        self::assertSame('01:10:00', $this->jsonOf($id)['time']);
    }

    public function testATimeTooFastIsA422AndNothingChanges(): void
    {
        $id = $this->saveHidden();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->post($id, ['timeHours' => '0', 'timeMinutes' => '10', 'timeSeconds' => '0', 'comment' => 'Too fast']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('too fast for the number of pieces', $crawler->filter('[data-testid="hidden-result-edit"]')->text());
        self::assertSame('10', $crawler->filter('input[name="edit_hidden_result_form[timeMinutes]"]')->attr('value'), 'What was typed stays.');
        self::assertCount(1, $crawler->filter('[data-leave-question-refused-value="true"] [data-testid="hidden-result-edit"]'), 'Not saved: leaving asks.');
        self::assertSame('01:10:00', $this->jsonOf($id)['time']);
    }

    public function testAFirstTryAlreadyWaitingIsA422(): void
    {
        $this->saveHidden(payloadOverrides: ['firstAttempt' => true]);
        $id = $this->saveHidden();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->post($id, ['timeHours' => '1', 'timeMinutes' => '10', 'timeSeconds' => '0', 'firstAttempt' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Another first try of this puzzle is already waiting', $crawler->filter('[data-testid="hidden-result-edit"]')->text());
        self::assertFalse($this->jsonOf($id)['first_attempt']);
    }

    public function testAMissingTimeIsA422(): void
    {
        $id = $this->saveHidden();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->post($id, ['timeHours' => '0', 'timeMinutes' => '0', 'timeSeconds' => '0']);

        self::assertResponseStatusCodeSame(422);
        // All three boxes are wrong, it is one mistake, and the line above Save leads to it
        self::assertCount(3, $crawler->filter('.time-input.is-invalid[aria-describedby="edit_hidden_result_form_timeMinutes_error1"]'));
        self::assertCount(1, $crawler->filter('#edit_hidden_result_form_timeMinutes_error1'));
        self::assertSame('#edit_hidden_result_form_timeMinutes', $crawler->filter('.form-end-wrong a')->attr('href'));
        self::assertSame('01:10:00', $this->jsonOf($id)['time']);
    }

    public function testASaveGoesBackToTheBlock(): void
    {
        $id = $this->saveHidden();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->post($id, ['timeHours' => '1', 'timeMinutes' => '2', 'timeSeconds' => '3', 'finishedAt' => '01.10.2026', 'comment' => 'Fixed', 'unboxed' => '1']);

        self::assertResponseRedirects('/en/my-profile#hidden-results', 303);
        $payload = $this->jsonOf($id);
        self::assertSame('1:02:03', $payload['time']);
        self::assertSame('Fixed', $payload['comment']);
        self::assertTrue($payload['unboxed']);
        self::assertStringStartsWith('2026-10-01', self::text($payload['finished_at']));
        self::assertNull($this->resultRow($id));

        // The block offers it next time
        $crawler = $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/hidden-results/' . $id . '/edit', $crawler->filter('[data-hidden-result-id="' . $id . '"] [data-testid="hidden-result-edit-link"]')->attr('href'));
    }

    public function testFromThePuzzlePageASaveGoesBackThere(): void
    {
        $id = $this->saveHidden();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $back = '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_02;
        $query = '?return=' . rawurlencode($back);

        $crawler = $this->browser->request('GET', '/en/hidden-results/' . $id . '/edit' . $query);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/hidden-results/' . $id . '/edit?return=' . $back, $crawler->filter('form[data-testid="hidden-result-edit"]')->attr('action'));
        self::assertCount(1, $crawler->filter('.web-back a[href="' . $back . '"]'));
        self::assertCount(1, $crawler->filter('.form-end-cancel[href="' . $back . '"]'));

        $this->post($id, ['timeHours' => '1', 'timeMinutes' => '2', 'timeSeconds' => '3', 'finishedAt' => '01.10.2026'], $query);

        self::assertResponseRedirects($back, 303);
        self::assertSame('1:02:03', $this->jsonOf($id)['time']);
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $id, array $fields, string $query = ''): Crawler
    {
        return $this->browser->request(
            'POST',
            '/en/hidden-results/' . $id . '/edit' . $query,
            ['edit_hidden_result_form' => ['_token' => 'csrf-token', ...$fields]],
            server: ['HTTP_ORIGIN' => 'http://localhost'],
        );
    }
}
