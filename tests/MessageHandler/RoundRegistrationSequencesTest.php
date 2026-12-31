<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Message\TakeEntryOutOfRound;
use SpeedPuzzling\Web\Message\UndoParticipantCheckIn;
use SpeedPuzzling\Web\Message\UnmarkParticipantPaid;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequencePerson;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequenceRecord;
use SpeedPuzzling\Web\Tests\RoundRegistration\SequenceStep;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\ParticipantImportRowData;
use SpeedPuzzling\Web\Value\ParticipantImportRows;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Orders of steps nobody thought of: the real messages in fixed-seed sequences on one event, and after every step the
 * promises of docs/features/competitions-management/registration.md "What always holds". A failure prints the sequence.
 * More of them than CI plays: ROUND_REGISTRATION_SEEDS=1-300. To compare two versions of the code: SequenceRecord.
 */
final class RoundRegistrationSequencesTest extends RoundRegistrationTestCase
{
    private const int STEPS = 50;
    private const array PLAYERS = ['Ann' => PlayerFixture::PLAYER_REGULAR, 'Ben' => PlayerFixture::PLAYER_ADMIN, 'Cid' => PlayerFixture::PLAYER_WITH_FAVORITES, 'Dee' => PlayerFixture::PLAYER_WITH_STRIPE];
    private const array NAMES = ['Robin' => '018d0005-0000-0000-0000-0000000000b1', 'Kira' => '018d0005-0000-0000-0000-0000000000b2', 'Finn' => '018d0005-0000-0000-0000-0000000000b3'];
    // People without an account: they register, change and cancel by their e-mailed link
    private const array GUESTS = ['Gia', 'Hal'];
    private const string EXTRA = '018d0005-0000-0000-0000-0000000000a4';
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000a5';
    private const array ROUNDS = [self::FIRST => 'First', self::SECOND => 'Second', self::PAIRS => 'Pairs', self::EXTRA => 'Extra'];

    private null|Randomizer $random = null;
    private string $venueId = '';
    /** @var list<string> */
    private array $story = [];
    private bool $isByRound = false;
    private bool $hasExtra = false;
    /** @var array<string, null|int> the places of the rounds with a limit, and of the event */
    private array $limits = [self::FIRST => 1, self::SECOND => 2];
    private null|int $eventLimit = 4;
    private bool $takesGuests = false;
    /** @var array<string, bool> rows marked paid for the event since the choice was switched off */
    private array $paidWhileOff = [];
    /** @var array<string, int> what somebody removed from the list had paid */
    private array $removed = [];
    /** @var array<string, string> row => who left it while paid for the event, before the choice was on: theirs again when they come back */
    private array $gonePaid = [];

    /**
     * @return iterable<string, array{int, bool}> seed, people without an account register too
     */
    public static function provideSeeds(): iterable
    {
        $asked = $_SERVER['ROUND_REGISTRATION_SEEDS'] ?? null;
        $range = is_string($asked) ? array_map(intval(...), explode('-', $asked)) : [];

        foreach ($range !== [] ? range($range[0], $range[1] ?? $range[0]) : [5, 7, 9, 19, 36, 40, 47, 75, 115, 121, 359] as $seed) {
            yield 'seed ' . $seed => [$seed, false];
        }

        foreach ($range !== [] ? range($range[0], $range[1] ?? $range[0]) : [2, 10, 15, 136] as $seed) {
            yield 'guests, seed ' . $seed => [$seed, true];
        }
    }

    #[DataProvider('provideSeeds')]
    public function testWhateverTheOrderNothingIsLostAndNobodyIsTwice(int $seed, bool $takesGuests): void
    {
        $this->takesGuests = $takesGuests;
        $this->random = new Randomizer(new Mt19937($seed));
        $this->setTheScene();
        $this->switchTo($this->number(0, 1) === 1);
        $before = $this->people();
        $record = SequenceRecord::asked(($takesGuests ? 'guests-' : 'seed-') . $seed);

        for ($i = 0; $i < self::STEPS; $i++) {
            // The container's own clock (config/services_test.php), new with every kernel
            self::getContainer()->get(ClockInterface::class)->sleep(60);
            $step = $this->nextStep($before);

            if ($step->message === null) {
                continue;
            }

            $wasByRound = $this->isByRound;
            $mails = count(self::getMailerMessages());
            $refused = $this->play($step->message);
            $this->story[] = $step->said . ($refused !== null ? ' - refused: ' . $refused : '');
            $after = $this->people();
            $this->record($record, $after, $mails);

            if ($refused !== null) {
                self::assertEquals($before, $after, $this->tell('A refused step changed something'));

                continue;
            }

            $this->checkPlaces($step, $before, $after);
            $this->checkPayments($step, $before, $after, $wasByRound);
            $this->checkWaits($step, $before, $after, $wasByRound);
            $this->checkMails($after, $mails);
            $this->checkAddresses();
            $before = $after;
        }

        $record?->write();
    }

    /**
     * What was done, what the database holds, what the pages read of it, and what was sent
     *
     * @param array<string, SequencePerson> $people
     */
    private function record(null|SequenceRecord $record, array $people, int $mailsBefore): void
    {
        if ($record === null) {
            return;
        }

        $container = self::getContainer();
        $record->add('STEP', array_last($this->story));
        $record->add('people', $people);
        $record->add('rounds', $container->get(GetRegistrationRounds::class)->ofCompetition(self::EVENT));
        $record->add('event', $container->get(CountCompetitionRegistrations::class)->of(self::EVENT));
        $record->add('registrations', $container->get(GetRoundRegistrations::class)->ofCompetition(self::EVENT));
        $record->add('sheet', $container->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, null));

        $event = $container->get(GetCompetitionEvents::class)->byId(self::EVENT);

