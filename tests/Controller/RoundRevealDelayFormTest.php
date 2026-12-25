<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser sets the round's automatic reveal minutes in the round form: whole minutes 0..240, a change that reveals
 * secret puzzles earlier (shorter minutes, an earlier start) only on a yes for exactly the list shown - an unticked,
 * tampered or stale yes changes nothing - and a longer delay hides longer everywhere. The round's puzzles page names the
 * minutes and links to them.
 *
 * Every "changes nothing" check reads the round, the row and the puzzle from the database again.
 */
final class RoundRevealDelayFormTest extends WebTestCase
{
    use ReadsRoundAutomaticReveal;

    private const string COMPETITION = CompetitionFixture::COMPETITION_UNAPPROVED;
    private const string ADD_URL = '/en/add-event-round/' . self::COMPETITION;
    private const string ROUNDS_URL = '/en/manage-event-rounds/' . self::COMPETITION;
    // 10:05 in Vienna (CEST, UTC+2) - the event is in Austria
    private const string START_LOCAL = '24.10.2030 10:05';
    private const string START_UTC = '2030-10-24 08:05:00';
    private const string DELAY_FIELD = 'competition_round_form[revealDelayMinutes]';
    private const string CONFIRM_FIELD = 'competition_round_form[confirmReveal]';

    public function testTheRoundFormsAskForTheRevealDelay(): void
    {
        $browser = $this->organiser();

        $crawler = $browser->request('GET', self::ADD_URL);
        $this->assertResponseIsSuccessful();
        $input = $crawler->filter('#reveal-delay input[name="' . self::DELAY_FIELD . '"]');
        self::assertCount(1, $input);
        self::assertSame('10', $input->attr('value'));
        self::assertSame('number', $input->attr('type'));
        self::assertSame('0', $input->attr('min'));
        self::assertSame((string) RoundPuzzleReveal::MAX_DELAY_MINUTES, $input->attr('max'));
        self::assertSame('1', $input->attr('step'));

        $roundId = $this->addRound($browser, 'Delay 25', '25');
        self::assertSame(25, $this->round($roundId)->revealDelayMinutes);

        $crawler = $browser->request('GET', $this->editUrl($roundId));
        $this->assertResponseIsSuccessful();
        self::assertSame('25', $crawler->filter('#reveal-delay input[name="' . self::DELAY_FIELD . '"]')->attr('value'));

        // Left at the default
        self::assertSame(RoundPuzzleReveal::DEFAULT_DELAY_MINUTES, $this->round($this->addRound($browser, 'Delay default'))->revealDelayMinutes);
    }

