<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md) through real requests: off = the form
 * as it always was; on and valid = a hidden_result row, no result, the owner's profile; refused = 422 with everything
 * kept and nothing saved - not even a new puzzle. The suite's clock: 2026-10-14 12:00 UTC.
 */
final class PuzzleAddHiddenResultTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string ADD = '/en/puzzle-add';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheSwitchIsOffByDefault(): void
    {
        $browser = $this->signedIn();

        $crawler = $browser->request('GET', self::ADD);

        self::assertResponseIsSuccessful();
        $switch = $crawler->filter('input[type="checkbox"][name="hidden_until[on]"]');
        self::assertCount(1, $switch);
        self::assertNull($switch->attr('checked'));
        self::assertNotNull($crawler->filter('[data-hidden-until-target="panel"]')->attr('disabled'));
        // The rounds load after the page - none in it
        self::assertCount(0, $crawler->filter('select[name="hidden_until[round]"] optgroup'));
    }

    public function testWithTheKillSwitchOffTheFieldIsGoneAndAStaleHideIsRefused(): void
    {
        $this->overrideFeatureFlagEnv('HIDDEN_RESULTS', false);
        $browser = $this->signedIn();

        $crawler = $browser->request('GET', self::ADD);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('hidden_until', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('hidden-until', (string) $browser->getResponse()->getContent());

        $ids = $this->ids($crawler);

        // A page rendered before the switch went off asks to hide it: refused, never saved publicly instead
        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $this->submissionOf($crawler),
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('nothing was saved', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('hidden_until', (string) $browser->getResponse()->getContent());
        self::assertFalse($this->resultExists($ids['time_id']));
        self::assertFalse($this->hiddenExists($ids['time_id']));

        // Sent again from the form that came back (no field): the normal save
        $browser->request('POST', self::ADD, ['puzzle_add_form' => $this->submissionOf($crawler), ...$ids]);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertTrue($this->resultExists($ids['time_id']));
        self::assertFalse($this->hiddenExists($ids['time_id']));
    }

    public function testSwitchedOffTheFormSavesAsAlways(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);

        // The switch's hidden partner posts 0, the disabled panel posts nothing
        $browser->request('POST', self::ADD, ['puzzle_add_form' => $this->submissionOf($crawler), 'hidden_until' => ['on' => '0'], ...$ids]);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertTrue($this->resultExists($ids['time_id']));
        self::assertFalse($this->hiddenExists($ids['time_id']));
    }

    public function testOnAndValidSavesAHiddenResultAndNoResult(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);

        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $this->submissionOf($crawler),
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ]);

        self::assertResponseRedirects('/en/my-profile#hidden-results');
        self::assertFalse($this->resultExists($ids['time_id']));
        $row = $this->database()->fetchAssociative('SELECT player_id, puzzle_id, release_at, timezone FROM hidden_result WHERE id = :id', ['id' => $ids['time_id']]);
        self::assertIsArray($row);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['player_id']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $row['puzzle_id']);
        // 10:00 in Prague (CEST) = 08:00 UTC
        self::assertSame('2026-10-16 08:00:00', $row['release_at']);
        self::assertSame('Europe/Prague', $row['timezone']);
        // Added now, shown later - the entry carries the id the result will have
        self::assertSame('web_computer', $this->database()->fetchOne('SELECT device FROM result_entry WHERE result_id = :id', ['id' => $ids['time_id']]));

        // my-profile → the player's profile
        $browser->followRedirects();
        $browser->request('GET', '/en/my-profile');
        self::assertResponseIsSuccessful();
        $browser->followRedirects(false);
        self::assertSelectorExists('#hidden-results [data-hidden-result-id="' . $ids['time_id'] . '"]');
        self::assertSelectorTextContains('#hidden-results', 'Hidden until');

        // The same form again (a resend): answered as saved, nothing new
        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $this->submissionOf($crawler),
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ]);
        self::assertResponseRedirects('/en/my-profile#hidden-results');
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*)::int FROM hidden_result WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_REGULAR]));
    }

    public function testAnUpcomingRoundCanBeChosen(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);

        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $this->submissionOf($crawler),
            // The picked option's words travel for a refused submit's redisplay - the flash never takes them
            'hidden_until' => ['on' => '1', 'mode' => 'round', 'round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, 'round_label' => 'Forged words'],
            ...$ids,
        ]);

        self::assertResponseRedirects('/en/my-profile#hidden-results');
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $this->database()->fetchOne('SELECT release_round_id FROM hidden_result WHERE id = :id', ['id' => $ids['time_id']]));

        $browser->followRedirects();
        $browser->request('GET', '/en/my-profile');
        $browser->followRedirects(false);
        $page = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Forged words', $page);
        self::assertStringContainsString('– Qualification Round starts', $page);
    }

    public function testARefusedMomentIs422WithEverythingKeptAndNothingSavedNotEvenANewPuzzle(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);
        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'A puzzle nobody has yet';
        $submission['puzzlePiecesCount'] = '500';

        $crawler = $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $submission,
            // 100 days ahead - more than 90
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2027-01-22T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('within the next 90 days', $crawler->filter('[data-testid="hidden-until"]')->text());
        self::assertNotNull($crawler->filter('input[type="checkbox"][name="hidden_until[on]"]')->attr('checked'));
        self::assertNull($crawler->filter('[data-hidden-until-target="panel"]')->attr('disabled'));
        self::assertSame('2027-01-22T10:00', $crawler->filter('input[name="hidden_until[at]"]')->attr('value'));
        // The line above Save counts it and leads to it, although the field is no part of the form object
        self::assertSame('#hidden-until-at', $crawler->filter('.form-end-wrong a')->attr('href'));
        self::assertSame($ids['time_id'], $crawler->filter('input[name="time_id"]')->attr('value'));
        self::assertFalse($this->resultExists($ids['time_id']));
        self::assertFalse($this->hiddenExists($ids['time_id']));
        self::assertFalse($this->database()->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $ids['new_puzzle_id']]));
    }

    public function testAnUnknownZoneIs422(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);

        $crawler = $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $this->submissionOf($crawler),
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Nowhere/Land'],
            ...$ids,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose a time zone from the list', $crawler->filter('[data-testid="hidden-until"]')->text());
        self::assertFalse($this->hiddenExists($ids['time_id']));
    }

    public function testCollectionModeIgnoresTheSwitch(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::ADD);
        $ids = $this->ids($crawler);
        $submission = $this->submissionOf($crawler);
        $submission['mode'] = 'collection';

        $browser->request('POST', self::ADD, [
            'puzzle_add_form' => $submission,
            'hidden_until' => ['on' => '1', 'mode' => 'time', 'at' => '2026-10-16T10:00', 'timezone' => 'Europe/Prague'],
            ...$ids,
        ]);

        self::assertFalse($this->hiddenExists($ids['time_id']));
        self::assertNotSame(422, $browser->getResponse()->getStatusCode());
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    /**
     * @return array<string, string>
     */
    private function submissionOf(Crawler $crawler): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.10.2026',
            'collection' => '__system_collection__',
        ];
    }

    /**
     * @return array{time_id: string, new_puzzle_id: string}
     */
    private function ids(Crawler $crawler): array
    {
        return [
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function resultExists(string $id): bool
    {
        return $this->database()->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $id]) !== false;
    }

    private function hiddenExists(string $id): bool
    {
        return $this->database()->fetchOne('SELECT 1 FROM hidden_result WHERE id = :id', ['id' => $id]) !== false;
    }
}
