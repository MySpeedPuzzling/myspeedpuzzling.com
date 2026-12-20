<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The pages and answers of a solve recorded in advance (venue-parts.md §7): the person's own page and its API, the hosts'
 * list and check, the round's settings, the ticks at the personal links, the private address.
 */
final class AdvancePagesTest extends WebTestCase
{
    use CompeteApiRequests;
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const string RUNS = '/en/online-rounds/' . AdvanceRunScene::ROUND . '/advance';
    private const string SETTINGS = '/en/online-rounds/' . AdvanceRunScene::ROUND . '/settings';
    private const string PAGE = '/en/compete/' . AdvanceRunScene::TOKEN;

    private KernelBrowser $browser;
    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
        $this->scene = $this->scene();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testWhoMayNotSeesNothingOfIt(): void
    {
        $plain = $this->get($this->competePage());
        self::assertCount(0, $plain->filter('[data-compete-advance-cards]'));
        self::assertStringNotContainsString('in advance', $this->body());

        foreach (['GET' => $this->advancePage(), 'state' => $this->advanceApi('state')] as $url) {
            $this->get($url);
            self::assertResponseStatusCodeSame(404);
        }

        // The hosts chose somebody else: his page stays as it was
        $this->scene->allow(OnlineAdvanceAccess::Chosen);
        self::forgetCachedAccess($this->browser);
        self::assertCount(0, $this->get($this->competePage())->filter('[data-compete-advance-cards]'));
        $this->get($this->advancePage());
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePersonsWholeSolveOverTheirOwnPage(): void
    {
        $this->scene->allow(from: '2026-10-01');
        $cards = $this->get($this->competePage())->filter('[data-compete-advance-cards]');
        self::assertCount(1, $cards);
        self::assertStringContainsString('Solve %round% in advance', (string) $cards->attr('data-compete-panel-texts'));

        $page = $this->get($this->advancePage());
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertCount(1, $page->filter('[data-controller="advance-run"]'));
        $this->assertNeverThePuzzle();

        $device = ['deviceId' => AdvanceRunScene::DEVICE];
        self::postJson($this->browser, $this->advanceApi('prepare'), $device);
        self::assertResponseIsSuccessful();
        $state = $this->state();
        self::assertSame('prepared', $state['status']);
        self::assertIsString($state['code']);
        $runId = $state['id'];
        self::assertIsString($runId);

        // No consent, no picture of the box: no clock
        self::postJson($this->browser, $this->advanceApi('start'), [...$device, 'runId' => $runId]);
        self::assertRefusedWith('no_consent', $this->browser);
        self::postJson($this->browser, $this->advanceApi('events'), [...$device, 'runId' => $runId, 'events' => [$this->scene->body(Uuid::uuid7()->toString(), 'consent.given', $this->scene->nowMs())]]);
        self::assertResponseIsSuccessful();
        self::postJson($this->browser, $this->advanceApi('start'), [...$device, 'runId' => $runId]);
        self::assertRefusedWith('no_box_picture', $this->browser);

        self::postJson($this->browser, $this->advanceApi('media'), [...$device, 'runId' => $runId, 'kind' => 'start', 'takenMs' => $this->scene->nowMs(), 'bytes' => 1000, 'contentType' => 'image/jpeg']);
        self::assertResponseIsSuccessful();
        $signed = self::json($this->browser);
        self::assertIsString($signed['mediaId']);
        self::assertIsString($signed['url']);

        $run = $this->runOf($runId);
        $run = $this->scene->start($run);
        $this->scene->pass(40);
        $tap = $this->scene->body(Uuid::uuid7()->toString(), 'finish.button', $this->scene->nowMs());
        self::postJson($this->browser, $this->advanceApi('events'), [...$device, 'runId' => $runId, 'events' => [$tap]]);
        self::assertResponseIsSuccessful();
        self::assertSame([$tap['id']], self::json($this->browser)['acks']);

        self::postJson($this->browser, $this->advanceApi('send'), [...$device, 'runId' => $runId, 'note' => '']);
        self::assertRefusedWith('undo_open', $this->browser);
        $this->scene->pass(15);
        self::postJson($this->browser, $this->advanceApi('send'), [...$device, 'runId' => $runId, 'note' => 'Hello']);
        self::assertResponseIsSuccessful();
        self::assertSame('sent', $this->state()['status']);
        $this->get($this->advancePage());
        self::assertResponseIsSuccessful();
        $this->assertNeverThePuzzle();

        // On the day: the round page says it, and the API says the same
        $this->scene->roundRan(1);
        self::forgetCachedAccess($this->browser);
        $cards = $this->get($this->competePage())->filter('[data-compete-advance-cards]');
        self::assertStringContainsString('You have solved this round already.', (string) $cards->attr('data-compete-panel-texts'));
        $this->get(self::api(AdvanceRunScene::TOKEN, 'state'));
        self::assertTrue(self::json($this->browser)['solvedInAdvance'] ?? null, $this->body());
        self::assertNotNull($run->startedAtMs);
    }

    /**
     * Back from the recording: the page asks how its cards are now - and whoever has none is told what an unknown round is
     */
    public function testTheCardsAreReadAgain(): void
    {
        $cardsUrl = '/api/compete/' . AdvanceRunScene::TOKEN . '/advance-cards/en';
        $this->get('/api/compete/' . AdvanceRunScene::TOKEN . '/advance/' . Uuid::uuid7()->toString());
        $unknown = $this->body();
        $this->get($cardsUrl);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($unknown, $this->body());

        $this->scene->allow();
        self::forgetCachedAccess($this->browser);
        $mount = $this->get($this->competePage())->filter('[data-compete-advance-cards]');
        self::assertSame($cardsUrl, $mount->attr('data-compete-advance-cards-url'));
        $this->get($cardsUrl);
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertSame(json_decode((string) $mount->attr('data-compete-advance-cards'), true), self::json($this->browser)['cards']);

        // The links of the answer are in the language of the page that asks
        $czech = $this->get('/soutezit/' . AdvanceRunScene::TOKEN)->filter('[data-compete-advance-cards]');
        $this->get((string) $czech->attr('data-compete-advance-cards-url'));
        self::assertStringContainsString('/soutezit/', stripslashes($this->body()));
        self::assertSame(json_decode((string) $czech->attr('data-compete-advance-cards'), true), self::json($this->browser)['cards']);

        $this->scene->sent();
        $this->get($cardsUrl);
        $cards = self::json($this->browser)['cards'];
        self::assertIsArray($cards);
        self::assertIsArray($cards[0]);
        self::assertSame('sent', $cards[0]['status']);
    }

    /**
     * Ready with the box and the code, and the round begins: they read why, not "that did not work"
     */
    public function testAStartAfterTheRoundHasBegunSaysWhy(): void
    {
        $this->scene->allow();
        $run = $this->scene->prepare();
        $this->scene->roundRan(1);
        self::forgetCachedAccess($this->browser);

        self::postJson($this->browser, $this->advanceApi('start'), ['deviceId' => AdvanceRunScene::DEVICE, 'runId' => $run->id->toString()]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('round_started', self::json($this->browser)['error']);

        $this->get($this->advancePage());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"problem":"round_started"', $this->body());
        $this->get('/api/compete/' . AdvanceRunScene::TOKEN . '/advance-cards/en');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Another try stands open only as long as it can be taken
     */
    public function testAnotherTryIsOpenUntilTheRoundStarts(): void
    {
        $this->scene->allow();
        $run = $this->scene->refuse($this->scene->sent());
        $status = function (): mixed {
            $this->get('/api/compete/' . AdvanceRunScene::TOKEN . '/advance-cards/en');
            $cards = self::json($this->browser)['cards'];
            self::assertIsArray($cards);
            self::assertIsArray($cards[0]);
            self::assertSame(AdvanceRunScene::ROUND, $cards[0]['round']);

            return $cards[0]['status'];
        };
        self::assertSame('refused', $status());

        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        self::assertSame('open', $status());
        $this->scene->roundRan(1);
        self::assertSame('refused', $status());
    }

    /**
     * Nobody to wait for, and no alarm about a page never opened (control_rows.js)
     */
    public function testTheControlRoomKnowsWhoSolvedInAdvance(): void
    {
        $this->scene->allow();
        $this->scene->sent();
        $this->scene->running(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $page = $this->get('/en/online-rounds/' . AdvanceRunScene::ROUND . '/control');
        $state = json_decode($page->filter('[data-online-control-target="initialState"]')->text(normalizeWhitespace: false), true);
        self::assertIsArray($state);
        self::assertIsArray($state['participants']);
        $ahead = [];

        foreach ($state['participants'] as $participant) {
            self::assertIsArray($participant);
            self::assertIsString($participant['participantId']);
            $ahead[$participant['participantId']] = $participant['ahead'] ?? null;
        }

        self::assertSame(
            [AdvanceRunScene::PERSON => 'solved', OnlineRoundsFixture::PARTICIPANT_CONNECTED => 'solving'],
            array_intersect_key(array_filter($ahead), [AdvanceRunScene::PERSON => true, OnlineRoundsFixture::PARTICIPANT_CONNECTED => true]),
        );
        self::assertCount(2, array_filter($ahead), 'everybody else as ever');
    }

    /**
     * Who waits longest is whoever sent it first, however early another began
     */
    public function testTheListToCheckIsInTheOrderOfTheSending(): void
    {
        $this->scene->allow();
        $early = $this->scene->running();
        $this->scene->sent(60, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $this->scene->done($early, 1800);
        $this->scene->pass(15);
        $this->scene->send($early);

        self::assertSame(
            [OnlineRoundsFixture::PARTICIPANT_CONNECTED, AdvanceRunScene::PERSON],
            array_map(
                static fn (array $row): string => $row['run']->onlineEntry->entry->participant->id->toString(),
                self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHosts::class)->lists(AdvanceRunScene::ROUND)['to_check'],
            ),
        );
    }

    public function testTheApiTakesNothingThatIsNotOnes(): void
    {
        $this->scene->allow();
        $run = $this->scene->prepare(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $device = ['deviceId' => AdvanceRunScene::DEVICE, 'runId' => $run->id->toString()];

        foreach (['start' => [], 'events' => ['events' => []], 'send' => []] as $endpoint => $body) {
            self::postJson($this->browser, $this->advanceApi($endpoint), [...$device, ...$body]);
            self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode(), $endpoint);
            self::assertStringNotContainsString($run->code, $this->body());
        }

        $this->browser->request('GET', '/api/compete/' . AdvanceRunScene::TOKEN . '/advance/' . Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', '/api/compete/2222222222222222222222/advance/' . AdvanceRunScene::ROUND . '/state');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyHostsSeeTheRecordingsAndDecide(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $check = self::RUNS . '/' . $run->id->toString();

        foreach ([self::RUNS, $check] as $url) {
            $this->get($url);
            self::assertResponseRedirects();
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([self::RUNS, $check] as $url) {
            $this->get($url);
            self::assertResponseStatusCodeSame(403);
        }

        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $list = $this->get(self::RUNS);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Arthur Anonymous', $list->filter('[data-advance-list="to_check"]')->text());
        self::assertStringContainsString('00:30:00', $list->filter('[data-advance-list="to_check"]')->text());

        $page = $this->get($check);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-controller="advance-check"]'), 'the pictures with the clock, no video needed');
        self::assertCount(1, $page->filter('[data-advance-box]'));
        self::assertCount(1, $page->filter('[data-advance-finish]'));
        self::assertStringContainsString(AdvanceRunScene::NOTE, $page->filter('[data-advance-note]')->text());
        // Filmed for one minute of thirty: said, and looked at before it is accepted
        self::assertCount(1, $page->filter('[data-advance-look="gaps"]'));
        self::assertGreaterThan(0, $page->filter('[data-advance-gaps] li')->count());

        $this->browser->submit($page->filter('[data-advance-accept]')->form());
        $this->browser->followRedirect();
        self::assertSame(OnlineAdvanceRunStatus::Sent, $this->runOf($run->id->toString())->status, 'not without "I have looked"');

        $page = $this->get($check);
        $this->browser->submit($page->filter('[data-advance-accept]')->form(), ['looked' => '1', 'time' => '29:50']);
        self::assertResponseRedirects(self::RUNS);
        $list = $this->browser->followRedirect();
        self::assertStringContainsString('00:29:50', $list->filter('[data-advance-list="accepted"]')->text());

        // … and a change of mind
        $page = $this->get($check);
        self::assertResponseIsSuccessful();
        $this->browser->submit($page->filter('[data-advance-refuse]')->form(), ['reason' => 'The <b>table</b> was not in the picture.']);
        $this->browser->followRedirect();
        $page = $this->get($check);
        self::assertStringContainsString('The <b>table</b> was not', $page->filter('[data-advance-reason]')->text());
        $this->browser->submit($page->filter('[data-advance-another]')->form());
        self::assertNotNull($this->runOf($run->id->toString())->anotherTryAt);

        // The person reads the reason and may go again
        $this->get($this->advancePage());
        self::assertResponseIsSuccessful();
        self::postJson($this->browser, $this->advanceApi('prepare'), ['deviceId' => AdvanceRunScene::DEVICE]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($run->id->toString(), $this->state()['id']);
    }

    /**
     * Once the round has started a refused person can neither join it nor record again: said before the host refuses. And
     * whoever took the consent back meanwhile can not be accepted - the page says why, refusing stays possible
     */
    public function testTheHostIsToldBeforeRefusingAndWhyNothingCanBeAccepted(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $url = self::RUNS . '/' . $run->id->toString();
        $page = $this->get($url);
        self::assertCount(1, $page->filter('[data-advance-refuse]'));
        self::assertCount(0, $page->filter('[data-advance-refuse-warning]'), 'they can still solve it live');

        $this->scene->roundRan(1);
        $page = $this->get($url);
        self::assertStringContainsString('can neither solve it live nor record it again', $page->filter('[data-advance-refuse] [data-advance-refuse-warning]')->text());
        self::assertCount(1, $page->filter('[data-advance-accept]'));

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET online_media_consent_withdrawn_at = ' . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . ' WHERE id = :id', ['id' => AdvanceRunScene::PERSON]);
        $page = $this->get($url);
        self::assertStringContainsString('no longer agree to being recorded', $page->filter('[data-advance-withdrawn]')->text());
        self::assertCount(0, $page->filter('[data-advance-accept]'));
        self::assertCount(1, $page->filter('[data-advance-refuse]'));
    }

    public function testAHostReadsThatTheyAreSolvingInsteadOfAButtonThatEndsIt(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $page = $this->get(self::RUNS . '/' . $run->id->toString());
        self::assertCount(0, $page->filter('[data-advance-another], [data-advance-drop]'));
        self::assertStringContainsString('They are solving right now', $page->filter('[data-advance-solving-now]')->text());
        self::assertCount(0, $page->filter('[data-advance-result]'), 'never "Not finished" of somebody at their table');
        self::assertStringNotContainsString('about 0 pictures', $page->filter('[data-advance-check]')->text());

        $this->scene->pass(31 * 60);
        $page = $this->get(self::RUNS . '/' . $run->id->toString());
        self::assertCount(0, $page->filter('[data-advance-solving-now]'));

        self::assertStringContainsString('lose this solve', (string) $page->filter('[data-advance-drop]')->attr('data-mng-confirm-text'));
        self::assertStringContainsString('until they start the new try', (string) $page->filter('[data-advance-another]')->attr('data-mng-confirm-text'));

        // They came back while the host was reading the question
        $this->scene->event($run, 'page.visible');
        $this->browser->submit($page->filter('[data-advance-another]')->form());
        self::assertNull($this->runOf($run->id->toString())->anotherTryAt);
        self::assertStringContainsString('They are solving right now', $this->browser->followRedirect()->text());
    }

    public function testTheHostReadsThatItWasSentAfterAnotherTryAndMayAcceptIt(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $url = self::RUNS . '/' . $run->id->toString();
        $question = (string) $this->get($url)->filter('[data-advance-another]')->attr('data-mng-confirm-text');
        self::assertStringContainsString('Then you decide about it', $question, 'the solve is not lost yet');
        $this->scene->another($run);
        self::assertStringContainsString('If they still send this one, you decide.', $this->get(self::RUNS)->filter('[data-advance-list="dropped"]')->text());

        $this->scene->done($run, 2000);
        $this->scene->pass(15);
        $this->scene->send($run);
        self::assertStringContainsString('Sent after another try was given', $this->get(self::RUNS)->filter('[data-advance-list="to_check"]')->text());
        $page = $this->get($url);
        self::assertStringContainsString('Accept it and the other try is closed', $page->filter('[data-advance-after-another]')->text());
        $this->browser->submit($page->filter('[data-advance-accept]')->form(), ['looked' => '1']);
        self::assertResponseRedirects(self::RUNS);
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->runOf($run->id->toString())->status);
        self::assertCount(0, $this->get($url)->filter('[data-advance-after-another]'));
    }

    /**
     * What they sent stays readable beside the host's correction
     */
    public function testAfterACorrectionTheHostStillReadsWhatWasSent(): void
    {
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent());
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $url = self::RUNS . '/' . $run->id->toString();
        self::assertCount(0, $this->get($url)->filter('[data-advance-sent-result]'), 'nothing was corrected');

        $this->scene->accept($run, seconds: 1750);
        $page = $this->get($url);
        self::assertStringContainsString('00:29:10', $page->filter('[data-advance-result]')->text());
        self::assertStringContainsString('00:30:00', $page->filter('[data-advance-sent-result]')->text());
        self::assertStringContainsString('00:30:00', $this->get(self::RUNS)->filter('[data-advance-list="accepted"] [data-advance-sent-result]')->text());
    }

    /**
     * It will not come in by itself: not among the awaited ones, and said where the host waits for it
     */
    public function testAResultThatCouldNotComeInIsSaidAtTheDesk(): void
    {
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_advance_run SET release_problem = 'other_result' WHERE id = :run", ['run' => $run->id->toString()]);
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $desk = $this->get('/en/manage-round-results/' . AdvanceRunScene::ROUND);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $desk->filter('[data-advance-held]'));
        $problem = $desk->filter('[data-advance-held-problem]')->text();
        self::assertStringContainsString('Arthur Anonymous', $problem);
        self::assertStringContainsString('There is already another result', $problem);
        self::assertSame([], self::getContainer()->get(\SpeedPuzzling\Web\Query\GetOnlineAdvanceRounds::class)->heldEntries(AdvanceRunScene::ROUND));
    }

    /**
     * The result that counts is the same everywhere: the host's list, their page, the person's page
     */
    public function testAResultCorrectedToPiecesIsShownEverywhere(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $this->scene->decide($run, accept: true, pieces: 480);

        $this->get(self::api(AdvanceRunScene::TOKEN, 'advance/' . AdvanceRunScene::ROUND));
        $result = $this->state()['result'];
        self::assertIsArray($result);
        self::assertSame(['seconds' => null, 'piecesPlaced' => 480, 'piecesLeft' => null], $result);

        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);

        foreach ([self::RUNS => '[data-advance-run] li:first-child', self::RUNS . '/' . $run->id->toString() => '[data-advance-result]'] as $url => $where) {
            $shown = $this->get($url)->filter($where)->text();
            self::assertStringContainsString('480 pieces placed', $shown);
            self::assertStringNotContainsString('00:30:00', $shown);
        }
    }

    /**
     * "150 pieces left" in the clock's size was cut off on every screen: only a time is set as a clock
     */
    public function testWordsAreNeverSetInTheSizeOfAClock(): void
    {
        $this->scene->allow();
        $results = $this->get($this->advancePage())->filter('[data-advance-field="result"]');
        self::assertGreaterThan(4, $results->count());

        foreach ($results as $result) {
            self::assertInstanceOf(\DOMElement::class, $result);
            self::assertStringNotContainsString('compete-clock', $result->getAttribute('class'));
        }
    }

    /**
     * Silent for half an hour and replaced: nobody is "solving right now" there, though its clock has time left
     */
    public function testARunLeftBehindAndReplacedDoesNotCount(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $page = $this->get(self::RUNS);
        self::assertSame(['dropped'], $page->filter('[data-advance-list]')->extract(['data-advance-list']));
        self::assertCount(1, $page->filter('[data-advance-list="dropped"] [data-advance-run]'));
        $this->get(self::RUNS . '/' . $run->id->toString());
        self::assertResponseIsSuccessful();
    }

    public function testARunThatWasNeverSentIsListedAndDropped(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        self::assertCount(1, $this->get(self::RUNS)->filter('[data-advance-list="going"] [data-advance-run]'));
        $this->scene->pass(4000);
        self::assertCount(1, $this->get(self::RUNS)->filter('[data-advance-list="not_sent"] [data-advance-run]'));
        $page = $this->get(self::RUNS . '/' . $run->id->toString());
        self::assertCount(0, $page->filter('[data-advance-accept]'));
        $this->browser->submit($page->filter('[data-advance-drop]')->form());
        self::assertSame(OnlineAdvanceRunStatus::Dropped, $this->runOf($run->id->toString())->status);
    }

    public function testTheSettingsTheTicksAndThePrivateAddress(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_round SET camera_mode = 'none' WHERE round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $page = $this->get(self::SETTINGS);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-advance-no-recording]'), 'a simple timer records nothing');

        $this->browser->submit($page->filter('#online-advance form')->form(), ['access' => 'chosen', 'from' => '2026-10-10', 'limit' => '']);
        self::assertResponseRedirects(self::SETTINGS . '#online-advance');
        $links = $this->get('/en/online-competitions/' . AdvanceRunScene::COMPETITION . '/links');
        self::assertResponseIsSuccessful();
        $form = $links->filter('[data-advance-people] form');
        self::assertCount(1, $form);
        self::assertStringNotContainsString('Nora Notoken', $form->text(), 'not entered in the round');
        $tick = ['_token' => $form->filter('[name="_token"]')->attr('value'), 'shown' => [AdvanceRunScene::PERSON], 'chosen' => [AdvanceRunScene::PERSON]];

        // Nobody is allowed what nothing records, and the host reads why
        foreach (['none' => [], 'required' => [AdvanceRunScene::PERSON]] as $camera => $allowed) {
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE online_round SET camera_mode = :camera WHERE round_id = :round', ['camera' => $camera, 'round' => AdvanceRunScene::ROUND]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->browser->request('POST', (string) $form->attr('action'), $tick);
            self::assertResponseRedirects();
            $links = $this->get('/en/online-competitions/' . AdvanceRunScene::COMPETITION . '/links');
            self::assertSame($allowed, $links->filter('[data-advance-people] [name="chosen[]"][checked]')->extract(['value']));
            self::assertSame($camera === 'none', str_contains($this->body(), 'This round cannot be solved in advance.'));
        }

        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_round SET camera_mode = 'none' WHERE round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        foreach (['someday', '2026-13-40'] as $day) {
            $this->browser->submit($this->get(self::SETTINGS)->filter('#online-advance form')->form(), ['access' => 'everybody', 'from' => $day]);
            $this->browser->followRedirect();
            self::assertSame('chosen', $this->advanceAccess());
        }

        $this->browser->submit($this->get(self::SETTINGS)->filter('#online-advance form')->form(), ['access' => 'link', 'from' => '', 'limit' => '5']);
        // A simple timer records nothing: the address is not handed out, and it answers nothing
        self::assertCount(0, $this->get(self::SETTINGS)->filter('[data-advance-address]'));
        $this->get('/en/solve-ahead/' . $this->address());
        self::assertResponseStatusCodeSame(404);

        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_round SET camera_mode = 'required' WHERE round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $page = $this->get(self::SETTINGS);
        self::assertCount(1, $page->filter('[data-advance-address]'));
        $address = $this->address();
        $this->browser->submit($page->filter('[name="renew"]')->form());
        self::assertNotSame($address, $this->address());
        $this->get('/en/solve-ahead/' . $address);
        self::assertResponseStatusCodeSame(404);

        // The round's own settings form never touches it
        $this->browser->submit($this->get(self::SETTINGS)->filter('form[name]')->first()->form());
        self::assertSame('link', $this->advanceAccess());
    }

    /**
     * Without the time-lapse (the privacy policy says nothing of the typed name then, venue.md §7) the private address
     * answers like one that never was, no host is offered it, and the handler keeps neither a name nor a permission
     */
    public function testWithoutTheTimeLapseThePrivateAddressKeepsNothing(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $url = '/en/solve-ahead/' . $this->address();
        $page = $this->get($url);
        self::assertResponseIsSuccessful();
        $token = $page->filter('[name="_token"]')->attr('value');

        $this->overrideFeatureFlagEnvValue('ONLINE_TIMELAPSE', '0');
        $this->get($url);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', $url, ['_token' => $token, 'name' => 'Arthur Anonymous', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_ADVANCE_TOKEN]);
        self::assertResponseStatusCodeSame(404);

        foreach ([['Arthur Anonymous', null], [null, AdvanceRunScene::HOST]] as [$name, $playerId]) {
            try {
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToSolveInAdvance(Uuid::uuid7()->toString(), AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $name, $playerId, OnlineToken::generate()));
                self::fail('Nothing can be recorded, so nothing is asked for');
            } catch (OnlineAdvanceRefused $refused) {
                self::assertSame(OnlineAdvanceRefused::NO_RECORDING, $refused->reason);
            }
        }

        $database = self::getContainer()->get(Connection::class);
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM online_advance_request'));
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM online_advance_permission'));

        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);

