<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeNoticeRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Tests\SuspiciousTimeQueueCases;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeQueueTab;
use SpeedPuzzling\Web\Value\SuspiciousTimeReasonCode;
use SpeedPuzzling\Web\Value\SuspiciousTimeReplyAnswer;
use SpeedPuzzling\Web\Value\SuspiciousTimeResponse;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/suspicious-time-review.md, "Moderator queue": /admin/time-verification for admins and community
 * moderators, nobody else.
 */
final class TimeVerificationControllerTest extends WebTestCase
{
    use SuspiciousTimeQueueCases;

    /**
     * @return iterable<string, array{string}>
     */
    public static function actions(): iterable
    {
        yield 'mark' => ['/admin/time-verification/' . SuspiciousTimesFixture::CASE_PENDING_FAST . '/mark'];
        yield 'trust' => ['/admin/time-verification/' . SuspiciousTimesFixture::CASE_PENDING_FAST . '/trust'];
        yield 'keep' => ['/admin/time-verification/' . SuspiciousTimesFixture::CASE_MARKED . '/keep'];
        yield 'slow threshold' => ['/admin/time-verification/puzzles/' . SuspiciousTimesFixture::PUZZLE_ORCHARD . '/slow-threshold'];
    }

    /**
     * @return iterable<string, array{SuspiciousTimeQueueTab}>
     */
    public static function tabs(): iterable
    {
        foreach (SuspiciousTimeQueueTab::cases() as $tab) {
            yield $tab->value => [$tab];
        }
    }