        foreach ([...self::PLAYERS, 'a visitor' => null] as $name => $playerId) {
            $record->add('page of ' . $name, $container->get(GetEventAttendance::class)->forEvent($event, $playerId, true, withClaimMatch: true));
        }

        foreach (array_slice(self::getMailerMessages(), $mailsBefore) as $mail) {
            $record->add('mail', $mail instanceof TemplatedEmail ? [$mail->getTo()[0]->getAddress(), $mail->getSubject(), $mail->getHtmlTemplate(), $mail->getHtmlBody()] : $mail->toString());
        }
    }

    /**
     * @param array<string, SequencePerson> $before
     * @param array<string, SequencePerson> $after
     */
    private function checkPlaces(SequenceStep $step, array $before, array $after): void
    {
        // Nobody has two places, or a place and a wait, in one round - on however many rows
        $held = [];

        foreach ($after as $person) {
            foreach ([...array_keys($person->places), ...$person->waits()] as $roundId) {
                self::assertArrayNotHasKey($person->key() . $roundId, $held, $this->tell($person->name . ' is twice in ' . self::ROUNDS[$roundId]));
                $held[$person->key() . $roundId] = true;
            }

            self::assertFalse($this->isByRound && $person->isOnTheEventsWaitlist && $person->places !== [], $this->tell($person->name . ' is on the event\'s waitlist and has a place in a round'));
            self::assertFalse(
                $this->isByRound && $person->isTheirOwnRow && $person->isOnTheEventsWaitlist === false && $person->isHere === false && $person->places === [] && $person->asked !== [] && $person->payments === 0,
                $this->tell($person->name . ' is going with nothing but a wait'),
            );
            self::assertTrue($this->isByRound || $person->asked === [], $this->tell($person->name . ' waits for a round nobody chooses'));
        }

        if ($this->isByRound === false || $step->isTheirOwn === false) {
            return;
        }

        // The person's own step passes nobody waiting and takes no place that is not there
        foreach ($this->limits as $roundId => $limit) {
            // A name somebody let go of keeps the place the organiser gave it
            $new = array_diff_key(array_diff(self::peopleIn($after, $roundId), self::peopleIn($before, $roundId)), self::peopleIn($before, $roundId));

            if ($new !== [] && $limit !== null) {
                // Everybody waiting has a place kept for them
                $waiting = array_intersect(self::waitingFor($before, $roundId), self::waitingFor($after, $roundId));
                self::assertLessThanOrEqual($limit, count(self::peopleIn($after, $roundId)) + count($waiting), $this->tell('Somebody new passes the people waiting for ' . self::ROUNDS[$roundId] . ', or it has more people than places'));
            }
        }

        $going = count(array_filter($after, static fn (SequencePerson $person): bool => $person->isOnTheEventsWaitlist === false));
        $wereGoing = count(array_filter($before, static fn (SequencePerson $person): bool => $person->isOnTheEventsWaitlist === false));
        self::assertTrue($this->eventLimit === null || $going <= max($this->eventLimit, $wereGoing), $this->tell('More people are going than the event has places'));
    }

    /**
     * A payment goes only where the step says so, one payment pays for one round, and nobody who has paid is asked again
     *
     * @param array<string, SequencePerson> $before
     * @param array<string, SequencePerson> $after
     */
    private function checkPayments(SequenceStep $step, array $before, array $after, bool $wasByRound): void
    {
        $about = array_filter(
            [...array_keys($before), ...array_keys($after)],
            static fn (string $id): bool => array_intersect([$id, ($before[$id] ?? null)?->playerId, ($after[$id] ?? null)?->playerId], $step->people) !== [],
        );
        $had = $has = 0;

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $id) {
            $then = $before[$id] ?? null;
            $now = $after[$id] ?? null;
            $name = ($now ?? $then)?->name;
            $paidThen = $then->payments ?? 0;
            $paidNow = $now->payments ?? 0;
            self::assertFalse($this->isByRound && $now?->isPaidForTheEvent === true, $this->tell($name . ' paid for the event, where every payment is of a round'));

            if (in_array($id, $about, true)) {
                $had += $paidThen;
                $has += $paidNow;
            } elseif ($wasByRound && $this->isByRound === false) {
                self::assertSame($paidThen, $paidNow, $this->tell('The switch changed what ' . $name . ' paid'));
                self::assertSame($then !== null && $paidThen >= max(1, count($then->places)), $now?->isPaidForTheEvent, $this->tell($name . ' is paid for the event only when every round is'));
            } elseif ($wasByRound === false && $this->isByRound && isset($this->paidWhileOff[$id])) {
                self::assertSame(max($paidThen, count($then->places ?? []), 1), $paidNow, $this->tell($name . ' paid for the event: for every round they are in'));
            } else {
                self::assertSame($paidThen, $paidNow, $this->tell('What ' . $name . ' paid changed and the step says nothing of it'));
            }

            if ($this->isByRound === false && $wasByRound === false) {
                self::assertTrue(in_array($id, $about, true) || ($then->isPaidForTheEvent ?? false) === ($now->isPaidForTheEvent ?? false), $this->tell($name . ' paid for the event changed'));
            }
        }

        self::assertGreaterThanOrEqual($had - $step->less, $has, $this->tell('A payment is lost'));
        // "Paid" of the event was for every round they were in
        $theirsAgain = count(array_intersect($this->gonePaid, $step->people)) * count(self::ROUNDS);
        self::assertLessThanOrEqual($had + $step->more + $theirsAgain, $has, $this->tell('A payment came from nowhere'));

        $this->gonePaid = array_diff_key($this->gonePaid, $after);

        foreach (array_diff_key($before, $after) as $person) {
            // Rounds paid before the choice was switched off are theirs again too (RoundRegistrations::endPayments())
            if ($person->isPaidForTheEvent || ($this->isByRound === false && $person->payments > 0)) {
                $this->gonePaid[$person->id] = $person->key();
            }
        }

        // What the organiser and the person read
        $read = $this->isByRound ? self::getContainer()->get(GetRoundRegistrations::class)->ofCompetition(self::EVENT) : [];

        foreach ($this->isByRound ? $after : [] as $id => $person) {
            $paidRounds = [];

            foreach ($read[$id]->rounds ?? [] as $registrant) {
                if ($registrant->isPaid()) {
                    $paidRounds[] = $registrant->roundId;
                }
            }

            self::assertCount($person->payments - count($paidRounds), $read[$id]->paidAhead ?? [], $this->tell('The organiser does not see every payment of ' . $person->name));

            self::assertCount(min($person->payments, count($person->places)), $paidRounds, $this->tell($person->name . ' has a place to pay for and a payment without one, or a payment for two'));

            // Whoever let go of a name on the organiser's list left nothing of their own there (a paid one is the organiser's
            // to sort out)
            if ($person->playerId === null && ($before[$id] ?? null)?->playerId !== null) {
                self::assertSame([], array_values(array_diff($person->chosen, $paidRounds)), $this->tell($person->name . ' still has what somebody chose'));
            }
        }
    }

    /**
     * A wait ends with a place somebody gives, or by a step that says so. Under a place they got another way it rests
     *
     * @param array<string, SequencePerson> $before
     * @param array<string, SequencePerson> $after
     */
    private function checkWaits(SequenceStep $step, array $before, array $after, bool $wasByRound): void
    {
        if ($this->isByRound === false || $wasByRound === false) {
            return;
        }

        foreach ($before as $id => $person) {
            $mayEnd = $step->endsWaits && array_intersect([$id, $person->playerId], $step->people) !== [];

            foreach ($mayEnd ? [] : $person->asked as $roundId) {
                self::assertTrue(
                    array_any($after, static fn (SequencePerson $now): bool => $now->key() === $person->key() && (in_array($roundId, $now->asked, true) || ($now->id !== $id && array_key_exists($roundId, $now->places)))),
                    $this->tell($person->name . ' waits for ' . self::ROUNDS[$roundId] . ' no more'),
                );
            }
        }
    }

    /**
     * No e-mail asks for money somebody owes nothing of
     *
     * @param array<string, SequencePerson> $after
     */
    private function checkMails(array $after, int $sentBefore): void
    {
        foreach (array_slice(self::getMailerMessages(), $sentBefore) as $mail) {
            if ($this->isByRound === false || $mail instanceof TemplatedEmail === false || ($mail->getContext()['withPayment'] ?? false) !== true) {
                continue;
            }

            $player = array_search($mail->getTo()[0]->getAddress(), ['Ann' => PlayerFixture::PLAYER_REGULAR_EMAIL, 'Ben' => PlayerFixture::PLAYER_ADMIN_EMAIL, 'Cid' => PlayerFixture::PLAYER_WITH_FAVORITES_EMAIL, 'Dee' => PlayerFixture::PLAYER_WITH_STRIPE_EMAIL], true);
            $guestRow = $player === false ? $this->rowOfGuest(ucfirst(strstr($mail->getTo()[0]->getAddress(), '@', true) ?: '')) : null;
            $theirs = array_filter($after, static fn (SequencePerson $person): bool => $guestRow !== null ? $person->id === $guestRow : $person->playerId === (self::PLAYERS[$player] ?? ''));
            self::assertTrue(array_any($theirs, static fn (SequencePerson $person): bool => count($person->places) > $person->payments), $this->tell('The e-mail asks ' . $mail->getTo()[0]->getAddress() . ' for money they owe nothing of'));
        }
    }

    /**
     * @param array<string, SequencePerson> $people
     */
    private function nextStep(array $people): SequenceStep
    {
        $who = $this->oneOf(array_keys(self::PLAYERS));
        $playerId = self::PLAYERS[$who];
        $own = array_filter($people, static fn (SequencePerson $person): bool => $person->playerId === $playerId);
        $paid = array_sum(array_map(static fn (SequencePerson $person): int => $person->payments + ($person->isPaidForTheEvent ? 1 : 0), $own));
        $person = $people !== [] ? $this->oneOf(array_values($people)) : null;
        $withPlaces = array_values(array_filter($people, static fn (SequencePerson $person): bool => $person->places !== []));
        // Most of what an organiser does is about somebody in a round
        $entrant = $withPlaces !== [] && $this->number(0, 4) > 0 ? $this->oneOf($withPlaces) : $person;
        $listed = $this->oneOf(array_keys(self::NAMES));
        $listedId = self::NAMES[$listed];
        $releases = $this->number(0, 1) === 1;
        $yes = $releases ? ' (yes to a paid one)' : '';
        $rounds = array_keys(array_filter(self::ROUNDS, fn (string $name, string $id): bool => $id !== self::EXTRA || $this->hasExtra, ARRAY_FILTER_USE_BOTH));
        $roundId = $this->oneOf($rounds);
        $round = self::ROUNDS[$roundId];
        $some = array_values(array_filter($rounds, fn (): bool => $this->number(0, 1) === 1));
        $theirs = array_merge(...array_values(array_map(static fn (SequencePerson $person): array => [...array_keys($person->places), ...$person->waits()], $own)));
        $back = array_values(array_filter($theirs, fn (): bool => $this->number(0, 2) > 0));
        $names = implode(' + ', array_intersect_key(self::ROUNDS, array_flip($some !== [] ? $some : [$roundId])));
        $agreed = $releases && $own !== [] ? $this->paymentIds(array_keys($own)) : [];
        $less = $releases ? $paid : 0;
        // One payment for one round - all of them only with the last one
        $lessBack = $releases && count($back) < count($theirs) ? min($paid, count($back)) : $less;
        // What was paid for a name of the organiser's list stays with it
        $lessAtTheEnd = $this->isByRound && array_any($own, static fn (SequencePerson $person): bool => $person->isTheirOwnRow === false) ? 0 : ($this->isByRound ? $less : $paid);
        $both = [$playerId, $listedId];
        // Without the choice a payment goes with the row the player lets go of, as it always did
        $lessWhenOff = $this->isByRound ? 0 : $paid;

        return match ($this->number(1, $this->takesGuests ? 42 : 30)) {
            1, 2, 3, 4 => $this->isByRound
                ? new SequenceStep($who . ' chooses ' . $names, new ChooseRegistrationRounds(self::EVENT, $playerId, $some !== [] ? $some : [$roundId]), [$playerId], isTheirOwn: true)
                : new SequenceStep($who . ' registers', new JoinCompetition(self::EVENT, $playerId), [$playerId]),
            5, 6 => $this->isByRound && $back !== []
                ? new SequenceStep($who . ' gives back ' . implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id], $back)) . $yes, new ChooseRegistrationRounds(self::EVENT, $playerId, [], $back, releasedPayments: $agreed), [$playerId], less: $lessBack, endsWaits: true, isTheirOwn: true)
                : SequenceStep::nothingToDo(),
            7 => $own !== [] ? new SequenceStep($who . ' does not go' . $yes, new LeaveCompetition(self::EVENT, $playerId, releasedPayments: $agreed), [$playerId], less: $lessAtTheEnd, endsWaits: true) : SequenceStep::nothingToDo(),
            8 => $this->isByRound
                ? new SequenceStep($who . ' is not on the list, chooses ' . $round . $yes, new ChooseRegistrationRounds(self::EVENT, $playerId, [$roundId], releasedPayments: $agreed, notOnTheList: true), [$playerId], less: $less, endsWaits: true, isTheirOwn: true)
                : SequenceStep::nothingToDo(),
            9 => new SequenceStep($who . ' picks ' . $listed . $yes, new JoinCompetition(self::EVENT, $playerId, $listedId, $releases), $both, less: $less, endsWaits: true),
            10 => new SequenceStep($who . ' opens the link of ' . $listed . $yes, new ClaimParticipantByToken(self::EVENT, 'Sequence' . $listed . 'Token', $playerId, switch: true, releasesOwnRegistration: $releases), $both, less: $less, endsWaits: true),
            11 => new SequenceStep($who . ' accepts the invitation as ' . $listed, $this->invitation($listedId, $playerId), $both, less: $lessWhenOff),
            12 => ($people[$listedId] ?? null)?->playerId === $playerId ? new SequenceStep($who . ' says "Not me"', new LeaveCompetition(self::EVENT, $playerId, $listedId), $both, endsWaits: true) : SequenceStep::nothingToDo(),
            13, 14 => $this->organiser($person, $roundId, [RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlaceAndMarkPaid]),
            15, 16 => $this->organiser($entrant, $roundId, [RoundRegistrationAction::MarkPaid, RoundRegistrationAction::MarkPaid, RoundRegistrationAction::UnmarkPaid]),
            17 => $this->organiser($entrant, $roundId, [RoundRegistrationAction::CheckIn, RoundRegistrationAction::UndoCheckIn]),
            18, 19 => $this->inTheSheet($entrant, $some !== [] ? $some : [$roundId]),
            20 => $this->removal($listed, $people[$listedId] ?? null),
            21, 22 => new SequenceStep($this->isByRound ? 'the choice is switched off' : 'the choice is switched on', fn () => $this->switchTo($this->isByRound === false)),
            23 => $this->hasExtra
                ? new SequenceStep('Extra is deleted', new DeleteCompetitionRound(self::EXTRA, self::EVENT), array_keys($people), endsWaits: true)
                : new SequenceStep('Extra is added', new AddCompetitionRound(Uuid::fromString(self::EXTRA), self::EVENT, 'Extra', 60, $this->now()->modify('+62 days'), 'Europe/Prague', null, null)),
            24 => $this->link($people[$listedId] ?? null, $who),
            25 => $this->import($people, $some),
            26 => $this->takeOut($entrant, $entrant !== null && $entrant->places !== [] ? $this->oneOf(array_keys($entrant->places)) : $roundId),
            27, 28 => new SequenceStep($who . ' checks in at the venue as ' . $listed, fn () => $this->checkInAtTheVenue($playerId, $listedId, self::NAMES[$this->oneOf(array_keys(self::NAMES))], $people), array_values(array_unique([$playerId, ...array_values(self::NAMES)])), less: $lessWhenOff),
            29 => $person !== null ? new SequenceStep('the host takes the check-in of ' . $person->name . ' back', new TakeBackVenueCheckIn(self::EVENT, $person->id, PlayerFixture::PLAYER_ADMIN), [$person->id, $person->key()], endsWaits: true) : SequenceStep::nothingToDo(),
            30 => $this->rareStep($who, $playerId, $own),
            default => $this->guest($this->oneOf(self::GUESTS), $people, $who, $some !== [] ? $some : [$roundId], $releases, $less),
        };
    }

    /**
     * Somebody without an account asks, confirms by the link, changes their rounds or cancels by it - or the organiser
     * removes them, or an account takes the registration over by its link
     *
     * @param array<string, SequencePerson> $people
     * @param non-empty-list<string> $rounds
     */
    private function guest(string $guest, array $people, string $who, array $rounds, bool $releases, int $lessOfTheAccount): SequenceStep
    {
        $names = implode(' + ', array_intersect_key(self::ROUNDS, array_flip($rounds)));
        $yes = $releases ? ' (yes to a paid one)' : '';
        $row = $this->rowOfGuest($guest);
        $person = $people[$row ?? ''] ?? null;
        $pendingId = $this->database->fetchOne('SELECT id FROM guest_registration WHERE name = ? AND participant_id IS NULL', [$guest]);

        if (is_string($pendingId)) {
            return $this->number(0, 5) === 0
                ? new SequenceStep($guest . ' says "This was not me"', new CancelGuestRegistration(self::EVENT, $pendingId))
                : new SequenceStep($guest . ' confirms by the link', new ConfirmGuestRegistration(self::EVENT, $pendingId), isTheirOwn: true);
        }

        if ($person === null) {
            return new SequenceStep($guest . ' asks to register without an account for ' . $names, function () use ($guest, $rounds): void {
                $this->forgetMailsTo(strtolower($guest) . '@example.com');
                $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, $guest, null, strtolower($guest) . '@example.com', 'en', $this->isByRound ? $rounds : []));
            });
        }

        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE participant_id = ?', [$person->id]);
        $token = $this->database->fetchOne('SELECT claim_token FROM competition_participant WHERE id = ?', [$person->id]);
        self::assertIsString($id);
        $agreed = $releases ? $this->paymentIds([$person->id]) : [];
        $all = $person->payments + ($person->isPaidForTheEvent ? 1 : 0);
        $back = array_values(array_intersect([...array_keys($person->places), ...$person->waits()], $rounds));

        return match ($this->number(1, 8)) {
            1, 2 => $this->isByRound
                ? new SequenceStep($guest . ' adds ' . $names . ' by the link', new ChangeGuestRegistration(self::EVENT, $id, $rounds), [$person->id], isTheirOwn: true)
                : SequenceStep::nothingToDo(),
            3, 4 => $this->isByRound && $back !== []
                ? new SequenceStep($guest . ' gives back ' . implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id], $back)) . $yes, new ChangeGuestRegistration(self::EVENT, $id, [], $back, releasedPayments: $agreed, mayEnd: true), [$person->id], less: $releases ? $all : 0, endsWaits: true, isTheirOwn: true)
                : SequenceStep::nothingToDo(),
            5 => new SequenceStep($guest . ' cancels by the link' . $yes, new CancelGuestRegistration(self::EVENT, $id, $agreed), [$person->id], less: $this->isByRound && $releases === false ? 0 : $all, endsWaits: true),
            6 => new SequenceStep($guest . ' is removed by the organiser', $this->sheetOf(SheetChange::remove($person->id)), [$person->id], less: $all, endsWaits: true),
            default => is_string($token)
                ? new SequenceStep($who . ' connects the registration of ' . $guest . $yes, new ClaimParticipantByToken(self::EVENT, $token, self::PLAYERS[$who], switch: true, releasesOwnRegistration: $releases), [self::PLAYERS[$who], $person->id], less: $lessOfTheAccount, endsWaits: true)
                : SequenceStep::nothingToDo(),
        };
    }

    /**
     * @return null|string the row they have at the event - they may have others the organiser removed
     */
    private function rowOfGuest(string $guest): null|string
    {
        $row = $this->database->fetchOne('SELECT gr.participant_id FROM guest_registration gr INNER JOIN competition_participant cp ON cp.id = gr.participant_id WHERE gr.name = ? AND cp.deleted_at IS NULL', [$guest]);

        return is_string($row) ? $row : null;
    }

    /**
     * Whoever ended a registration made without an account left no address behind
     */
    private function checkAddresses(): void
    {
        $left = $this->database->fetchFirstColumn('SELECT cp.name FROM competition_participant cp WHERE cp.competition_id = ? AND cp.deleted_at IS NOT NULL AND cp.email IS NOT NULL AND NOT EXISTS (SELECT 1 FROM guest_registration gr WHERE gr.participant_id = cp.id)', [self::EVENT]);
        self::assertSame([], $left, $this->tell('The address stayed'));
    }

    /**
     * @param array<string, SequencePerson> $own
     */
    private function rareStep(string $who, string $playerId, array $own): SequenceStep
    {
        if ($this->number(0, 2) > 0) {
            $limits = [self::FIRST => $this->oneOf([1, 2, null]), self::SECOND => $this->oneOf([1, 2, 3]), self::PAIRS => $this->oneOf([null, 2])];
            $event = $this->oneOf([3, 4, 6, null]);

            return new SequenceStep('the organiser changes the places: ' . json_encode([...array_values($limits), $event]), function () use ($limits, $event): void {
                $this->limits = $limits;
                $this->eventLimit = $event;
                $this->switchTo($this->isByRound);
            });
        }

        $theirs = array_filter($own, static fn (SequencePerson $person): bool => $person->isTheirOwnRow);

        return new SequenceStep($who . ' deletes the account', new DeletePlayer($playerId), [$playerId], less: array_sum(array_map(static fn (SequencePerson $person): int => $person->payments + ($person->isPaidForTheEvent ? 1 : 0), $theirs)), endsWaits: true);
    }

    /**
     * @param non-empty-list<RoundRegistrationAction> $actions
     */
    private function organiser(null|SequencePerson $person, string $roundId, array $actions): SequenceStep
    {
        $action = $this->oneOf($actions);
        $isForAll = $this->number(0, 1) === 1;

        if ($person === null) {
            return SequenceStep::nothingToDo();
        }

        $all = $person->payments + 1;
        $less = $action === RoundRegistrationAction::UnmarkPaid ? ($isForAll || $this->isByRound === false ? $all : 1) : 0;

        if ($this->isByRound) {
            $rounds = array_filter([...array_keys($person->places), ...$person->waits()], static fn (string $id): bool => $isForAll || $id === $roundId);
            $more = match ($action) {
                RoundRegistrationAction::MarkPaid => count(array_intersect($rounds, array_keys($person->places))),
                RoundRegistrationAction::GivePlaceAndMarkPaid => count(array_intersect($rounds, $person->waits())),
                default => 0,
            };

            return new SequenceStep($action->value . ' ' . $person->name . ($isForAll ? '' : ' in ' . self::ROUNDS[$roundId]), new ManageRoundRegistration(self::EVENT, $person->id, $action, $isForAll ? null : $roundId), [$person->id], $less, $more, $action->givesPlace());
        }

        $message = match ($action) {
            RoundRegistrationAction::MarkPaid, RoundRegistrationAction::GivePlaceAndMarkPaid => new MarkParticipantPaid(self::EVENT, $person->id, promoteFromWaitlist: true),
            RoundRegistrationAction::UnmarkPaid => new UnmarkParticipantPaid(self::EVENT, $person->id),
            RoundRegistrationAction::CheckIn => new CheckInParticipant(self::EVENT, $person->id),
            RoundRegistrationAction::UndoCheckIn => new UndoParticipantCheckIn(self::EVENT, $person->id),
            RoundRegistrationAction::GivePlace => null,
        };

        return new SequenceStep($action->value . ' ' . $person->name . ' for the event', $message, [$person->id], $less);
    }

    /**
     * One person in or out of one or several rounds, in one save
     *
     * @param non-empty-list<string> $rounds
     */
    private function inTheSheet(null|SequencePerson $person, array $rounds): SequenceStep
    {
        if ($person === null) {
            return SequenceStep::nothingToDo();
        }

        $said = [];
        $changes = [];

        foreach ($rounds as $roundId) {
            $isIn = array_key_exists($roundId, $person->places);
            $team = $person->places[$roundId] ?? null;
            $changes[] = SheetChange::place($person->id, $roundId, $isIn ? ($team !== null ? SheetChange::teamPlace($team) : SheetChange::IN) : SheetChange::OUT, $isIn ? SheetChange::OUT : SheetChange::IN);
            $said[] = ($isIn ? 'out of ' : 'into ') . self::ROUNDS[$roundId];
        }

        if ($this->number(0, 3) === 0 && array_key_exists(self::PAIRS, $person->places) === false) {
            // In a new pair of their own
            $teamId = Uuid::uuid7()->toString();
            $changes = [SheetChange::newTeam($teamId, self::PAIRS, 'Pair'), SheetChange::place($person->id, self::PAIRS, SheetChange::OUT, SheetChange::teamPlace($teamId))];
            $said = ['into a pair'];
        }

        return new SequenceStep('the sheet: ' . $person->name . ' ' . implode(', ', $said), $this->sheetOf(...$changes), [$person->id]);
    }

    /**
     * The organiser says who a name is - or that it is nobody's
     */
    private function link(null|SequencePerson $listed, string $who): SequenceStep
    {
        if ($listed === null) {
            return SequenceStep::nothingToDo();
        }

        $playerId = self::PLAYERS[$who];
        $to = $listed->playerId !== null && $this->number(0, 2) > 0 ? null : $playerId;
        $isNotThem = $this->number(0, 1) === 1;

        return new SequenceStep(
            'the sheet: ' . $listed->name . ($to === null ? ' is nobody\'s' . ($isNotThem ? ', not this person' : '') : ' is ' . $who),
            $this->sheetOf(SheetChange::player($listed->id, $listed->playerId, $to, $to === null && $isNotThem)),
            array_values(array_filter([$listed->id, $listed->playerId, $to])),
            less: $this->isByRound ? 0 : 9,
            endsWaits: true,
        );
    }

    private function removal(string $name, null|SequencePerson $person): SequenceStep
    {
        $id = self::NAMES[$name];

        if ($person !== null) {
            $paid = $person->payments + ($person->isPaidForTheEvent ? 1 : 0);
            $this->removed[$id] = $paid;

            return new SequenceStep($name . ' is removed from the list', $this->sheetOf(SheetChange::remove($id)), [$id], less: $paid, endsWaits: true);
        }

        return new SequenceStep($name . ' comes back to the list', $this->sheetOf(SheetChange::restore($id)), [$id], more: $this->removed[$id] ?? 0);
    }

    private function sheetOf(SheetChange ...$changes): ApplyParticipantSheetChanges
    {
        self::assertNotEmpty($changes);

        return new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()->toString(), [new SheetChangeGroup('g1', array_values($changes))]);
    }

    /**
     * A file with two of the names and their rounds; the full sync also takes everybody out of the rounds it does not name
     *
     * @param array<string, SequencePerson> $people
     * @param list<string> $rounds
     */
    private function import(array $people, array $rounds): SequenceStep
    {
        $names = array_intersect_key($people, array_flip(self::NAMES));
        $mode = $this->number(0, 1) === 1 ? ParticipantImportMode::Sync : ParticipantImportMode::Update;
        $data = [];

        foreach (array_values($mode === ParticipantImportMode::Sync ? $people : $names) as $index => $person) {
            $in = isset($names[$person->id]) ? $rounds : array_keys($person->places);
            $data[] = new ParticipantImportRowData(rowNumber: $index + 2, name: $person->name, participantId: $person->id, roundNames: implode(', ', array_map(static fn (string $id): string => self::ROUNDS[$id], $in)));
        }

        if ($data === []) {
            return SequenceStep::nothingToDo();
        }

        $rows = new ParticipantImportRows($data, roundsMapped: true);
        $plan = self::getContainer()->get(ParticipantImportPlanner::class)->plan(self::EVENT, $rows, $mode);

        return new SequenceStep('the import (' . $mode->value . '): the names are in ' . implode(' + ', array_map(static fn (string $id): string => self::ROUNDS[$id], $rounds)), new ApplyParticipantImport(self::EVENT, $rows, $mode->value, $plan->fingerprint, $plan->removals->count()));
    }

    /**
     * From the round's own page, with whoever is in the pair
     */
    private function takeOut(null|SequencePerson $person, string $roundId): SequenceStep
    {
        if ($person === null || array_key_exists($roundId, $person->places) === false) {
            return SequenceStep::nothingToDo();
        }

        $team = $person->places[$roundId];
        $entryId = $this->database->fetchOne('SELECT id FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [$person->id, $roundId]);
        self::assertIsString($entryId);

        return new SequenceStep('the round\'s page: ' . $person->name . ' out of ' . self::ROUNDS[$roundId], new TakeEntryOutOfRound(self::EVENT, $roundId, $team !== null ? 'team:' . $team : 'participant_round:' . $entryId));
    }

    /**
     * The host says yes to a wait at the door: they are the name they give
     *
     * @param array<string, SequencePerson> $people
     */
    private function checkInAtTheVenue(string $playerId, string $listedId, string $partnerId, array $people): void
    {
        $partner = $people[$partnerId] ?? null;
        $teams = $partner !== null && $partnerId !== $listedId && $this->number(0, 1) === 1
            ? [new VenueTeam(self::PAIRS, [new OnlineJoinMember($partner->name)])]
            : [];
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: self::EVENT,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: $playerId,
            typedName: null,
            insteadOfName: null,
            waitToken: OnlineToken::generate(),
            teams: $teams,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);
        $this->story[] = '(at the door: ' . ($outcome->waitToken !== null ? 'waits for the host' : 'in') . ($teams !== [] ? ', with ' . $partner->name : '') . ')';

        if ($outcome->waitToken === null) {
            return;
        }

        $own = array_find($people, static fn (SequencePerson $person): bool => $person->playerId === $playerId);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(self::EVENT, $outcome->checkInId, PlayerFixture::PLAYER_ADMIN, true, $own->id ?? $listedId, withoutPartners: $teams === [], partners: $teams !== [] ? [self::PAIRS => [$partner->id]] : []));
    }

    /**
     * A partner named them in a round the row is in already (a pair's join form)
     */
    private function invitation(string $participantId, string $playerId): null|AnswerCompetitionJoinInvite
    {
        $entryId = $this->database->fetchOne('SELECT cpr.id FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cp.id = ? AND cp.deleted_at IS NULL ORDER BY cpr.round_id LIMIT 1', [$participantId]);

        if ($entryId === false || $this->database->fetchOne('SELECT 1 FROM player WHERE id = ?', [$playerId]) === false) {
            return null;
        }

        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_join_invite', ['id' => $id, 'participant_round_id' => $entryId, 'invited_player_id' => $playerId, 'created_at' => TestClock::sqlParameter()]);

        return new AnswerCompetitionJoinInvite(self::EVENT, $id, $playerId, accept: true);
    }

    /**
     * Three names on the organiser's list, a round for pairs, and an online venue the event is played at today
     */
    private function setTheScene(): void
    {
        foreach (self::NAMES as $name => $id) {
            $this->database->insert('competition_participant', ['id' => $id, 'competition_id' => self::EVENT, 'name' => $name . ' Listed', 'source' => 'imported', 'claim_token' => 'Sequence' . $name . 'Token']);
        }

        $this->messageBus->dispatch(new AddCompetitionRound(Uuid::fromString(self::PAIRS), self::EVENT, 'Pairs', 60, $this->now()->modify('+170 minutes'), 'Europe/Prague', null, null, RoundCategory::Duo));
        $this->database->executeStatement("UPDATE competition_round SET name = CASE id WHEN :first THEN 'First' ELSE 'Second' END WHERE id IN (:first, :second)", ['first' => self::FIRST, 'second' => self::SECOND]);
        $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::NAMES['Robin'], 'round_id' => self::SECOND]);
        $this->database->update('competition', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'is_online' => 'true'], ['id' => self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new EnableOnlineRound(self::EVENT, self::PAIRS, PlayerFixture::PLAYER_ADMIN));
        $this->venueId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SetUpOnlineVenue($this->venueId, OrganizationFixture::ORGANIZATION_RIVERBEND));
        $this->messageBus->dispatch(new UpdateOnlineVenue(OrganizationFixture::ORGANIZATION_RIVERBEND, OnlineVenueScene::SLUG, OnlineVenueScene::PASSCODE));
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OrganizationFixture::ORGANIZATION_RIVERBEND, true));
        $this->messageBus->dispatch(new ChangeOnlineVenueDoor(OrganizationFixture::ORGANIZATION_RIVERBEND, OnlineVenueScene::anyoneWithThePasscode()));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function switchTo(bool $isByRound): void
    {
        $this->byRound(array_map(static fn (string $roundId, null|int $places): RoundPlaces => new RoundPlaces($roundId, $places, false), array_keys($this->limits), array_values($this->limits)), capacity: $this->eventLimit, on: $isByRound, withoutAccount: $this->takesGuests);
        $this->isByRound = $isByRound;
    }

    /**
     * @return null|string why the site refused it
     */
    private function play(object $message): null|string
    {
        $wasByRound = $this->isByRound;
        $before = $this->people();

        try {
            $message instanceof \Closure ? $message() : $this->messageBus->dispatch($message);
        } catch (\Throwable $refused) {
            while ($refused instanceof HandlerFailedException && $refused->getPrevious() !== null) {
                $refused = $refused->getPrevious();
            }

            if ($refused instanceof HttpExceptionInterface === false && str_starts_with($refused::class, 'SpeedPuzzling\Web\Exceptions\\') === false) {
                throw new \RuntimeException($this->tell('The last step after these failed: ' . $refused::class . ' ' . $refused->getMessage()), previous: $refused);
            }

            return new \ReflectionClass($refused)->getShortName() . (property_exists($refused, 'refusal') && $refused->refusal instanceof \BackedEnum ? ' ' . $refused->refusal->value : '');
        } finally {
            // As in the next request
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        $this->hasExtra = match (true) {
            $message instanceof AddCompetitionRound => true,
            $message instanceof DeleteCompetitionRound => false,
            default => $this->hasExtra,
        };

        $this->notePaidWhileOff($wasByRound, $before);

        return null;
    }

    /**
     * @param array<string, SequencePerson> $before
     */
    private function notePaidWhileOff(bool $wasByRound, array $before): void
    {
        if ($wasByRound) {
            $this->paidWhileOff = [];

            return;
        }

        foreach ($this->isByRound ? [] : $this->people() as $id => $person) {
            if ($person->isPaidForTheEvent === false) {
                unset($this->paidWhileOff[$id]);
            } elseif (($before[$id] ?? null)?->isPaidForTheEvent !== true) {
                $this->paidWhileOff[$id] = true;
            }
        }
    }

    /**
     * @return array<string, SequencePerson> everybody on the list as the database holds them
     */
    private function people(): array
    {
        /** @var list<array{id: string, player_id: null|string, name: string, source: string, registration_status: null|string, places: string, asked: string, payments: int, chosen: string, is_here: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cp.id, cp.player_id, cp.name, cp.source, cp.registration_status, cp.checked_in_at IS NOT NULL AS is_here,
    (SELECT COALESCE(json_object_agg(cpr.round_id, cpr.team_id ORDER BY cpr.round_id), '{}') FROM competition_participant_round cpr WHERE cpr.participant_id = cp.id) AS places,
    (SELECT COALESCE(json_object_agg(crr.round_id, crr.id ORDER BY crr.round_id), '{}') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.round_id IS NOT NULL AND crr.waiting_since IS NOT NULL) AS asked,
    (SELECT COUNT(*) FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.paid_at IS NOT NULL) AS payments,
    (SELECT COALESCE(json_object_agg(crr.round_id, crr.id ORDER BY crr.round_id), '{}') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.round_id IS NOT NULL AND crr.registered_at IS NOT NULL AND cp.source <> 'self_joined' AND (crr.waiting_since IS NOT NULL OR EXISTS (SELECT 1 FROM competition_participant_round held WHERE held.participant_id = cp.id AND held.round_id = crr.round_id))) AS chosen
FROM competition_participant cp
WHERE cp.competition_id = :eventId AND cp.deleted_at IS NULL
ORDER BY cp.id
SQL, ['eventId' => self::EVENT]);
        $people = [];

        foreach ($rows as $row) {
            $people[$row['id']] = new SequencePerson(
                id: $row['id'],
                playerId: $row['player_id'],
                name: $row['name'],
                isTheirOwnRow: $row['source'] === 'self_joined',
                isOnTheEventsWaitlist: $row['registration_status'] === 'waitlisted',
                places: self::byRoundId($row['places']),
                asked: array_keys(self::byRoundId($row['asked'])),
                payments: $row['payments'],
                isPaidForTheEvent: $row['registration_status'] === 'paid',
                chosen: array_keys(self::byRoundId($row['chosen'])),
                isHere: $row['is_here'],
            );
        }

        return $people;
    }

    /**
     * @param list<string> $participantIds
     *
     * @return list<string> what the pages name before they are given up (RoundPayment::$id)
     */
    private function paymentIds(array $participantIds): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT id FROM competition_round_registration WHERE paid_at IS NOT NULL AND participant_id IN (:ids)', ['ids' => $participantIds], ['ids' => ArrayParameterType::STRING]);

        return $ids;
    }

    /**
     * @return array<string, null|string>
     */
    private static function byRoundId(string $json): array
    {
        $rounds = [];

        foreach ((array) json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $roundId => $value) {
            $rounds[(string) $roundId] = is_string($value) ? $value : null;
        }

        return $rounds;
    }

    /**
     * @param array<string, SequencePerson> $people
     *
     * @return array<string, string> row => who it is
     */
    private static function peopleIn(array $people, string $roundId): array
    {
        return array_map(static fn (SequencePerson $person): string => $person->key(), array_filter($people, static fn (SequencePerson $person): bool => array_key_exists($roundId, $person->places)));
    }

    /**
     * @param array<string, SequencePerson> $people
     *
     * @return array<string, string> row => who it is
     */
    private static function waitingFor(array $people, string $roundId): array
    {
        return array_map(static fn (SequencePerson $person): string => $person->key(), array_filter($people, static fn (SequencePerson $person): bool => in_array($roundId, $person->waits(), true)));
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $from
     *
     * @return T
     */
    private function oneOf(array $from): mixed
    {
        return $from[$this->number(0, count($from) - 1)];
    }

    private function number(int $from, int $to): int
    {
        return $this->random?->getInt($from, $to) ?? $from;
    }

    private function tell(string $what): string
    {
        $rounds = static fn (array $ids): string => implode('+', array_map(static fn (int|string $id): string => self::ROUNDS[$id] ?? 'another round', $ids)) ?: '-';
        $now = array_map(
            static fn (SequencePerson $person): string => sprintf('  %s (%s)%s%s: in %s, asked for %s, %d payments', $person->name, array_search($person->playerId, self::PLAYERS, true) ?: 'nobody', $person->isOnTheEventsWaitlist ? ', on the event\'s waitlist' : '', $person->isPaidForTheEvent ? ', paid for the event' : '', $rounds(array_keys($person->places)), $rounds($person->asked), $person->payments),
            array_values($this->people()),
        );

        return $what . "\nThe steps:\n  " . implode("\n  ", $this->story) . "\nNow:\n" . implode("\n", $now);
    }
}