        foreach ([self::SETTINGS, self::RUNS] as $hostPage) {
            $shown = $this->get($hostPage);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $shown->filter('[data-advance-no-recording]'), $hostPage);
            self::assertCount(0, $shown->filter('[data-advance-address]'), $hostPage);
            self::assertStringNotContainsString('/solve-ahead/', $this->body(), $hostPage);
        }
    }

    /**
     * The address says nothing about who takes part: the same answer for a name of the event, a name nobody has and a name
     * somebody signed in holds
     */
    public function testThePrivateAddressTellsNothingAndWaitsForAHost(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $url = '/en/solve-ahead/' . $this->address();
        $said = [];
        $waiting = [];

        foreach (['Arthur Anonymous', 'Olivia Online', 'Somebody Unknown', 'Nora <i>Notoken</i>'] as $name) {
            $page = $this->get($url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Arthur', $this->body());
            $this->assertNeverThePuzzle();
            $this->browser->request('POST', $url, ['_token' => $page->filter('[name="_token"]')->attr('value'), 'name' => $name, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_ADVANCE_TOKEN]);
            self::assertResponseRedirects();
            $waiting[$name] = (string) $this->browser->getResponse()->headers->get('Location');
            $this->browser->followRedirect();
            self::assertSelectorExists('[data-advance-wait="pending"]');
            $said[] = str_replace([$name, htmlspecialchars($name), basename($waiting[$name])], '', $this->browser->getCrawler()->filter('[data-advance-wait]')->text());
        }

        self::assertCount(1, array_unique($said));

        $page = $this->get($url);
        $this->browser->submit($page->filter('[data-advance-ask] form')->form(), ['name' => ' ']);
        self::assertResponseStatusCodeSame(422);

        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        // Told by the bell, once whatever the number of names, and without any of them
        $bell = $this->get('/en/notifications')->filter('[data-testid="advance-asked-notification"]');
        self::assertCount(1, $bell);
        self::assertStringContainsString('asks to solve', $bell->text());
        self::assertStringNotContainsString('Arthur', $bell->text());
        $list = $this->get(self::RUNS);
        self::assertCount(4, $list->filter('[data-advance-request]'));
        self::assertStringContainsString('Nora <i>Notoken</i>', $list->filter('[data-advance-requests]')->text());
        $this->answer($list, 'Arthur Anonymous', 'yes', AdvanceRunScene::PERSON);
        $this->answer($this->get(self::RUNS), 'Somebody Unknown', 'yes', 'new');
        $this->answer($this->get(self::RUNS), 'Nora', 'no');

        $this->get($waiting['Arthur Anonymous']);
        self::assertResponseRedirects($this->competePage());
        self::assertCount(1, $this->get($this->competePage())->filter('[data-compete-advance-cards]'));
        $this->get($waiting['Somebody Unknown']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/en/compete/', (string) $this->browser->getResponse()->headers->get('Location'));
        $this->get($waiting['Nora <i>Notoken</i>']);
        self::assertSelectorExists('[data-advance-wait="answered"]');

        // The round has started: the address is closed
        $this->scene->roundRan(1);
        $this->get($url);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The address of each of these pages opens it: never sent to the analytics nor carried by the feedback link
     */
    public function testTheirAddressesLeaveNoTraceOutside(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $this->browser->disableReboot();
        // Empty in the test environment - set, so "no analytics" cannot pass by itself
        self::getContainer()->get(\Twig\Environment::class)->addGlobal('ga_tracking', 'G-TESTING');
        $this->get('/en/contact');
        self::assertStringContainsString('G-TESTING', $this->body(), 'control');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $ask = '/en/solve-ahead/' . $this->address();
        $page = $this->get($ask);
        $pages = [$ask, '/en/solve-ahead/ThisAddressWasNever123'];
        $this->browser->request('POST', $ask, ['_token' => $page->filter('[name="_token"]')->attr('value'), 'name' => 'Arthur Anonymous', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_ADVANCE_TOKEN]);
        $pages[] = (string) $this->browser->getResponse()->headers->get('Location');
        $this->scene->allow();
        $pages[] = $this->advancePage();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        foreach ($pages as $url) {
            $page = $this->get($url);
            self::assertStringNotContainsString('G-TESTING', $this->body(), $url);

            foreach ($page->filter('a[href*="feedback"]')->each(static fn (Crawler $link): string => (string) $link->attr('href')) as $href) {
                self::assertStringNotContainsString('url=', $href, $url);
            }
        }
    }

    /**
     * Whoever solved it in advance is at the check-in like everybody whose phone never came: "ask a host" for their name
     * alone would tell
     */
    public function testTheCheckInKnowsNothingOfARecording(): void
    {
        $candidates = fn (): array => self::getContainer()->get(\SpeedPuzzling\Web\Query\GetVenueNameCandidates::class)->ofCompetition(AdvanceRunScene::COMPETITION);
        $before = $candidates();
        self::assertNotEmpty(array_filter($before, static fn (array $one): bool => $one['id'] === AdvanceRunScene::PERSON && $one['used'] === false));
        $this->scene->allow();
        $this->scene->accept($this->scene->sent());

        self::assertSame($before, $candidates());
    }

    public function testASignedInPersonOfTheRoundGoesStraightToTheirOwnPage(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->get('/en/solve-ahead/' . $this->address());
        $this->browser->submit($page->filter('[data-advance-ask] form')->form());
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * "Was this your first try?" on the page of the solve: asked of a player with an account only, never answered for them,
     * kept with the recording and changed on the same page
     */
    public function testTheFirstTryIsAskedOnTheirOwnPage(): void
    {
        $api = static fn (string $endpoint, string $token = OnlineRoundsFixture::TOKEN_CONNECTED): string => self::api($token, 'advance/' . AdvanceRunScene::ROUND . ($endpoint === '' ? '' : '/' . $endpoint));
        $this->scene->allow();
        $this->get($api('', AdvanceRunScene::TOKEN));
        self::assertFalse(self::json($this->browser)['asksFirstTry'] ?? null, 'a name without an account has no profile');
        $this->get($api(''));
        self::assertTrue(self::json($this->browser)['asksFirstTry'] ?? null);

        $run = $this->scene->running(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $this->scene->done($run, participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $this->scene->pass(15);
        $body = ['deviceId' => AdvanceRunScene::DEVICE, 'runId' => $run->id->toString()];
        self::postJson($this->browser, $api('send'), [...$body, 'note' => '', 'firstTry' => 'yes']);
        self::assertResponseStatusCodeSame(422);
        // A page of before knows nothing of the question
        self::postJson($this->browser, $api('send'), [...$body, 'note' => '']);
        self::assertResponseIsSuccessful();
        self::assertSame(['sent', null], [$this->state()['status'], $this->state()['firstTry']]);

        foreach ([true, false] as $answer) {
            self::postJson($this->browser, $api('first-try'), [...$body, 'firstTry' => $answer]);
            self::assertResponseIsSuccessful();
            self::assertSame(['sent', $answer], [$this->state()['status'], $this->state()['firstTry']]);
        }

        self::postJson($this->browser, $api('first-try'), $body);
        self::assertResponseStatusCodeSame(422);
        self::postJson($this->browser, $api('first-try', AdvanceRunScene::TOKEN), [...$body, 'firstTry' => true]);
        self::assertResponseStatusCodeSame(403);

        // The person said their results stay off the profile
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET online_result_to_profile = false WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::forgetCachedAccess($this->browser);
        $this->get($api(''));
        self::assertFalse(self::json($this->browser)['asksFirstTry'] ?? null);

        // Not a word of it for the hosts
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE online_advance_run SET first_try = true');
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);

        foreach ([self::RUNS, self::RUNS . '/' . $run->id->toString(), '/en/online-rounds/' . AdvanceRunScene::ROUND . '/live.json', '/en/online-rounds/' . AdvanceRunScene::ROUND . '/review'] as $hosts) {
            $this->get($hosts);
            self::assertResponseIsSuccessful($hosts);
            self::assertDoesNotMatchRegularExpression('/first[ _-]?try/i', $this->body(), $hosts);
        }
    }

    public function testAnAcceptAfterTheEndSaysThatItBecomesOfficialNow(): void
    {
        $this->scene->allow();
        $sent = [5 => $this->scene->sent(), 61 => $this->scene->sent(participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED)];
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);

        foreach ([5 => 'It becomes official after the round has ended.', 61 => 'It becomes official in a moment.'] as $minutes => $said) {
            $run = $sent[$minutes];
            $this->scene->roundRan($minutes);
            $page = $this->get(self::RUNS . '/' . $run->id->toString());
            $this->browser->submit($page->filter('[data-advance-accept]')->form(), ['looked' => '1']);
            $this->browser->followRedirect();
            self::assertStringContainsString('Accepted. ' . $said, $this->body());
        }
    }

    public function testTheDeskAndTheListSayHowManyResultsWait(): void
    {
        $this->scene->allow();
        $this->scene->accept($this->scene->sent());
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $desk = $this->get('/en/manage-round-results/' . AdvanceRunScene::ROUND);
        self::assertResponseIsSuccessful();
        self::assertSame('1', $desk->filter('[data-advance-held]')->attr('data-advance-held'));
        // The question before publishing does not call them missing (missingAtPublish())
        self::assertMatchesRegularExpression('/^\["participant_round:[0-9a-f-]{36}"\]$/', (string) $desk->filter('[data-advance-held]')->attr('data-advance-held-entries'));
        self::assertStringContainsString('1 result comes in after the end.', $desk->filter('[data-advance-held]')->text());
        self::assertCount(0, $this->get(self::RUNS)->filter('[data-advance-release]'), 'the round has not been yet');
    }

    /**
     * Put off and its date left as it was: the recordings would go 30 days after the old one - said while there are some
     */
    public function testTheHostIsToldToChangeTheDateOfARoundThatWasPutOff(): void
    {
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent());
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        self::assertCount(0, $this->get(self::RUNS)->filter('[data-advance-not-run]'), 'the day is still to come');

        $planned = self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now()->modify('-2 days');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['at' => $planned->format('Y-m-d H:i:s'), 'id' => AdvanceRunScene::ROUND]);
        $deletedFrom = $planned->modify('+60 minutes +30 days')->format('j F Y');
        self::assertStringContainsString('deleted from ' . $deletedFrom, $this->get(self::RUNS)->filter('[data-advance-not-run]')->text());

        $this->scene->refuse($run);
        self::assertCount(0, $this->get(self::RUNS)->filter('[data-advance-not-run]'), 'nothing waits for a host');
    }

    private function answer(Crawler $list, string $name, string $answer, string $person = ''): void
    {
        $row = $list->filter('[data-advance-request]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $name));
        self::assertCount(1, $row, $name);
        $this->browser->submit($row->filter('button[value="' . $answer . '"]')->form(), ['person' => $person]);
        self::assertResponseRedirects(self::RUNS);
    }

    private static function assertRefusedWith(string $error, KernelBrowser $browser): void
    {
        self::assertSame(409, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        self::assertSame($error, self::json($browser)['error'] ?? null);
    }

    private function assertNeverThePuzzle(): void
    {
        $name = self::getContainer()->get(Connection::class)->fetchOne('SELECT name FROM puzzle WHERE id = (SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :round)', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($name);
        self::assertStringNotContainsString($name, $this->body());
    }

    private function get(string $url): Crawler
    {
        return $this->browser->request('GET', $url);
    }

    private function body(): string
    {
        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @return array<string, mixed> the run of the answer's state
     */
    private function state(): array
    {
        return $this->object('run');
    }

    /**
     * @return array<string, mixed>
     */
    private function object(string $key): array
    {
        $value = self::json($this->browser)[$key] ?? null;
        self::assertIsArray($value, $this->body());

        /** @var array<string, mixed> $value */
        return $value;
    }

    private function runOf(string $runId): OnlineAdvanceRun
    {
        return self::getContainer()->get(OnlineAdvanceRunRepository::class)->get($runId);
    }

    private function advanceAccess(): string
    {
        $access = self::getContainer()->get(Connection::class)->fetchOne('SELECT advance_access FROM online_round WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($access);

        return $access;
    }

    private function address(): string
    {
        $token = self::getContainer()->get(Connection::class)->fetchOne('SELECT advance_token FROM online_round WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($token);

        return $token;
    }

    private function competePage(): string
    {
        return self::PAGE;
    }

    private function advancePage(): string
    {
        return self::PAGE . '/advance/' . AdvanceRunScene::ROUND;
    }

    private function advanceApi(string $endpoint): string
    {
        return self::api(AdvanceRunScene::TOKEN, 'advance/' . AdvanceRunScene::ROUND . '/' . $endpoint);
    }
}
