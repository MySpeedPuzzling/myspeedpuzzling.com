<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Controller\OnlineRounds\OnlineRoundSettingsController;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rounds of past and imported events have no time limit (CompetitionRound::$minutesLimit null): their form is saved
 * without making one up, every other round needs one, and no page of the round fails on it.
 */
final class RoundWithoutTimeLimitTest extends WebTestCase
{
    private const string ROUND = OfficialResultsFixture::ROUND_GROUP_A;

    public function testItIsRenamedWithoutALimitAndKeepsOneOnceItHasIt(): void
    {
        $browser = $this->admin();
        $this->takeLimitAway(self::ROUND);

        $crawler = $browser->request('GET', '/en/edit-event-round/' . self::ROUND);
        $field = $crawler->filter('input[name="competition_round_form[minutesLimit]"]');
        self::assertSame('', (string) $field->attr('value'));
        self::assertNull($field->attr('required'));
        self::assertSame("The time limit isn't known. You can leave it empty.", trim($crawler->filter('[data-limit-unknown]')->text()));

        $browser->submitForm('Save changes', ['competition_round_form[name]' => 'Long ago']);
        $this->assertResponseRedirects();
        self::assertSame(['name' => 'Long ago', 'minutes_limit' => null], $this->round(self::ROUND));

        $browser->request('GET', '/en/edit-event-round/' . self::ROUND);
        $browser->submitForm('Save changes', ['competition_round_form[minutesLimit]' => '90']);
        $this->assertResponseRedirects();
        self::assertSame(90, $this->round(self::ROUND)['minutes_limit']);

        // From now on it has one
        $crawler = $browser->request('GET', '/en/edit-event-round/' . self::ROUND);
        self::assertCount(0, $crawler->filter('[data-limit-unknown]'));
        $browser->submitForm('Save changes', ['competition_round_form[minutesLimit]' => '']);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(90, $this->round(self::ROUND)['minutes_limit']);
    }

    public function testANewRoundNeedsALimit(): void
    {
        $browser = $this->admin();

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'No limit',
            'competition_round_form[minutesLimit]' => '',
            'competition_round_form[startsAt]' => '24.10.2026 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->database()->fetchOne("SELECT COUNT(*) FROM competition_round WHERE name = 'No limit'"));
    }

    public function testOnlineTimingNeedsALimit(): void
    {
        $browser = $this->admin();
        $online = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $this->takeLimitAway($online);

        // It has online timing already: its form asks for the limit
        $crawler = $browser->request('GET', '/en/edit-event-round/' . $online);
        self::assertCount(0, $crawler->filter('[data-limit-unknown]'));
        $browser->submitForm('Save changes');
        $this->assertResponseStatusCodeSame(422);

        // Without it: online timing cannot be turned on, and the page leads to the round's form
        $this->database()->executeStatement('DELETE FROM online_round WHERE round_id = :id', ['id' => $online]);
        $settings = '/en/online-rounds/' . $online . '/settings';
        $crawler = $browser->request('GET', $settings);
        self::assertSame('no_time_limit', $crawler->filter('[data-online-timing-unavailable]')->attr('data-online-timing-unavailable'));
        self::assertStringContainsString('Add the time limit first.', $crawler->filter('[data-online-timing-unavailable]')->text());
        self::assertStringStartsWith('/en/edit-event-round/' . $online, (string) $crawler->filter('[data-online-timing-unavailable] a')->attr('href'));

        $browser->request('POST', $settings, [OnlineRoundSettingsController::ENABLE_FIELD => '1', '_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM online_round WHERE round_id = :id', ['id' => $online]));

        $crawler = $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/links');
        self::assertStringContainsString('No time limit', $crawler->filter('[data-online-round="' . $online . '"]')->text());
    }

    /**
     * What reads the limit: the stopwatch, the live entry, the desk, the overview and the public pages - before the round,
     * while its stopwatch runs and after it.
     */
    public function testNoPageOfTheRoundFailsWithoutALimit(): void
    {
        $browser = $this->admin();
        $this->takeLimitAway(self::ROUND);
        $event = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $slug = $this->database()->fetchOne('SELECT slug FROM competition_round WHERE id = :id', ['id' => self::ROUND]);
        self::assertIsString($slug);

        foreach ([null, 'running', 'stopped'] as $status) {
            $this->database()->executeStatement(
                "UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = CASE WHEN CAST(:status AS VARCHAR) IS NULL THEN NULL ELSE date_trunc('second', " . TestClock::SQL_NOW . ") - INTERVAL '20 minutes' END,
                    stopwatch_stopped_at = CASE WHEN CAST(:status AS VARCHAR) = 'stopped' THEN date_trunc('second', " . TestClock::SQL_NOW . ') ELSE NULL END WHERE id = :id',
                ['status' => $status, 'id' => self::ROUND],
            );
            $this->entityManager()->clear();

            foreach (
                [
                '/en/manage-event/' . $event,
                '/en/manage-event-rounds/' . $event,
                '/en/manage-event-results/' . $event,
                '/en/manage-round-puzzles/' . self::ROUND,
                '/en/manage-round-stopwatch/' . self::ROUND,
                '/en/round-stopwatch/' . self::ROUND,
                '/round-stopwatch-state/' . self::ROUND,
                '/en/live-results/' . self::ROUND,
                '/en/official-results/rounds/' . self::ROUND,
                '/en/manage-round-results/' . self::ROUND,
                '/en/round-seating/' . self::ROUND,
                '/en/analytics-studio/' . self::ROUND,
                '/en/events/results-cup',
                '/en/events/results-cup/results/' . $slug,
                ] as $path
            ) {
                $browser->request('GET', $path);

                // The studio's address by id leads to the one by name
                if (str_contains($path, 'analytics-studio')) {
                    $browser->followRedirect();
                }

                self::assertSame(200, $browser->getResponse()->getStatusCode(), $path . ' ' . $status);
            }
        }
    }

    private function admin(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function takeLimitAway(string $roundId): void
    {
        $this->database()->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => $roundId]);
        $this->entityManager()->clear();
    }

    /**
     * @return array{name: string, minutes_limit: null|int}
     */
    private function round(string $roundId): array
    {
        /** @var array{name: string, minutes_limit: null|int} $row */
        $row = $this->database()->fetchAssociative('SELECT name, minutes_limit FROM competition_round WHERE id = :id', ['id' => $roundId]);

        return $row;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
