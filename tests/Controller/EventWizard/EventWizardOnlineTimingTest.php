<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stream W of the join link (docs/features/online-competitions/join-link.md §3.6, D2-D4): the Extras step's "Online
 * timing" row of an online event with rounds (one round and several rounds), Review's line, and the "Get ready" rows
 * "Join link - share it" and "Do a test run" - within the checklist's two statements.
 */
final class EventWizardOnlineTimingTest extends WebTestCase
{
    use LiveVideoTesting;
    use QueryCountAssertions;

    private const string ORGANISER = PlayerFixture::PLAYER_REGULAR;
    private const string FORM = 'event_wizard_extras_form';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();
        parent::tearDown();
    }

    public function testAnEventInPersonHasNoOnlineTimingRow(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: false);

        $extras = $this->browser->request('GET', $this->url($competitionId));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-event-wizard-extra="online_timing"]');
        self::assertSelectorNotExists('input[name="' . self::FORM . '[onlineTiming]"]');
        // In person: the rows as ever, nothing folded, the referees row and the note about tables shown
        self::assertSelectorNotExists('[data-event-wizard-more-options]');
        self::assertNull($extras->filter('[data-event-wizard-extra="judges"]')->attr('hidden'));
        self::assertSame('registration', $extras->filter('.wz-extras')->first()->children()->eq(0)->attr('data-event-wizard-extra'));
        self::assertSelectorExists('[data-event-wizard-tables-note]');

        // Review's line: the place, then its flag after a comma
        $this->database()->executeStatement("UPDATE competition SET location_country_code = 'cz' WHERE id = :id", ['id' => $competitionId]);
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertStringEndsWith('· Library, Brno, Czechia', $this->reviewSummary($crawler), 'the country named for screen readers');
        self::assertCount(1, $crawler->filter('[data-event-wizard-review-summary] .fi.fi-cz'));
    }

    public function testOffByDefaultAndContinuingWithItOffWritesNothing(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);

        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-event-wizard-extra="online_timing"]');
        self::assertNull($crawler->filter('input[name="' . self::FORM . '[onlineTiming]"]')->attr('checked'));
        // Switched on, the simple timer and the join link are what it starts with (D3)
        self::assertSame('checked', $crawler->filter('input[name="' . self::FORM . '[onlineCameraMode]"][value="none"]')->attr('checked'));
        self::assertSame('checked', $crawler->filter('input[name="' . self::FORM . '[onlineJoin]"]')->attr('checked'));
        self::assertSelectorTextContains('[data-event-wizard-online-mode="required"]', 'Beta');
        // Each way shown once: one radio and one label per option (Bootstrap's radio widget printed a second label)
        foreach (['none' => 'Simple timer', 'required' => 'Camera on the puzzle'] as $mode => $label) {
            $option = $crawler->filter('[data-event-wizard-online-mode="' . $mode . '"]');
            self::assertCount(1, $option->filter('input[type="radio"]'));
            self::assertCount(1, $option->filter('label'));
            self::assertSame(1, substr_count($option->text(), $label));
        }
        self::assertSelectorTextContains('[data-event-wizard-online-results]', 'recorded automatically');
        // Not a toolkit row
        self::assertCount(0, $crawler->filter('[data-event-wizard-toolkit-rows] ~ [data-event-wizard-extra="online_timing"]'));
        // An online event: Online timing first, the registration rows folded under "More options" (closed while off),
        // no referees row while it has none (its switch still in the form) and no note about tables
        $rows = $crawler->filter('.wz-extras')->first()->children();
        self::assertSame('online_timing', $rows->eq(0)->attr('data-event-wizard-extra'));
        self::assertNotNull($crawler->filter('[data-event-wizard-extra="judges"]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('input[name="' . self::FORM . '[judges]"]'));
        $more = $crawler->filter('[data-event-wizard-more-options]');
        self::assertNull($more->attr('open'));
        self::assertStringStartsWith('More options', trim($more->filter('summary')->text()));
        self::assertCount(1, $more->filter('[data-event-wizard-extra="registration"]'));
        self::assertCount(1, $more->filter('[data-event-wizard-extra="elsewhere"]'));
        // "Ask puzzlers to tap I'm ready" (ready-step.md): under "More options", on, shown once online timing is on
        $asksReady = $more->filter('[data-event-wizard-extra="online_asks_ready"]');
        self::assertCount(1, $asksReady);
        self::assertNotNull($asksReady->attr('hidden'));
        self::assertSame('onlineTiming', $asksReady->attr('data-show-field'));
        self::assertSame('checked', $asksReady->filter('input[name="' . self::FORM . '[onlineAsksReady]"]')->attr('checked'));
        self::assertStringContainsString('Get ready step', $more->filter('summary')->text());
        self::assertSelectorNotExists('[data-event-wizard-tables-note]');

        $this->submit($competitionId, []);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/review', 303);
        self::assertSame([], $this->onlineRounds($competitionId));
        self::assertNull($this->joinToken($competitionId));
    }

    public function testOneRoundSimpleTimerWithTheJoinLink(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $round = $this->onlyRound($competitionId);

        $this->submit($competitionId, ['onlineTiming' => true]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/review', 303);

        self::assertSame([$round => ['camera_mode' => 'none', 'confirmation' => 'automatic', 'join_open' => true]], $this->onlineRounds($competitionId));
        self::assertNotNull($this->joinToken($competitionId));
        self::assertSame([true], $this->asksReady($competitionId), 'the "I\'m ready" step stays on by default');

        // Review lists it; coming back it is a line with "Manage" - never switched off from here
        $review = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-review-extra="online_timing"]', 'Online timing on 1 round · Simple timer · join link on');
        // Online timing alone makes Extras a step done - never "4 Extras later" in the steps (demo rehearsal r5-02)
        $extras = $review->filter('[data-event-wizard-rail] .wz-step')->reduce(static fn (Crawler $step): bool => str_contains($step->text(), 'Extras'));
        self::assertCount(1, $extras);
        self::assertStringContainsString('is-done', (string) $extras->attr('class'));
        self::assertCount(0, $extras->filter('.wz-step-later'));
        // "Online event" with its country's flag after it, like the public pages show it next to "Online" (the
        // country named for screen readers only)
        self::assertStringEndsWith('· Online event, Czechia', $this->reviewSummary($this->browser->getCrawler()));
        self::assertSelectorExists('[data-event-wizard-review-summary] .fi.fi-cz[aria-hidden="true"]');

        // Without a country the line ends with "Online event" - no stray comma after it
        $this->database()->executeStatement('UPDATE competition SET location_country_code = NULL WHERE id = :id', ['id' => $competitionId]);
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertStringEndsWith('· Online event', $this->reviewSummary($crawler));
        self::assertCount(0, $crawler->filter('[data-event-wizard-review-summary] .fi'));
        self::assertSelectorNotExists('[data-event-wizard-review-extra="none"]');
        $this->database()->executeStatement("UPDATE competition SET location_country_code = 'cz' WHERE id = :id", ['id' => $competitionId]);

        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertSelectorNotExists('input[name="' . self::FORM . '[onlineTiming]"]');
        self::assertSelectorExists('[data-event-wizard-extra="online_timing"][data-event-wizard-set-up]');
        self::assertStringContainsString('/en/online-rounds/' . $round . '/settings', (string) $crawler->filter('[data-event-wizard-extra="online_timing"] a')->attr('href'));

        // Continuing again changes nothing
        $token = $this->joinToken($competitionId);
        $this->submit($competitionId, []);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/review', 303);
        self::assertSame($token, $this->joinToken($competitionId));
    }

    public function testSeveralRoundsWithTheCameraAndNoJoinLink(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $solo = $this->onlyRound($competitionId);
        $team = $this->copyRound($solo, 'team', 'Teams', 1);
        // A pick-K-of-N round cannot use online timing (OnlineTimingAvailability) - left as it is
        $pick = $this->copyRound($solo, 'solo', 'Pick round', 2, pick: true);

        $this->submit($competitionId, ['onlineTiming' => true, 'onlineCameraMode' => 'required', 'onlineJoin' => false, 'onlineAsksReady' => false]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/review', 303);

        self::assertSame([
            $solo => ['camera_mode' => 'required', 'confirmation' => 'review', 'join_open' => false],
            $team => ['camera_mode' => 'required', 'confirmation' => 'review', 'join_open' => false],
        ], $this->onlineRounds($competitionId));
        // "Ask puzzlers to tap I'm ready" off: every round the wizard set up (ready-step.md)
        self::assertSame([false, false], $this->asksReady($competitionId));
        self::assertArrayNotHasKey($pick, $this->onlineRounds($competitionId));
        self::assertNull($this->joinToken($competitionId));

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-review-extra="online_timing"]', 'Online timing on 2 rounds · Camera on the puzzle');
        self::assertSelectorTextNotContains('[data-event-wizard-review-extra="online_timing"]', 'join link');
    }

    public function testSeveralRoundsSimpleTimerOffersEveryRoundOnTheJoinLink(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $solo = $this->onlyRound($competitionId);
        $pairs = $this->copyRound($solo, 'duo', 'Pairs', 1);

        $this->submit($competitionId, ['onlineTiming' => true]);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/review', 303);

        self::assertSame([
            $solo => ['camera_mode' => 'none', 'confirmation' => 'automatic', 'join_open' => true],
            $pairs => ['camera_mode' => 'none', 'confirmation' => 'automatic', 'join_open' => true],
        ], $this->onlineRounds($competitionId));
        self::assertNotNull($this->joinToken($competitionId));
    }

    /**
     * An organisation with an online venue is proposed the camera with automatic results (venue-parts.md "As built: season") -
     * once the switch is on, and changeable like everything here
     */
    public function testAnOrganisationWithAVenueIsProposedTheCameraWithAutomaticResults(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $round = $this->onlyRound($competitionId);
        $this->database()->executeStatement('UPDATE competition SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => $competitionId]);

        // Without a venue nothing is different
        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertNull($crawler->filter('input[name="' . self::FORM . '[onlineTiming]"]')->attr('checked'));
        self::assertSelectorNotExists('input[name="' . self::FORM . '[onlineConfirmation]"]');
        self::assertSelectorNotExists('input[name="' . self::FORM . '[onlineVideo]"]');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));
        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertNull($crawler->filter('input[name="' . self::FORM . '[onlineTiming]"]')->attr('checked'));
        self::assertSame('checked', $crawler->filter('input[name="' . self::FORM . '[onlineCameraMode]"][value="required"]')->attr('checked'));
        self::assertNotNull($crawler->filter('input[name="' . self::FORM . '[onlineConfirmation]"][value="automatic"]')->attr('checked'));
        // The sentence about the camera stands there with the camera only (organizer_form_controller.js)
        $about = $crawler->filter('[data-event-wizard-online-results]');
        self::assertSame([['part', 'onlineCameraMode', 'required']], $about->extract(['data-organizer-form-target', 'data-show-field', 'data-show-values']));
        self::assertNull($about->attr('hidden'));
        // Live video goes with the camera and is proposed, and so is that the participants see each other (the lounge's
        // puzzle wall - Jan, 2026-12-20); the season page ("Online timing for all dates") starts from the same proposal
        $video = $crawler->filter('[data-event-wizard-online-video]');
        self::assertSame([['part', 'onlineCameraMode', 'required']], $video->extract(['data-organizer-form-target', 'data-show-field', 'data-show-values']));
        self::assertNull($video->attr('hidden'));
        self::assertNotNull($video->filter('input[name="' . self::FORM . '[onlineVideo]"]')->attr('checked'));
        self::assertNotNull($video->filter('input[name="' . self::FORM . '[onlineSeeEachOther]"]')->attr('checked'));
        self::assertStringContainsString('the moderators', $video->text());

        // Continue without touching it: nothing is turned on
        $this->submit($competitionId, []);
        self::assertSame([], $this->onlineRounds($competitionId));

        // Changed: the simple timer, confirmed by the hosts - and then as it was proposed
        $this->submit($competitionId, ['onlineTiming' => true, 'onlineCameraMode' => 'none', 'onlineConfirmation' => 'review']);
        self::assertSame([$round => ['camera_mode' => 'none', 'confirmation' => 'review', 'join_open' => true]], $this->onlineRounds($competitionId));
        // Without a camera there is no live video either, whatever the hidden switch said
        self::assertSame([['video_enabled' => false, 'participants_see_each_other' => false]], $this->liveVideo($competitionId));
        $this->database()->executeStatement('DELETE FROM online_round WHERE round_id = :round', ['round' => $round]);

        // (the event's join link is on since the first time, so it is not asked again)
        $this->submit($competitionId, ['onlineTiming' => true]);
        self::assertSame([$round => ['camera_mode' => 'required', 'confirmation' => 'automatic', 'join_open' => false]], $this->onlineRounds($competitionId));
        self::assertSame([['video_enabled' => true, 'participants_see_each_other' => true]], $this->liveVideo($competitionId));
        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-review-extra="online_timing"]', 'Camera on the puzzle · live video');

        // The other answers are kept too: unticked stays off, and seeing each other goes with live video only
        foreach ([[true, false, false], [true, true, true], [false, true, false]] as [$video, $ticked, $seeEachOther]) {
            $this->database()->executeStatement('DELETE FROM online_round WHERE round_id = :round', ['round' => $round]);
            $this->submit($competitionId, ['onlineTiming' => true, 'onlineVideo' => $video, 'onlineSeeEachOther' => $ticked]);
            self::assertSame([['video_enabled' => $video, 'participants_see_each_other' => $seeEachOther]], $this->liveVideo($competitionId));
        }
    }

    /**
     * A server without live video (its settings empty) is asked nothing about it and turns nothing on
     */
    public function testWithoutLiveVideoTheVenueIsNotAskedAboutIt(): void
    {
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $this->database()->executeStatement('UPDATE competition SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => $competitionId]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));

        $this->submit($competitionId, ['onlineTiming' => true]);
        self::assertSelectorNotExists('[data-event-wizard-online-video]');
        self::assertSame([['video_enabled' => false, 'participants_see_each_other' => false]], $this->liveVideo($competitionId));
    }

    /**
     * A row refused while writing (the camera of a round whose clock already left `waiting` - OnlineCameraModeLocked)
     * writes nothing at all: no online round, no join link, not the registration typed with it - 422 on that row
     */
    public function testARefusalWritesNothing(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $round = $this->onlyRound($competitionId);
        $this->database()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id",
            ['at' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'id' => $round],
        );

        $this->submit($competitionId, [
            'registration' => true,
            'capacity' => '30',
            'onlineTiming' => true,
            'onlineCameraMode' => 'required',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-event-wizard-extra="online_timing"]', 'Online timing could not be turned on');
        self::assertSame([], $this->onlineRounds($competitionId));
        self::assertNull($this->joinToken($competitionId));
        self::assertFalse($this->database()->fetchOne('SELECT registration_managed FROM competition WHERE id = :id', ['id' => $competitionId]));
        // Opened again: the event as it is - the row still offered (nothing in memory from the rolled back rows), off
        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertNull($crawler->filter('input[name="' . self::FORM . '[registration]"]')->attr('checked'));
        self::assertNull($crawler->filter('input[name="' . self::FORM . '[onlineTiming]"]')->attr('checked'));
    }

    public function testTheChecklistHasTheJoinLinkAndTheTestRunWithinTwoStatements(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $round = $this->onlyRound($competitionId);
        $this->submit($competitionId, ['onlineTiming' => true]);
        self::assertResponseRedirects();
        $token = $this->joinToken($competitionId);
        self::assertNotNull($token);

        $crawler = $this->editPage($competitionId);
        $rows = self::rows($crawler);
        self::assertSame('todo', $rows['join_link'] ?? null);
        self::assertSame('tip', $rows['online_test_run'] ?? null);
        self::assertSelectorTextContains('[data-get-ready-row="join_link"]', 'Join link - share it');
        self::assertSelectorTextContains('[data-get-ready-row="join_link"]', 'Nobody has joined through the link yet.');
        self::assertStringEndsWith('/join/' . $token, $crawler->filter('[data-get-ready-row="join_link"] [data-get-ready-copy-url]')->text());
        self::assertStringEndsWith('/join/' . $token, (string) $crawler->filter('[data-get-ready-row="join_link"] [data-get-ready-copy]')->attr('data-online-join-copy-url-value'));
        self::assertStringContainsString('/en/online-rounds/' . $round . '/settings', (string) $crawler->filter('[data-get-ready-row="join_link"] a')->attr('href'));
        self::assertSelectorTextContains('[data-get-ready-row="online_test_run"]', 'Join with your own link on a phone');
        // The clean-up keeps its order and every step
        self::assertSelectorTextContains('[data-get-ready-row="online_test_run"]', 'clean up in this order: Results desk → "No result", then Reset the stopwatch, then remove your test entry');
        // "On the day": the round is started in its control room
        self::assertStringStartsWith('Control room: ', trim($crawler->filter('[data-get-ready-row="start_timer"] .mng-row-aside a')->text()));
        self::assertStringContainsString('/en/online-rounds/' . $round . '/control', (string) $crawler->filter('[data-get-ready-row="start_timer"] a')->attr('href'));
        self::assertStringContainsString('/en/manage-round-stopwatch/' . $round, (string) $crawler->filter('[data-get-ready-row="online_test_run"] a')->attr('href'));

        // Somebody joined: done, counted - and a participant who is not a joiner is not counted
        foreach (['join_link', 'imported'] as $source) {
            $this->database()->executeStatement(
                "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, 'Ada', 'cz', :competition, :source)",
                ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId, 'source' => $source],
            );
        }

        $crawler = $this->editPage($competitionId);
        self::assertSame('done', self::rows($crawler)['join_link'] ?? null);
        self::assertSelectorTextContains('[data-get-ready-row="join_link"]', '1 person joined through the link.');

        // Still the checklist's two statements
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', '/en/manage-event/' . $competitionId);
        self::assertResponseIsSuccessful();
        self::assertCount(2, array_filter(
            $this->executedSql($this->browser),
            static fn (string $sql): bool => str_contains($sql, 'AS overlays_count') || str_contains($sql, 'AS secret_count'),
        ));
    }

    public function testNoJoinLinkNoRows(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft(online: true);
        $this->submit($competitionId, ['onlineTiming' => true, 'onlineJoin' => false]);
        self::assertResponseRedirects();

        $rows = self::rows($this->editPage($competitionId));
        self::assertArrayNotHasKey('join_link', $rows);
        self::assertArrayNotHasKey('online_test_run', $rows);
    }

    /**
     * Basics of a new one-round event - its id
     */
    private function reviewSummary(Crawler $crawler): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-event-wizard-review-summary]')->text()));
    }

    private function startDraft(bool $online): string
    {
        $before = $this->competitionIds();
        $crawler = $this->browser->request('GET', '/en/new-event/basics');
        self::assertResponseIsSuccessful();

        $this->browser->submit($crawler->filter('form[name="event_wizard_basics_form"]')->form(), [
            'event_wizard_basics_form[name]' => 'Online Cup',
            'event_wizard_basics_form[isOnline]' => '0',
            'event_wizard_basics_form[location]' => 'Library, Brno',
            'event_wizard_basics_form[dateFrom]' => '15.06.2027',
            'event_wizard_basics_form[startTime]' => '10:00',
        ]);

        $created = array_values(array_diff($this->competitionIds(), $before));
        self::assertCount(1, $created);

        if ($online) {
            // Online like Basics' "Online" (EditCompetition clears the location)
            $this->database()->executeStatement('UPDATE competition SET is_online = true, location = NULL WHERE id = :id', ['id' => $created[0]]);
        }

        return $created[0];
    }

    /**
     * Submits the step from the page as it is, changed by $values (bool = tick/untick a switch)
     *
     * @param array<string, string|bool> $values
     */
    private function submit(string $competitionId, array $values): Crawler
    {
        $crawler = $this->browser->request('GET', $this->url($competitionId));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="' . self::FORM . '"]')->form();

        foreach ($values as $field => $value) {
            $name = self::FORM . '[' . $field . ']';

            if (is_bool($value)) {
                $input = $form[$name];
                self::assertInstanceOf(ChoiceFormField::class, $input);
                $value ? $input->tick() : $input->untick();
            } else {
                $form[$name] = $value;
            }
        }

        return $this->browser->submit($form);
    }

    private function editPage(string $competitionId): Crawler
    {
        $crawler = $this->browser->request('GET', '/en/manage-event/' . $competitionId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-get-ready]');

        return $crawler;
    }

    /**
     * @return array<string, string> row key => done | todo | tip
     */
    private static function rows(Crawler $crawler): array
    {
        $rows = [];

        foreach ($crawler->filter('[data-get-ready-row]') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            $rows[$row->getAttribute('data-get-ready-row')] = $row->getAttribute('data-get-ready-state');
        }

        return $rows;
    }

    private function url(string $competitionId): string
    {
        return '/en/new-event/' . $competitionId . '/extras';
    }

    private function onlyRound(string $competitionId): string
    {
        $roundId = $this->database()->fetchOne('SELECT id FROM competition_round WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertIsString($roundId);

        return $roundId;
    }

    /**
     * Another round of the draft like $roundId - its id
     */
    private function copyRound(string $roundId, string $category, string $name, int $hoursAfter, bool $pick = false): string
    {
        $copyId = Uuid::uuid7()->toString();
        $this->database()->executeStatement(
            "INSERT INTO competition_round SELECT (jsonb_populate_record(NULL::competition_round, to_jsonb(cr) || jsonb_build_object('id', CAST(:copy AS UUID), 'category', CAST(:category AS TEXT), 'name', CAST(:name AS TEXT), 'slug', CAST(:copy AS TEXT), 'starts_at', cr.starts_at + CAST(:later AS INTERVAL), 'puzzle_format', CAST(:format AS TEXT), 'puzzles_to_solve', CASE WHEN :format = 'pick' THEN 1 END, 'team_size', CASE WHEN :category = 'team' THEN 4 END))).* FROM competition_round cr WHERE cr.id = :id",
            ['copy' => $copyId, 'category' => $category, 'name' => $name, 'later' => $hoursAfter . ' hours', 'format' => $pick ? 'pick' : 'total', 'id' => $roundId],
        );

        return $copyId;
    }

    /**
     * @return array<string, array{camera_mode: string, confirmation: string, join_open: bool}> round id => its online timing
     */
    private function onlineRounds(string $competitionId): array
    {
        $rounds = [];

        foreach (
            $this->database()->fetchAllAssociative(
                'SELECT o.round_id, o.camera_mode, o.confirmation, o.join_open FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id ORDER BY cr.starts_at',
                ['id' => $competitionId],
            ) as $row
        ) {
            /** @var array{round_id: string, camera_mode: string, confirmation: string, join_open: bool} $row */
            $rounds[$row['round_id']] = ['camera_mode' => $row['camera_mode'], 'confirmation' => $row['confirmation'], 'join_open' => $row['join_open']];
        }

        return $rounds;
    }

    /**
     * @return list<mixed> each online round's `asks_ready`, by start
     */
    private function asksReady(string $competitionId): array
    {
        return $this->database()->fetchFirstColumn('SELECT o.asks_ready FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id ORDER BY cr.starts_at', ['id' => $competitionId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function liveVideo(string $competitionId): array
    {
        return $this->database()->fetchAllAssociative('SELECT o.video_enabled, o.participants_see_each_other FROM online_round o JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = :id', ['id' => $competitionId]);
    }

    private function joinToken(string $competitionId): null|string
    {
        $token = $this->database()->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $competitionId]);

        return is_string($token) ? $token : null;
    }

    /**
     * @return list<string>
     */
    private function competitionIds(): array
    {
        return array_map(static fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $this->database()->fetchFirstColumn('SELECT id FROM competition'));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