    public function testTheRevealDelayIsWholeMinutesFromZeroToMax(): void
    {
        $browser = $this->organiser();

        foreach (['-1', '241', '2.5', 'abc', '2,5'] as $invalid) {
            $browser->request('GET', self::ADD_URL);
            $crawler = $browser->submitForm('Add round', $this->roundFields('Invalid ' . $invalid) + [self::DELAY_FIELD => $invalid]);
            $this->assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Enter whole minutes from 0 to 240.', $crawler->filter('#reveal-delay')->text(), $invalid);
            self::assertNull($this->roundNamedOrNull('Invalid ' . $invalid), $invalid);
        }

        self::assertSame(0, $this->round($this->addRound($browser, 'Delay 0', '0'))->revealDelayMinutes);
        $roundId = $this->addRound($browser, 'Delay 240', '240');
        self::assertSame(240, $this->round($roundId)->revealDelayMinutes);

        // The edit form too
        $browser->request('GET', $this->editUrl($roundId));
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '241']);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(240, $this->round($roundId)->revealDelayMinutes);
    }

    /**
     * The reveal at the stopwatch start's own delay (A-round-formats.md §4): optional, 0 by default (= at the start, as
     * before), whole minutes 0..240 on both forms, kept by a form without the field
     */
    public function testTheRoundFormsAskForTheStopwatchRevealDelay(): void
    {
        $browser = $this->organiser();
        $field = 'competition_round_form[stopwatchRevealDelayMinutes]';

        $crawler = $browser->request('GET', self::ADD_URL);
        $this->assertResponseIsSuccessful();
        $input = $crawler->filter('#stopwatch-reveal-delay input[name="' . $field . '"]');
        self::assertCount(1, $input);
        self::assertSame('0', $input->attr('value'));
        self::assertSame('0', $input->attr('min'));
        self::assertSame((string) RoundPuzzleReveal::MAX_DELAY_MINUTES, $input->attr('max'));

        // Left at the default: at the start, the automatic delay untouched
        $defaultRound = $this->round($this->addRound($browser, 'Stopwatch delay default'));
        self::assertSame(0, $defaultRound->stopwatchRevealDelayMinutes);
        self::assertSame(RoundPuzzleReveal::DEFAULT_DELAY_MINUTES, $defaultRound->revealDelayMinutes);

        foreach (['-1', '241', '2.5', 'abc'] as $invalid) {
            $browser->request('GET', self::ADD_URL);
            $crawler = $browser->submitForm('Add round', $this->roundFields('Stopwatch invalid ' . $invalid) + [$field => $invalid]);
            $this->assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Enter whole minutes from 0 to 240.', $crawler->filter('#stopwatch-reveal-delay')->text(), $invalid);
            self::assertNull($this->roundNamedOrNull('Stopwatch invalid ' . $invalid), $invalid);
        }

        $browser->request('GET', self::ADD_URL);
        $browser->submitForm('Add round', $this->roundFields('Stopwatch delay 5') + [$field => '5']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        $round = $this->roundNamedOrNull('Stopwatch delay 5');
        self::assertNotNull($round);
        self::assertSame(5, $round->stopwatchRevealDelayMinutes);
        $roundId = $round->id->toString();

        $crawler = $browser->request('GET', $this->editUrl($roundId));
        self::assertSame('5', $crawler->filter('#stopwatch-reveal-delay input[name="' . $field . '"]')->attr('value'));
        $browser->submitForm('Save changes', [$field => '241']);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(5, $this->round($roundId)->stopwatchRevealDelayMinutes);

        $browser->request('GET', $this->editUrl($roundId));
        $browser->submitForm('Save changes', [$field => '240']);
        self::assertSame(240, $this->round($roundId)->stopwatchRevealDelayMinutes);
    }

    public function testShorteningTheDelayOfARoundWithSecretPuzzlesNeedsAYes(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Shortened');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Shortened Secret');
        $before = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame($this->startPlus(10), $before['hideUntil']);

        // Asked first: what comes out, and when instead of when
        $browser->request('GET', $this->editUrl($roundId));
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '5']);
        $this->assertResponseStatusCodeSame(422);
        $list = $crawler->filter('[data-confirm-reveal]');
        self::assertStringContainsString('Shortened Secret', $list->text());
        $when = $list->filter('[data-revealed-when]')->text();
        self::assertStringContainsString('– on Thu, 24 Oct 2030, 10:10', $when);
        self::assertStringContainsString('instead of', $when);
        self::assertStringContainsString('24 Oct 2030, 10:15', $when);
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // A yes for another list does not count - and is not shown ticked
        $crawler = $browser->submitForm('Save changes', [
            self::DELAY_FIELD => '5',
            self::CONFIRM_FIELD => '1',
            'confirm_reveal_hash' => 'tampered',
        ]);
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($crawler->filter('input[name="' . self::CONFIRM_FIELD . '"]')->attr('checked'));
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // The yes for the list shown
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '5', self::CONFIRM_FIELD => '1']);
        $this->assertResponseRedirects(self::ROUNDS_URL);

        $after = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(5, $after['delay']);
        self::assertSame(RoundPuzzleReveal::Automatic, $after['mode']);
        self::assertSame($this->startPlus(5), $after['hideUntil']);
        self::assertSame($this->startPlus(5), $after['hideImageUntil']);

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('will now be revealed on Thu, 24 Oct 2030, 10:10', $crawler->text());
    }

    public function testAStaleTickNeverConfirmsANewList(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Stale tick');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Stale Tick Secret');
        $before = $this->snapshot($roundId, $roundPuzzleId);

        // Shown for 5 minutes
        $browser->request('GET', $this->editUrl($roundId));
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '5']);
        $this->assertResponseStatusCodeSame(422);

        // Ticked, but the minutes changed to 3: another list - asked again, the box cleared
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '3', self::CONFIRM_FIELD => '1']);
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($crawler->filter('input[name="' . self::CONFIRM_FIELD . '"]')->attr('checked'));
        self::assertStringContainsString('not the list you confirmed any more', $crawler->filter('[data-confirm-reveal]')->text());
        self::assertStringContainsString('24 Oct 2030, 10:08', $crawler->filter('[data-revealed-when]')->text());
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // Saving the page as it is (the box cleared) still asks
        $browser->submitForm('Save changes');
        $this->assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // The yes for the list now shown
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '3', self::CONFIRM_FIELD => '1']);
        $this->assertResponseRedirects(self::ROUNDS_URL, null, (string) $crawler->text());
        self::assertSame(3, $this->round($roundId)->revealDelayMinutes);
        self::assertSame($this->startPlus(3), $this->snapshot($roundId, $roundPuzzleId)['hideUntil']);
    }

    /**
     * The yes is for the move it was shown: 25 -> 5 minutes. When the delay became 60 meanwhile (another tab, the
     * internal API), the same puzzles come out at the same moment - but from 60: the old page's tick and hash ask again
     * and change nothing.
     */
    public function testAYesForAMoveFromAnotherMomentAsksAgain(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Moved meanwhile', '25');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Moved Meanwhile Secret');

        // Asked for 25 -> 5
        $browser->request('GET', $this->editUrl($roundId));
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '5']);
        $this->assertResponseStatusCodeSame(422);
        $when = $crawler->filter('[data-revealed-when]')->text();
        self::assertStringContainsString('24 Oct 2030, 10:10', $when);
        self::assertStringContainsString('instead of Thu, 24 Oct 2030, 10:30', $when);

        // Meanwhile another path lengthens the delay to 60 minutes
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: $roundId,
            competitionId: self::COMPETITION,
            name: 'kept',
            minutesLimit: 1,
            startsAt: TestClock::now(),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            keepFields: EditCompetitionRound::FIELDS,
            revealDelayMinutes: 60,
        ));
        $before = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(60, $before['delay']);
        self::assertSame($this->startPlus(60), $before['hideUntil']);

        // The old page, ticked, with the hash it was given for 25 -> 5: asked again, nothing changed
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '5', self::CONFIRM_FIELD => '1']);
        $this->assertResponseStatusCodeSame(422);
        self::assertNull($crawler->filter('input[name="' . self::CONFIRM_FIELD . '"]')->attr('checked'));
        self::assertStringContainsString('not the list you confirmed any more', $crawler->filter('[data-confirm-reveal]')->text());
        // Now from where it is: 11:05
        self::assertStringContainsString('instead of Thu, 24 Oct 2030, 11:05', $crawler->filter('[data-revealed-when]')->text());
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // A yes for the move now shown goes ahead
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '5', self::CONFIRM_FIELD => '1']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        self::assertSame(5, $this->round($roundId)->revealDelayMinutes);
        self::assertSame($this->startPlus(5), $this->snapshot($roundId, $roundPuzzleId)['hideUntil']);
    }

    /**
     * The round changes between the form's check and the handler's locks (simulated: the controller reads the round as
     * it was, the database already holds another delay). The handler refuses; the page asks for a yes - "required" when
     * none was given, "not what you confirmed" when the tick was for another list - and nothing changes.
     */
    public function testAChangeBetweenTheFormAndTheSaveAsksAccordingToTheTick(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Raced');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Raced Secret');
        $browser->disableReboot();
        $nextDelay = null;
        $this->changeDelayBehindTheControllersBack($browser, $roundId, $nextDelay);

        // Unticked, nothing to confirm as the form sees it (10 stays 10) - but the round has 25 by now
        $browser->request('GET', $this->editUrl($roundId));
        $nextDelay = 25;
        $before = $this->snapshot($roundId, $roundPuzzleId);
        $crawler = $browser->submitForm('Save changes', ['competition_round_form[name]' => 'Raced renamed']);
        $this->assertResponseStatusCodeSame(422);
        $confirm = $crawler->filter('[data-confirm-reveal]');
        self::assertStringContainsString('This change reveals secret puzzles earlier than planned (Raced Secret)', $confirm->text());
        self::assertStringNotContainsString('not the list you confirmed', $confirm->text());
        self::assertStringContainsString('instead of Thu, 24 Oct 2030, 10:30', $confirm->filter('[data-revealed-when]')->text());
        self::assertSame(['delay' => 25] + $before, $this->snapshot($roundId, $roundPuzzleId));
        self::assertSame('Raced', $this->round($roundId)->name);

        // Ticked for 25 -> 10, but the round has 40 by now: not what was confirmed
        $nextDelay = 40;
        $before = $this->snapshot($roundId, $roundPuzzleId);
        $crawler = $browser->submitForm('Save changes', ['competition_round_form[name]' => 'Raced renamed', self::CONFIRM_FIELD => '1']);
        $this->assertResponseStatusCodeSame(422);
        $confirm = $crawler->filter('[data-confirm-reveal]');
        self::assertStringContainsString('not the list you confirmed any more (Raced Secret)', $confirm->text());
        self::assertStringContainsString('instead of Thu, 24 Oct 2030, 10:45', $confirm->filter('[data-revealed-when]')->text());
        self::assertNull($crawler->filter('input[name="' . self::CONFIRM_FIELD . '"]')->attr('checked'));
        self::assertSame(['delay' => 40] + $before, $this->snapshot($roundId, $roundPuzzleId));
        self::assertSame('Raced', $this->round($roundId)->name);
    }

    public function testMovingTheStartEarlierStillInTheFutureNeedsAYes(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Earlier start');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Earlier Start Secret');
        $before = $this->snapshot($roundId, $roundPuzzleId);

        $browser->request('GET', $this->editUrl($roundId));
        $crawler = $browser->submitForm('Save changes', ['competition_round_form[startsAt]' => '23.10.2030 10:05']);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Earlier Start Secret', $crawler->filter('[data-confirm-reveal]')->text());
        self::assertStringContainsString('23 Oct 2030, 10:15', $crawler->filter('[data-revealed-when]')->text());
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // The question is on the page with its tick and the list's hash - saved again without the tick, nothing changes
        $notice = $crawler->filter('[data-confirm-reveal] .notice.is-waiting');
        self::assertCount(1, $notice->filter('input[type="hidden"][name="confirm_reveal_hash"]'));
        self::assertNull($notice->filter('input[name="' . self::CONFIRM_FIELD . '"]')->attr('checked'));
        $crawler = $browser->submitForm('Save changes', ['competition_round_form[startsAt]' => '23.10.2030 10:05']);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Earlier Start Secret', $crawler->filter('[data-confirm-reveal]')->text());
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        $browser->submitForm('Save changes', ['competition_round_form[startsAt]' => '23.10.2030 10:05', self::CONFIRM_FIELD => '1']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        $after = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(new DateTimeImmutable('2030-10-23 08:05:00')->getTimestamp(), $after['startsAt']);
        self::assertSame(new DateTimeImmutable('2030-10-23 08:15:00')->getTimestamp(), $after['hideUntil']);
    }

    /**
     * A public catalogue puzzle the round keeps secret on its event pages only: the yes says it comes out on this event
     * page - elsewhere it was public all along - and the rest of the site stays as it was.
     */
    public function testAPublicPuzzleSecretOnTheEventPageOnlyIsListedForThisEventOnly(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Public secret');
        $roundPuzzleId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: $roundId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: PuzzleFixture::PUZZLE_500_03,
            piecesCount: null,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf($roundId),
        ));
        $before = $this->snapshot($roundId, $roundPuzzleId->toString());
        self::assertNull($before['hideUntil']);
        self::assertNull($before['hideImageUntil']);

        $browser->request('GET', $this->editUrl($roundId));
        $crawler = $browser->submitForm('Save changes', [self::DELAY_FIELD => '5']);
        $this->assertResponseStatusCodeSame(422);
        $list = $crawler->filter('[data-confirm-reveal]');
        self::assertStringContainsString('Puzzle 3', $list->text());
        self::assertSame('– on this event page only – it was public elsewhere on MySpeedPuzzling already', $list->filter('[data-revealed-scope]')->text());
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId->toString()));

        $browser->submitForm('Save changes', [self::DELAY_FIELD => '5', self::CONFIRM_FIELD => '1']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        $after = $this->snapshot($roundId, $roundPuzzleId->toString());
        self::assertSame(5, $after['delay']);
        self::assertNull($after['hideUntil']);
        self::assertNull($after['hideImageUntil']);
    }

    public function testLengtheningTheDelayNeedsNoYesAndHidesLonger(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Lengthened');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Lengthened Secret');

        $browser->request('GET', $this->editUrl($roundId));
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '45']);
        $this->assertResponseRedirects(self::ROUNDS_URL);

        $after = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(45, $after['delay']);
        self::assertSame(RoundPuzzleReveal::Automatic, $after['mode']);
        self::assertSame($this->startPlus(45), $after['hideUntil']);
        self::assertSame($this->startPlus(45), $after['hideImageUntil']);

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('will now be revealed on Thu, 24 Oct 2030, 10:50', $crawler->text());
    }

    /**
     * The delay is kept unless the organiser changes it - also by a form posted without the field (a page rendered by a
     * release before it): never the default by accident, which would reveal a longer delay's puzzles early.
     */
    public function testARenameAndAFormWithoutTheFieldKeepTheDelay(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Kept delay', '25');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Kept Delay Secret');

        $browser->request('GET', $this->editUrl($roundId));
        $browser->submitForm('Save changes', ['competition_round_form[name]' => 'Kept delay renamed']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        self::assertSame('Kept delay renamed', $this->round($roundId)->name);
        $before = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(25, $before['delay']);
        self::assertSame($this->startPlus(25), $before['hideUntil']);

        $crawler = $browser->request('GET', $this->editUrl($roundId));
        $values = $crawler->selectButton('Save changes')->form(['competition_round_form[name]' => 'Kept delay again'])->getPhpValues();
        self::assertIsArray($values['competition_round_form']);
        unset($values['competition_round_form']['revealDelayMinutes']);
        $browser->request('POST', $this->editUrl($roundId), $values);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        self::assertSame('Kept delay again', $this->round($roundId)->name);
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));
    }

    public function testThePuzzlesPageNamesTheDelay(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Named delay', '25');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Named Delay Secret');
        $card = '#round-puzzle-' . $roundPuzzleId;

        $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
        $this->assertResponseIsSuccessful();
        $line = $crawler->filter('[data-automatic-reveal]');
        self::assertStringContainsString('Automatic reveal: 25 minutes after the round starts – Thu, 24 Oct 2030, 10:30', $line->text());
        self::assertStringContainsString(
            'Automatically, 25 minutes after the round starts – Thu, 24 Oct 2030, 10:30',
            $crawler->filter($card)->text(),
        );
        // The exact reveal time per puzzle stays
        self::assertStringContainsString('24 Oct 2030, 10:30', $crawler->filter($card . ' [data-reveal-status]')->text());

        $href = $line->filter('[data-change-reveal-delay]')->attr('href');
        self::assertIsString($href);
        self::assertStringStartsWith($this->editUrl($roundId) . '?', $href);
        self::assertStringEndsWith('#reveal-delay', $href);
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        self::assertSame($this->puzzlesUrl($roundId), $query['return'] ?? null);
        // Also next to the automatic choice of each puzzle
        self::assertCount(1, $crawler->filter($card . ' [data-change-reveal-delay]'));

        // The repeated "Change" links say to screen readers what they change - the visible word included
        foreach ($crawler->filter('[data-change-reveal-delay]') as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertSame('Change', trim($link->textContent));
            self::assertSame('Change the round\'s reveal minutes', $link->getAttribute('aria-label'));
        }

        foreach ([1 => '1 minute after the round starts – Thu, 24 Oct 2030, 10:06', 0 => 'when the round starts – Thu, 24 Oct 2030, 10:05'] as $minutes => $expected) {
            $this->setDelayInDatabase($roundId, $minutes);
            $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
            self::assertStringContainsString('Automatic reveal: ' . $expected, $crawler->filter('[data-automatic-reveal]')->text());
            self::assertStringContainsString('Automatically, ' . $expected, $crawler->filter($card)->text());
        }
    }

    public function testThePuzzlesPageNamesNoDelayWithoutAnAutomaticSecret(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Nothing secret');

        $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-automatic-reveal]'));
    }

    public function testTheAddPuzzleFormNamesTheDelay(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Add puzzle help', '25');

        $crawler = $browser->request('GET', '/en/add-puzzle-to-round/' . $roundId);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString(
            'On your event page it is revealed automatically on Thu, 24 Oct 2030, 10:30',
            $crawler->text(),
        );
        self::assertStringContainsString('– 25 minutes after the round starts.', $crawler->text());
    }

    /**
     * The round started 30 minutes ago with 60 reveal minutes: the add page says a secret puzzle added now comes out in
     * 30 minutes. Meanwhile the minutes become 5 - nobody is asked, the round has no secret puzzle yet. Saved from the
     * open page it would be public at once; instead the page comes back (422) with the moment the round has now and
     * nothing created - everything typed and the box photo kept. Saved from there (the page now says it is revealed at
     * once) it goes through.
     */
    public function testASecretPuzzleFromAStaleAddPageIsAskedAgain(): void
    {
        $browser = $this->organiser();
        // The kept photo lives in the kernel's storage - one kernel for every request
        $browser->disableReboot();
        $roundId = $this->addRound($browser, 'Stale add page', '60');
        $startsAt = new DateTimeImmutable('@' . (TestClock::timestamp() - 30 * 60));
        $this->editRoundBehindThePage($roundId, 60, $startsAt);

        $crawler = $browser->request('GET', $this->addPuzzleUrl($roundId));
        $this->assertResponseIsSuccessful();
        $shownMoment = self::automaticRevealOf($roundId);
        self::assertGreaterThan(TestClock::timestamp(), $shownMoment->getTimestamp());
        self::assertSame((string) $shownMoment->getTimestamp(), $crawler->filter('input[name="automatic_reveal_at"]')->attr('value'));
        self::assertStringContainsString('– 60 minutes after the round starts.', $crawler->text());
        $form = $this->secretPuzzleForm($crawler->filter('form[name="round_puzzle_form"]')->form(), 'Stale Add Page Secret');
        $photoField = $form['round_puzzle_form[puzzlePhoto]'];
        self::assertInstanceOf(FileFormField::class, $photoField);
        $photoField->upload($this->boxPhoto());

        // Meanwhile: 5 reveal minutes - over already
        $this->editRoundBehindThePage($roundId, 5);
        $newMoment = self::automaticRevealOf($roundId);
        self::assertSame($startsAt->getTimestamp() + 300, $newMoment->getTimestamp());

        $refused = $browser->submit($form);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The round\'s automatic reveal has changed meanwhile – it is now on ', $refused->filter('form[name="round_puzzle_form"]')->text());
        self::assertSame(0, $this->roundPuzzleCount($roundId));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM puzzle WHERE name = :name', ['name' => 'Stale Add Page Secret']));

        // Everything typed stays, the photo too; the page names and sends the moment the round has now
        self::assertSame('Stale Add Page Secret', $refused->filter('[name="round_puzzle_form[puzzle]"]')->attr('value'));
        self::assertSame('500', $refused->filter('input[name="round_puzzle_form[piecesCount]"]')->attr('value'));
        self::assertNotNull($refused->filter('input[name="round_puzzle_form[hideUntilRoundStarts]"]')->attr('checked'));
        self::assertNotNull($refused->filter('input[name="round_puzzle_form[hideMode]"][value="entirely"]')->attr('checked'));
        self::assertNotEmpty($refused->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value'));
        self::assertSame((string) $newMoment->getTimestamp(), $refused->filter('input[name="automatic_reveal_at"]')->attr('value'));
        self::assertStringContainsString('This round has already started, so a secret puzzle added now is revealed immediately.', $refused->text());

        // Saved from the page as it is now: added with the kept photo, revealed at the moment the page named
        $browser->submit($refused->filter('form[name="round_puzzle_form"]')->form());
        $this->assertResponseRedirects($this->puzzlesUrl($roundId));
        $rowId = $this->onlyRoundPuzzleId($roundId);
        $after = $this->snapshot($roundId, $rowId);
        self::assertSame(RoundPuzzleReveal::Automatic, $after['mode']);
        self::assertSame($newMoment->getTimestamp(), $after['hideUntil']);
        self::assertNotNull(self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRoundPuzzle::class, $rowId)?->puzzle->image);
    }

    /**
     * A stale add page refused for ANOTHER reason (a typo) still says the reveal moved: otherwise the re-rendered page
     * would quietly carry the new moment and its next save would put the puzzle out at once.
     */
    public function testAFormErrorOnAStaleAddPageStillSaysTheRevealMoved(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Stale add page with a typo', '60');
        $startsAt = new DateTimeImmutable('@' . (TestClock::timestamp() - 30 * 60));
        $this->editRoundBehindThePage($roundId, 60, $startsAt);

        $crawler = $browser->request('GET', $this->addPuzzleUrl($roundId));
        $this->assertResponseIsSuccessful();
        $form = $this->secretPuzzleForm($crawler->filter('form[name="round_puzzle_form"]')->form(), 'Typo Secret');
        $form['round_puzzle_form[piecesCount]'] = '0';

        // Meanwhile: 5 reveal minutes - over already
        $this->editRoundBehindThePage($roundId, 5);
        $newMoment = self::automaticRevealOf($roundId);

        $refused = $browser->submit($form);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The round\'s automatic reveal has changed meanwhile – it is now on ', $refused->filter('form[name="round_puzzle_form"]')->text());
        self::assertSame((string) $newMoment->getTimestamp(), $refused->filter('input[name="automatic_reveal_at"]')->attr('value'));
        self::assertSame(0, $this->roundPuzzleCount($roundId));

        // Saved from the page as it is now (the typo fixed): the organiser was told, the moment the page names counts
        $form = $refused->filter('form[name="round_puzzle_form"]')->form();
        $form['round_puzzle_form[piecesCount]'] = '500';
        $browser->submit($form);
        $this->assertResponseRedirects($this->puzzlesUrl($roundId));
        self::assertSame($newMoment->getTimestamp(), $this->snapshot($roundId, $this->onlyRoundPuzzleId($roundId))['hideUntil']);
    }

    /**
     * A fresh add page: the secret puzzle is hidden until exactly the moment it named. A form without that moment (a
     * page from before it was sent along) never adds a secret puzzle - a puzzle that is not secret needs none.
     */
    public function testTheAddPageAddsASecretPuzzleForTheMomentItNames(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Fresh add page', '25');

        $crawler = $browser->request('GET', $this->addPuzzleUrl($roundId));
        $this->assertResponseIsSuccessful();
        self::assertSame((string) $this->startPlus(25), $crawler->filter('input[name="automatic_reveal_at"]')->attr('value'));
        $browser->submit($this->secretPuzzleForm($crawler->filter('form[name="round_puzzle_form"]')->form(), 'Fresh Add Page Secret'));
        $this->assertResponseRedirects($this->puzzlesUrl($roundId));
        $after = $this->snapshot($roundId, $this->onlyRoundPuzzleId($roundId));
        self::assertSame(RoundPuzzleReveal::Automatic, $after['mode']);
        self::assertSame($this->startPlus(25), $after['hideUntil']);
        self::assertSame($this->startPlus(25), $after['hideImageUntil']);

        // Without the moment: refused, nothing created
        $crawler = $browser->request('GET', $this->addPuzzleUrl($roundId));
        $values = $this->secretPuzzleForm($crawler->filter('form[name="round_puzzle_form"]')->form(), 'Momentless Secret')->getPhpValues();
        unset($values['automatic_reveal_at']);
        $refused = $browser->request('POST', $this->addPuzzleUrl($roundId), $values);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The round\'s automatic reveal has changed meanwhile – it is now on ', $refused->filter('form[name="round_puzzle_form"]')->text());
        self::assertSame(1, $this->roundPuzzleCount($roundId));

        // Not secret: added without it
        $form = $this->secretPuzzleForm($crawler->filter('form[name="round_puzzle_form"]')->form(), 'Momentless Public');
        $hideField = $form['round_puzzle_form[hideUntilRoundStarts]'];
        self::assertInstanceOf(ChoiceFormField::class, $hideField);
        $hideField->untick();
        $values = $form->getPhpValues();
        unset($values['automatic_reveal_at']);
        $browser->request('POST', $this->addPuzzleUrl($roundId), $values);
        $this->assertResponseRedirects($this->puzzlesUrl($roundId));
        self::assertSame(2, $this->roundPuzzleCount($roundId));
        self::assertSame(1, $this->rowCount(
            'SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :roundId AND hide_until_round_starts = false',
            ['roundId' => $roundId],
        ));
    }

    /**
     * "Automatic" on a puzzles page loaded before the round's automatic reveal moved (here: 25 -> 5 minutes in another
     * tab) is a yes to the moment it showed - never saved for the earlier one. The page comes back with the moment the
     * round has now; saved from there it goes through.
     */
    public function testAutomaticFromAStalePuzzlesPageIsAskedAgain(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Stale automatic', '25');
        $roundPuzzleId = $this->addSecretPuzzle($roundId, 'Stale Automatic Secret');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId, PuzzleHideMode::Entirely, RoundPuzzleReveal::Manual));
        $card = '#round-puzzle-' . $roundPuzzleId;

        // The page shows "Automatically, 25 minutes after the round starts - 10:30"
        $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
        $this->assertResponseIsSuccessful();
        $stalePage = $crawler->filter($card . ' form[action*="round-puzzle-reveal"]')->form(['hide_mode' => 'entirely', 'reveal_mode' => 'automatic']);

        // Meanwhile the round's delay becomes 5 minutes (the puzzle has a manual reveal - nothing to confirm)
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: $roundId,
            competitionId: self::COMPETITION,
            name: 'kept',
            minutesLimit: 1,
            startsAt: TestClock::now(),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            keepFields: EditCompetitionRound::FIELDS,
            revealDelayMinutes: 5,
        ));
        $before = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(RoundPuzzleReveal::Manual, $before['mode']);

        $refused = $browser->submit($stalePage);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(
            'The round\'s automatic reveal has changed meanwhile – it is now on Thu, 24 Oct 2030, 10:10 (Austria Time). Check it and save again.',
            str_replace("\u{202F}", ' ', $refused->filter($card . ' [data-reveal-error]')->text()),
        );
        self::assertSame($before, $this->snapshot($roundId, $roundPuzzleId));

        // The page as it is now: saved
        $browser->submit($refused->filter($card . ' form[action*="round-puzzle-reveal"]')->form(['hide_mode' => 'entirely', 'reveal_mode' => 'automatic']));
        $this->assertResponseRedirects($this->puzzlesUrl($roundId), 303);
        $after = $this->snapshot($roundId, $roundPuzzleId);
        self::assertSame(RoundPuzzleReveal::Automatic, $after['mode']);
        self::assertSame($this->startPlus(5), $after['hideUntil']);

        // A form without the moment it showed (a page from before it was sent along) is never saved as automatic
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId, PuzzleHideMode::Entirely, RoundPuzzleReveal::Manual));
        $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
        $values = $crawler->filter($card . ' form[action*="round-puzzle-reveal"]')->form(['hide_mode' => 'entirely', 'reveal_mode' => 'automatic'])->getPhpValues();
        unset($values['automatic_reveal_at']);
        $browser->request('POST', '/en/round-puzzle-reveal/' . $roundPuzzleId, $values);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame(RoundPuzzleReveal::Manual, $this->snapshot($roundId, $roundPuzzleId)['mode']);
    }

    public function testTheChangeLinkReturnsToThePuzzlesPage(): void
    {
        $browser = $this->organiser();
        $roundId = $this->addRound($browser, 'Change link');
        $this->addSecretPuzzle($roundId, 'Change Link Secret');

        $crawler = $browser->request('GET', $this->puzzlesUrl($roundId));
        $crawler = $browser->click($crawler->filter('[data-automatic-reveal] [data-change-reveal-delay]')->link());
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#reveal-delay input[name="' . self::DELAY_FIELD . '"]'));
        // The back button leads to the puzzles page
        self::assertCount(1, $crawler->filter('a[href="' . $this->puzzlesUrl($roundId) . '"]'));

        $browser->submitForm('Save changes', [self::DELAY_FIELD => '45']);
        $this->assertResponseRedirects($this->puzzlesUrl($roundId));
        self::assertSame(45, $this->round($roundId)->revealDelayMinutes);

        // Only back to this site - anything else falls back to the rounds list
        $browser->request('GET', $this->editUrl($roundId) . '?return=' . rawurlencode('//evil.example/x'));
        $browser->submitForm('Save changes', [self::DELAY_FIELD => '50']);
        $this->assertResponseRedirects(self::ROUNDS_URL);
        self::assertSame(50, $this->round($roundId)->revealDelayMinutes);
    }

    private function organiser(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    /**
     * @return array<string, string>
     */
    private function roundFields(string $name): array
    {
        return [
            'competition_round_form[name]' => $name,
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => self::START_LOCAL,
            'competition_round_form[timezone]' => 'Europe/Vienna',
        ];
    }

    private function addRound(KernelBrowser $browser, string $name, null|string $revealDelayMinutes = null): string
    {
        $browser->request('GET', self::ADD_URL);
        $fields = $this->roundFields($name);

        if ($revealDelayMinutes !== null) {
            $fields[self::DELAY_FIELD] = $revealDelayMinutes;
        }

        $browser->submitForm('Add round', $fields);
        $this->assertResponseRedirects(self::ROUNDS_URL);

        $round = $this->roundNamedOrNull($name);
        self::assertNotNull($round);
        self::assertSame(new DateTimeImmutable(self::START_UTC)->getTimestamp(), $round->startsAt->getTimestamp());

        return $round->id->toString();
    }

    /**
     * A new puzzle kept secret by the round - hidden on the whole site until the round's automatic reveal
     */
    private function addSecretPuzzle(string $roundId, string $name): string
    {
        $roundPuzzleId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: $roundId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: $name,
            piecesCount: 500,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf($roundId),
        ));

        return $roundPuzzleId->toString();
    }

    /**
     * A new puzzle typed into the add form, ticked to stay secret entirely
     */
    private function secretPuzzleForm(Form $form, string $name): Form
    {
        $form['round_puzzle_form[brand]'] = ManufacturerFixture::MANUFACTURER_RAVENSBURGER;
        $form['round_puzzle_form[puzzle]'] = $name;
        $form['round_puzzle_form[piecesCount]'] = '500';
        $hideField = $form['round_puzzle_form[hideUntilRoundStarts]'];
        self::assertInstanceOf(ChoiceFormField::class, $hideField);
        $hideField->tick();
        $form['round_puzzle_form[hideMode]'] = 'entirely';

        return $form;
    }

    /**
     * The round changed while the organiser's page is open (another tab, the internal API): its reveal minutes and, when
     * given, its start - every other field kept
     */
    private function editRoundBehindThePage(string $roundId, int $revealDelayMinutes, null|DateTimeImmutable $startsAt = null): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: $roundId,
            competitionId: self::COMPETITION,
            name: 'kept',
            minutesLimit: 1,
            startsAt: $startsAt ?? TestClock::now(),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            keepFields: $startsAt === null ? EditCompetitionRound::FIELDS : array_values(array_diff(EditCompetitionRound::FIELDS, ['startsAt'])),
            revealDelayMinutes: $revealDelayMinutes,
        ));
    }

    private function roundPuzzleCount(string $roundId): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :roundId', ['roundId' => $roundId]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function rowCount(string $sql, array $parameters = []): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne($sql, $parameters);
        assert(is_int($count));

        return $count;
    }

    private function onlyRoundPuzzleId(string $roundId): string
    {
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT id FROM competition_round_puzzle WHERE round_id = :roundId',
            ['roundId' => $roundId],
        );
        self::assertCount(1, $ids);
        assert(is_string($ids[0]));

        return $ids[0];
    }

    private function boxPhoto(): string
    {
        $path = sys_get_temp_dir() . '/' . uniqid('box-', true) . '.jpg';
        $image = imagecreatetruecolor(400, 300);
        assert($image !== false);
        imagejpeg($image, $path);

        return $path;
    }

    /**
     * Before the next edit request's controller runs: the round is read as it is (so the controller works on that), then
     * the database gets $nextDelay - what another change committing between the form's check and the handler's locks
     * looks like. Needs disableReboot(): one container, one entity manager.
     */
    private function changeDelayBehindTheControllersBack(KernelBrowser $browser, string $roundId, null|int &$nextDelay): void
    {
        $container = $browser->getContainer();
        $eventDispatcher = $container->get('event_dispatcher');
        $entityManager = $container->get(EntityManagerInterface::class);
        $editUrl = $this->editUrl($roundId);

        $eventDispatcher->addListener(\Symfony\Component\HttpKernel\KernelEvents::CONTROLLER, static function (\Symfony\Component\HttpKernel\Event\ControllerEvent $event) use ($entityManager, $roundId, $editUrl, &$nextDelay): void {
            if ($nextDelay === null || !$event->isMainRequest() || $event->getRequest()->getMethod() !== 'POST' || $event->getRequest()->getPathInfo() !== $editUrl) {
                return;
            }

            $entityManager->find(CompetitionRound::class, $roundId);
            $entityManager->getConnection()->executeStatement(
                'UPDATE competition_round SET reveal_delay_minutes = :delay WHERE id = :id',
                ['delay' => $nextDelay, 'id' => $roundId],
            );
            $nextDelay = null;
        });
    }

    /**
     * A delay set behind the form's back - only for what the pages say about it
     */
    private function setDelayInDatabase(string $roundId, int $minutes): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);
        $round->changeRevealDelay($minutes);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @return array{delay: int, startsAt: int, mode: RoundPuzzleReveal, revealAt: null|int, hideUntil: null|int, hideImageUntil: null|int}
     */
    private function snapshot(string $roundId, string $roundPuzzleId): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);
        $row = $entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId);
        self::assertNotNull($row);

        return [
            'delay' => $round->revealDelayMinutes,
            'startsAt' => $round->startsAt->getTimestamp(),
            'mode' => $row->revealMode,
            'revealAt' => $row->revealAt?->getTimestamp(),
            'hideUntil' => $row->puzzle->hideUntil?->getTimestamp(),
            'hideImageUntil' => $row->puzzle->hideImageUntil?->getTimestamp(),
        ];
    }

    private function startPlus(int $minutes): int
    {
        return new DateTimeImmutable(self::START_UTC)->modify("+{$minutes} minutes")->getTimestamp();
    }

    private function round(string $roundId): CompetitionRound
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);

        return $round;
    }

    private function roundNamedOrNull(string $name): null|CompetitionRound
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->getRepository(CompetitionRound::class)->findOneBy([
            'name' => $name,
            'competition' => self::COMPETITION,
        ]);
    }

    private function editUrl(string $roundId): string
    {
        return '/en/edit-event-round/' . $roundId;
    }

    private function addPuzzleUrl(string $roundId): string
    {
        return '/en/add-puzzle-to-round/' . $roundId;
    }

    private function puzzlesUrl(string $roundId): string
    {
        return '/en/manage-round-puzzles/' . $roundId;
    }
}