    public function testAdminReachesTheQueue(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/time-verification');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Time verification');
    }

    public function testModeratorReachesTheQueueAndSeesItInTheMenu(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/time-verification');

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a.dropdown-item[href="/admin/time-verification"]');
        self::assertCount(1, $link);
        // Two pending cases in the fixtures
        self::assertStringContainsString('Time verification 2', preg_replace('/\s+/', ' ', $link->text()) ?? '');
    }

    public function testRegularPlayerIsForbiddenAndDoesNotSeeTheLink(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/time-verification');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('a[href="/admin/time-verification"]'));
    }

    public function testGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/admin/time-verification');

        self::assertResponseRedirects('/login?return=/admin/time-verification');
    }

    #[DataProvider('actions')]
    public function testActionsAreForbiddenToRegularPlayers(string $path): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', $path, ['_token' => 'whatever']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNothingDecided($browser);
    }

    #[DataProvider('actions')]
    public function testActionsSendGuestsToSignIn(string $path): void
    {
        $browser = self::createClient();

        $browser->request('POST', $path, ['_token' => 'whatever']);

        self::assertResponseRedirects();
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
        $this->assertNothingDecided($browser);
    }

    #[DataProvider('actions')]
    public function testActionsNeedAValidCsrfToken(string $path): void
    {
        $browser = $this->signedInModerator();

        $browser->request('POST', $path, ['_token' => 'forged']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertNothingDecided($browser);
    }

    #[DataProvider('tabs')]
    public function testEveryTabRendersWithoutTheWordSuspicious(SuspiciousTimeQueueTab $tab): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // Something on every tab: a reply, a trusted case, a decision
        $this->answerTheMarkedTimeIsCorrect($browser);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO suspicious_time_decision (id, decision, decided_at, puzzle_id, reasons_shown, snapshot) VALUES (gen_random_uuid(), 'pieces_confirmed', " . TestClock::SQL_NOW . ", :puzzleId, '[]', '{}')",
            ['puzzleId' => SuspiciousTimesFixture::PUZZLE_HARBOUR],
        );

        $crawler = $browser->request('GET', '/admin/time-verification?tab=' . $tab->value);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($tab->label(), $crawler->filter('[data-testid="time-verification-tabs"] [aria-current="page"]')->text());
        self::assertStringNotContainsStringIgnoringCase('suspic', $crawler->filter('main')->text());
        self::assertStringNotContainsStringIgnoringCase('suspect', $crawler->filter('main')->text());
    }

    public function testTheFastTabShowsTheCaseCard(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertCount(1, $card);
        $text = $card->text();
        self::assertStringContainsString('02:30:00', $text);
        self::assertStringContainsString('Harbour Lights', $text);
        self::assertStringContainsString('Sam Steady', $text);
        self::assertStringContainsString('Expected about 09:30:00', $text);
        self::assertStringContainsString('3.8× faster than expected', $text);
        self::assertStringContainsString('Perhaps the hours box was left empty - 07:30:00?', $text);
        self::assertStringContainsString('Suggested time: 07:30:00', $text);
        // Both reasons a player may read are ticked
        self::assertCount(2, $card->filter('input[name="reasons[]"][checked]'));
        // The slow case is on its own tab
        self::assertCount(0, $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW));
    }

    /**
     * A pair nobody could predict is judged by other pairs (suspicious-time-review.md "Pairs and teams") - the card
     * never speaks of one player's own times then
     */
    public function testAPairWithoutAPredictionIsNotJudgedByAPlayersOwnTimes(): void
    {
        $browser = self::createClient();
        $case = $this->raiseCopyOf(
            SuspiciousTimesFixture::TIME_STEADY_FAST,
            ['puzzling_type' => 'duo', 'puzzlers_count' => 2, 'seconds_to_solve' => 75],
            trigger: SuspiciousTimeReasonCode::BeyondKnownPace,
        );
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE suspicious_time_case SET expected_seconds = NULL, expected_source = NULL WHERE id = :id',
            ['id' => $case['caseId']],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $card = $browser->request('GET', '/admin/time-verification?tab=fast')->filter('#case-' . $case['caseId']);

        self::assertCount(1, $card);
        self::assertStringContainsString('No prediction for these people - judged by the pace of other pairs.', $card->text());
        self::assertStringNotContainsString("player's own", $card->text());
    }

    /**
     * The moderators look at the evidence: every photo of the result, whether its player shows them to others or not
     * (docs/features/result-photos.md §1)
     */
    public function testTheCaseCardShowsEveryPhotoOfTheResult(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/steady/case-cover.jpg' WHERE id = :id", ['id' => SuspiciousTimesFixture::TIME_STEADY_FAST]);
        $connection->executeStatement(
            "INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES ('019ae000-0000-7000-8000-0000000000d1', :id, 'players/steady/case-second.jpg', 2, NULL, " . TestClock::SQL_NOW . "), ('019ae000-0000-7000-8000-0000000000d2', :id, 'players/steady/case-third.jpg', 3, NULL, " . TestClock::SQL_NOW . ')',
            ['id' => SuspiciousTimesFixture::TIME_STEADY_FAST],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');

        self::assertResponseIsSuccessful();
        $photos = $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST . ' [data-testid="case-photos"] img');
        self::assertCount(3, $photos);
        self::assertStringContainsString('case-third.jpg', (string) $photos->eq(2)->attr('src'));
    }

    public function testModeratorMarksATimeWithTheReasonsTheyKeep(): void
    {
        $browser = $this->signedInModerator();
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');

        $form = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'mark');
        $values = $form->getPhpValues();
        self::assertSame(['faster_than_usual', 'hours_left_out'], $values['reasons']);
        // Untick "faster than usual", keep "hours left out"
        $values['reasons'] = ['hours_left_out'];
        $values['note'] = 'Did the hours box stay empty?';
        $browser->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/admin/time-verification?tab=fast');
        $case = $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertSame(SuspiciousTimeCaseStatus::Marked, $case->status);
        self::assertSame(['hours_left_out'], array_column($case->reasonsShown, 'code'));
        self::assertSame('Did the hours box stay empty?', $case->moderatorNote);
        // Credited to the moderator
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $case->decidedById?->toString());
        self::assertTrue($case->time->suspicious);

        $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="success"]', 'Marked as needing verification');
    }

    public function testATooLongNoteIsRefused(): void
    {
        $browser = $this->signedInModerator();
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');

        $form = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'mark');
        $browser->submit($form, ['note' => str_repeat('a', 1001)]);

        self::assertResponseRedirects('/admin/time-verification?tab=fast');
        self::assertSame(SuspiciousTimeCaseStatus::Pending, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
    }

    public function testAdminSaysASlowTimeLooksFine(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/time-verification?tab=slow');

        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_SLOW, 'trust'));

        self::assertResponseRedirects('/admin/time-verification?tab=slow');
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_SLOW)->status);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=trusted');
        self::assertCount(1, $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW));
    }

    public function testModeratorKeepsARepliedTimeMarkedWithANote(): void
    {
        $browser = $this->signedInModerator();
        $this->answerTheMarkedTimeIsCorrect($browser);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=replied');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_MARKED);
        self::assertStringContainsString('says the time is correct', $card->text());
        self::assertStringContainsString('I really did it this fast.', $card->text());

        // A note is required
        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_MARKED, 'keep'), ['note' => ' ']);
        self::assertResponseRedirects('/admin/time-verification?tab=replied');
        self::assertNull($this->notice($browser)->answer);

        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_MARKED, 'keep'), ['note' => 'Far beyond your other 520s.']);
        self::assertResponseRedirects('/admin/time-verification?tab=replied');
        $notice = $this->notice($browser);
        self::assertSame(SuspiciousTimeReplyAnswer::Kept, $notice->answer);
        self::assertSame('Far beyond your other 520s.', $notice->answerNote);
        self::assertSame(SuspiciousTimeCaseStatus::Marked, $this->case($browser, SuspiciousTimesFixture::CASE_MARKED)->status);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=replied');
        self::assertCount(0, $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_MARKED));
    }

    public function testAdminUnmarksFromNeedsVerification(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/time-verification?tab=marked');

        // Keeping it marked is an answer to a reply - not offered here
        self::assertCount(0, $crawler->filter('form[action$="/' . SuspiciousTimesFixture::CASE_MARKED . '/keep"]'));
        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_MARKED, 'trust'));

        self::assertResponseRedirects('/admin/time-verification?tab=marked');
        $case = $this->case($browser, SuspiciousTimesFixture::CASE_MARKED);
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, $case->status);
        self::assertFalse($case->time->suspicious);
    }

    public function testEveryTimeOfAPuzzleCardIsDecidedRightInIt(): void
    {
        $browser = $this->signedInModerator();
        $this->raiseCopyOf(SuspiciousTimesFixture::TIME_STEADY_FAST, ['player_id' => SuspiciousTimesFixture::PLAYER_EDITION]);

        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');
        $card = $crawler->filter('#puzzle-' . SuspiciousTimesFixture::PUZZLE_HARBOUR);
        self::assertCount(1, $card);
        self::assertStringContainsString('2 players are much faster here than usual', $card->text());
        self::assertCount(1, $card->filter('a[href^="/admin/puzzles/' . SuspiciousTimesFixture::PUZZLE_HARBOUR . '/edit"]'));
        // A hard puzzle is about slow times only
        self::assertCount(0, $card->filter('form[action$="/slow-threshold"]'));
        // Each case is a card of its own inside the puzzle card, with every action
        self::assertCount(1, $card->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST));
        self::assertCount(1, $card->filter('form[action$="/' . SuspiciousTimesFixture::CASE_PENDING_FAST . '/mark"]'));

        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'trust'));

        self::assertResponseRedirects('/admin/time-verification?tab=fast');
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
    }

    public function testModeratorSetsAHardPuzzlesSlowThresholdAndItsCasesCloseAtOnce(): void
    {
        $browser = $this->signedInModerator();
        // Players are usually far slower on the orchard than on others - a card of its own
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, confidence, sample_size, computed_at) VALUES (:id, 2.5, 'high', 30, " . TestClock::SQL_NOW . ")
             ON CONFLICT (puzzle_id) DO UPDATE SET difficulty_score = 2.5, confidence = 'high'",
            ['id' => SuspiciousTimesFixture::PUZZLE_ORCHARD],
        );

        $crawler = $browser->request('GET', '/admin/time-verification?tab=slow');
        $card = $crawler->filter('#puzzle-' . SuspiciousTimesFixture::PUZZLE_ORCHARD);
        self::assertCount(1, $card);
        self::assertCount(1, $card->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW));
        $form = $card->filter('form[action$="/slow-threshold"]');
        self::assertCount(1, $form);
        // 49× against the prediction - suggested a quarter above
        self::assertSame('62', $form->filter('input[name="slow_threshold"]')->attr('value'));

        // Out of range: nothing saved
        $browser->submit($form->form(), ['slow_threshold' => '2']);
        self::assertResponseRedirects('/admin/time-verification?tab=slow');
        self::assertFalse($this->slowThresholdOf($browser, SuspiciousTimesFixture::PUZZLE_ORCHARD));

        $browser->submit($form->form(), ['slow_threshold' => '60']);

        self::assertResponseRedirects('/admin/time-verification?tab=slow');
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('too slow only from 60× the expected time', $crawler->text());
        self::assertStringContainsString('1 case closed', $crawler->text());
        self::assertCount(0, $crawler->filter('#puzzle-' . SuspiciousTimesFixture::PUZZLE_ORCHARD));
        self::assertSame(SuspiciousTimeCaseStatus::Gone, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_SLOW)->status);
        self::assertSame(60.0, $this->slowThresholdOf($browser, SuspiciousTimesFixture::PUZZLE_ORCHARD));
    }

    public function testASlowCardSaysItsBarAndShowsTheOthersOnThePuzzle(): void
    {
        $browser = $this->signedInModerator();
        // Predicted 1:00:00 like Sam, whose 49:08:00 is raised
        $this->cloneSolvingTime(SuspiciousTimesFixture::TIME_STEADY_TYPO, ['player_id' => SuspiciousTimesFixture::PLAYER_EDITION, 'seconds_to_solve' => 7200]);

        $card = $browser->request('GET', '/admin/time-verification?tab=slow')->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW);
        self::assertSame('Too slow from 3× their predicted time - the usual bar.', $card->filter('[data-role="slow-bar"]')->text());
        $others = $card->filter('[data-testid="slow-comparison"]');
        self::assertStringContainsString('0 of 1 other person was this slow too, over 3×', $others->text());
        self::assertSame(['Eda Edition 02:00:00 2.0×', 'Sam Steady This time 49:08:00 49.1×'], $others->filter('tbody tr')->each(static fn (Crawler $row): string => $row->text()));

        // A hard puzzle's own bar in force, with its day
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO suspicious_time_puzzle_confirmation (puzzle_id, pieces_count, confirmed_at, slow_threshold) VALUES (:id, 520, '2026-10-02 08:00:00', 9)",
            ['id' => SuspiciousTimesFixture::PUZZLE_ORCHARD],
        );
        $card = $browser->request('GET', '/admin/time-verification?tab=slow')->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW);
        self::assertSame("Too slow here from 9× their predicted time - this puzzle's own bar, set on 2 Oct 2026.", $card->filter('[data-role="slow-bar"]')->text());

        // On a puzzle card once, above its cases
        $this->raiseCopyOf(SuspiciousTimesFixture::TIME_STEADY_TYPO, ['player_id' => SuspiciousTimesFixture::PLAYER_GROUP], trigger: \SpeedPuzzling\Web\Value\SuspiciousTimeReasonCode::SlowerThanUsual, score: 49.0, expectedSeconds: 3600);
        $puzzle = $browser->request('GET', '/admin/time-verification?tab=slow')->filter('#puzzle-' . SuspiciousTimesFixture::PUZZLE_ORCHARD);
        self::assertStringContainsString('too slow only from 9× the expected time, set on 2 Oct 2026', $puzzle->filter('.card-header')->text());
        self::assertCount(1, $puzzle->filter('[data-testid="slow-comparison"]'));
        self::assertStringContainsString('0 of 1 other person was this slow too, over 3×', $puzzle->filter('[data-testid="slow-comparison"]')->text());
        self::assertCount(0, $puzzle->filter('.tv-case [data-role="slow-bar"]'));

        // Fast times have neither
        self::assertCount(0, $browser->request('GET', '/admin/time-verification?tab=fast')->filter('[data-role="slow-bar"], [data-testid="slow-comparison"]'));
    }

    public function testADecisionOnACaseThatChangedMeanwhileIsRefused(): void
    {
        $browser = $this->signedInModerator();
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');
        $form = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'mark');

        // The player fixes the time while the moderator looks at it
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET seconds_to_solve = 27000 WHERE id = :id',
            ['id' => SuspiciousTimesFixture::TIME_STEADY_FAST],
        );

        $browser->submit($form);

        self::assertResponseRedirects('/admin/time-verification?tab=fast');
        self::assertSame(SuspiciousTimeCaseStatus::Pending, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="warning"]', 'This case changed meanwhile');
        // The card says why there is nothing to decide now
        self::assertStringContainsString('changed this time after the scan raised it', $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST)->text());
        self::assertCount(0, $crawler->filter('form[action$="/' . SuspiciousTimesFixture::CASE_PENDING_FAST . '/mark"]'));
    }

    public function testAPrivatePlayersTimeIsForAdminsOnly(): void
    {
        $browser = $this->signedInModerator();
        // Seen before the player went private: every action of the card
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');
        $mark = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'mark');
        $trust = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'trust');
        $notSure = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'not-sure');

        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => SuspiciousTimesFixture::PLAYER_STEADY]);
        $database->executeStatement(
            "INSERT INTO suspicious_time_decision (id, decision, decided_at, puzzle_id, time_id, tracker_id, reasons_shown, snapshot) VALUES (gen_random_uuid(), 'trusted', " . TestClock::SQL_NOW . ", :puzzleId, :timeId, :trackerId, '[]', '{}')",
            ['puzzleId' => SuspiciousTimesFixture::PUZZLE_HARBOUR, 'timeId' => SuspiciousTimesFixture::TIME_STEADY_TYPO, 'trackerId' => SuspiciousTimesFixture::PLAYER_STEADY],
        );

        // Not in the tab, not in the menu count, not opened by its id, not in the decision log
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST));
        self::assertStringNotContainsString('Sam Steady', $crawler->filter('main')->text());
        // Both pending cases of the fixtures are Sam's
        self::assertStringContainsString('Time verification 0', preg_replace('/\s+/', ' ', $crawler->filter('a.dropdown-item[href="/admin/time-verification"]')->text()) ?? '');

        $crawler = $browser->request('GET', '/admin/time-verification?case=' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST));

        $crawler = $browser->request('GET', '/admin/time-verification?tab=log');
        self::assertStringNotContainsString('Sam Steady', $crawler->filter('main')->text());

        // A decision from the page opened before is refused as if the case did not exist
        foreach ([$mark, $trust, $notSure] as $form) {
            $browser->submit($form);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        self::assertSame(SuspiciousTimeCaseStatus::Pending, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM moderation_escalation'));

        // An admin sees and decides it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/time-verification?tab=fast');
        $card = $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertCount(1, $card);
        self::assertStringContainsString('Sam Steady', $card->text());
        self::assertStringContainsString('Private profile', $card->text());
        self::assertStringContainsString('Sam Steady', $browser->request('GET', '/admin/time-verification?tab=log')->filter('main')->text());

        $browser->submit($this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_FAST, 'trust'));
        self::assertResponseRedirects('/admin/time-verification?tab=fast');
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
    }

    public function testAModeratorCannotKeepAPrivatePlayersRepliedTimeMarked(): void
    {
        $browser = $this->signedInModerator();
        $this->answerTheMarkedTimeIsCorrect($browser);
        $form = $this->formOf($browser->request('GET', '/admin/time-verification?tab=replied'), SuspiciousTimesFixture::CASE_MARKED, 'keep');
        $browser->getContainer()->get(Connection::class)->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => SuspiciousTimesFixture::PLAYER_MARKED]);

        self::assertCount(0, $browser->request('GET', '/admin/time-verification?tab=replied')->filter('#case-' . SuspiciousTimesFixture::CASE_MARKED));

        $browser->submit($form, ['note' => 'Far beyond your other 520s.']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertNull($this->notice($browser)->answer);
    }

    public function testThePageKeepsItsPlaceAfterAnAction(): void
    {
        $browser = $this->signedInModerator();
        $crawler = $browser->request('GET', '/admin/time-verification?tab=slow&page=1');

        $form = $this->formOf($crawler, SuspiciousTimesFixture::CASE_PENDING_SLOW, 'trust');
        $form['page'] = '3';
        $browser->submit($form);

        self::assertResponseRedirects('/admin/time-verification?tab=slow&page=3');
    }

    private function formOf(Crawler $crawler, string $caseId, string $action): \Symfony\Component\DomCrawler\Form
    {
        $form = $crawler->filter('form[action$="/' . $caseId . '/' . $action . '"]');
        self::assertCount(1, $form, sprintf('No %s form for case %s', $action, $caseId));

        return $form->form();
    }

    /**
     * The puzzle's stored slow threshold - false without a row.
     */
    private function slowThresholdOf(KernelBrowser $browser, string $puzzleId): null|false|float
    {
        $threshold = $browser->getContainer()->get(Connection::class)->fetchOne('SELECT slow_threshold FROM suspicious_time_puzzle_confirmation WHERE puzzle_id = :id', ['id' => $puzzleId]);

        assert($threshold === false || $threshold === null || is_float($threshold) || is_string($threshold));

        return $threshold === false || $threshold === null ? $threshold : (float) $threshold;
    }

    private function signedInModerator(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function answerTheMarkedTimeIsCorrect(KernelBrowser $browser): void
    {
        $container = $browser->getContainer();
        $container->get(SuspiciousTimeNoticeRepository::class)->get(SuspiciousTimesFixture::NOTICE_MARKED)
            ->respond(SuspiciousTimeResponse::SaysCorrect, 'I really did it this fast.', $container->get(ClockInterface::class)->now());
        $container->get(EntityManagerInterface::class)->flush();
    }

    private function case(KernelBrowser $browser, string $caseId): \SpeedPuzzling\Web\Entity\SuspiciousTimeCase
    {
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();

        return $browser->getContainer()->get(SuspiciousTimeCaseRepository::class)->get($caseId);
    }

    private function notice(KernelBrowser $browser): \SpeedPuzzling\Web\Entity\SuspiciousTimeNotice
    {
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();

        return $browser->getContainer()->get(SuspiciousTimeNoticeRepository::class)->get(SuspiciousTimesFixture::NOTICE_MARKED);
    }

    private function assertNothingDecided(KernelBrowser $browser): void
    {
        self::assertSame(0, $browser->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM suspicious_time_decision'));
        self::assertSame(SuspiciousTimeCaseStatus::Pending, $this->case($browser, SuspiciousTimesFixture::CASE_PENDING_FAST)->status);
    }
}
