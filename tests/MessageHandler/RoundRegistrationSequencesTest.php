<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\CancelGuestRegistration;
use SpeedPuzzling\Web\Message\ChangeGuestRegistration;
use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\ConfirmGuestRegistration;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\RequestGuestRegistration;
use SpeedPuzzling\Web\Message\UndoParticipantCheckIn;
use SpeedPuzzling\Web\Message\UnmarkParticipantPaid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * Orders of steps nobody thought of: the real messages in fixed-seed sequences on one event, and after every step the
 * promises of docs/features/competitions-management/registration.md "What always holds". A failure prints the sequence.
 *
 * @phpstan-type Row array{id: string, player: null|string, name: string, status: null|string, places: list<string>, waits: list<string>, paid: list<string>, chosen: list<string>}
 * @phpstan-type Step array{0: string, 1: null|object|\Closure(): void, 2?: list<string>}
 */
final class RoundRegistrationSequencesTest extends RoundRegistrationTestCase
{
    private const int STEPS = 40;
    private const array PLAYERS = ['Ann' => PlayerFixture::PLAYER_REGULAR, 'Ben' => PlayerFixture::PLAYER_ADMIN, 'Cid' => PlayerFixture::PLAYER_WITH_FAVORITES, 'Dee' => PlayerFixture::PLAYER_WITH_STRIPE];
    private const array NAMES = ['Robin' => '018d0005-0000-0000-0000-0000000000b1', 'Kira' => '018d0005-0000-0000-0000-0000000000b2', 'Finn' => '018d0005-0000-0000-0000-0000000000b3'];
    private const array GUESTS = ['Gia', 'Hal'];
    private const array GUEST_SEEDS = [1, 2, 3, 4, 5];
    private const string EXTRA = '018d0005-0000-0000-0000-0000000000a4';
    private const array ROUNDS = [self::FIRST => 'First', self::SECOND => 'Second', self::EXTRA => 'Extra'];
    // One place in the first round, two in the second; the third comes and goes without a limit
    private const array CAPACITY = [self::FIRST => 1, self::SECOND => 2];

    private null|Randomizer $random = null;
    /** @var list<string> */
    private array $story = [];
    private bool $isByRound = false;
    private bool $hasExtra = false;
    private bool $takesGuests = false;

    /**
     * @return iterable<string, array{int, bool}> seed, people without an account register too
     */
    public static function provideSeeds(): iterable
    {
        foreach ([3, 6, 9, 16, 29, 38, 47, 51, 68, 192] as $seed) {
            yield 'seed ' . $seed => [$seed, false];
        }

        foreach (self::GUEST_SEEDS as $seed) {
            yield 'guests, seed ' . $seed => [$seed, true];
        }
    }

    #[DataProvider('provideSeeds')]
    public function testWhateverTheOrderNothingIsLostAndNobodyIsTwice(int $seed, bool $takesGuests): void
    {
        $this->takesGuests = $takesGuests;
        $this->random = new Randomizer(new Mt19937($seed));

        foreach (self::NAMES as $name => $id) {
            $this->database->insert('competition_participant', ['id' => $id, 'competition_id' => self::EVENT, 'name' => $name . ' Listed', 'source' => 'imported', 'claim_token' => 'Sequence' . $name . 'Token']);
        }

        $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::NAMES['Robin'], 'round_id' => self::SECOND]);
        $this->switchTo($this->number(0, 1) === 1);
        $before = $this->people();

        for ($i = 0; $i < self::STEPS; $i++) {
            // The container's own clock (config/services_test.php), new with every kernel
            self::getContainer()->get(ClockInterface::class)->sleep(60);
            [$said, $message] = $step = $this->nextStep($before);

            if ($message === null) {
                continue;
            }

            $wasByRound = $this->isByRound;
            $refused = $this->play($message);
            $this->story[] = $said . ($refused !== null ? ' - refused: ' . $refused : '');
            $after = $this->people();

            if ($refused !== null) {
                self::assertEquals($before, $after, $this->tell('A refused step changed something'));

                continue;
            }

            $this->check($before, $after, $step[2] ?? [], $wasByRound);
            $before = $after;
        }
    }

    /**
     * @param array<string, Row> $before
     * @param array<string, Row> $after
     * @param list<string> $may what the step is allowed to do: 'pay-' take back a payment, 'wait-' end a wait,
     *     'round-' = a payment may go with its round, 'self' = a person's own step, under the limits
     */
    private function check(array $before, array $after, array $may, bool $wasByRound): void
    {
        // Nobody has two places, or a place and a wait, in one round - on however many rows
        $held = [];

        foreach ($after as $id => $row) {
            foreach ([...$row['places'], ...$row['waits']] as $round) {
                $key = ($row['player'] ?? $row['id']) . ' ' . $round;
                self::assertArrayNotHasKey($key, $held, $this->tell($row['name'] . ' is twice in ' . $round));
                $held[$key] = true;
            }

            // Whoever let go of a name on the organiser's list left nothing of their own there (a paid one after "Not me" is
            // the organiser's to sort out)
            $isLetGo = $this->isByRound && $row['player'] === null && ($before[$id]['player'] ?? null) !== null;
            self::assertTrue($isLetGo === false || array_diff($row['chosen'], $row['paid']) === [], $this->tell($row['name'] . ' still has what somebody chose'));

            if ($this->isByRound) {
                self::assertFalse($row['status'] === 'waitlisted' && $row['places'] !== [], $this->tell($row['name'] . ' is on the event\'s waitlist and has a place in a round'));
            }

            self::assertTrue($this->isByRound || $row['waits'] === [], $this->tell($row['name'] . ' waits for a round nobody chooses'));
        }

        // A "paid" goes only by an explicit yes or by the organiser taking exactly it back
        if (in_array('round-', $may, true)) {
            // ... or with its round, when the person has a place in another one
            foreach ($before as $id => $row) {
                self::assertTrue($row['paid'] === [] || ($after[$id]['paid'] ?? []) !== [] || ($after[$id]['status'] ?? '') === 'paid' || ($after[$id]['places'] ?? []) !== [], $this->tell('What ' . $row['name'] . ' paid is lost'));
            }
        } elseif (in_array('pay-', $may, true) === false) {
            $isApart = $this->isByRound && $wasByRound;
            self::assertGreaterThanOrEqual(self::payments($before, $isApart), self::payments($after, $isApart), $this->tell('A payment is lost'));
        }

        // A wait ends with a place, or by a step that says so
        if ($this->isByRound && $wasByRound && in_array('wait-', $may, true) === false) {
            foreach ($before as $id => $row) {
                foreach ($row['waits'] as $round) {
                    $person = $row['player'] ?? $id;
                    self::assertTrue(
                        array_any($after, static fn (array $now, string $nowId): bool => ($now['player'] ?? $nowId) === $person && in_array($round, [...$now['places'], ...$now['waits']], true)),
                        $this->tell($row['name'] . ' waits for ' . $round . ' no more'),
                    );
                }
            }
        }

        // The person's own step passes nobody waiting and takes no place that is not there
        if ($this->isByRound && in_array('self', $may, true)) {
            foreach (self::CAPACITY as $roundId => $capacity) {
                $round = self::ROUNDS[$roundId];
                // A name somebody let go of keeps the place the organiser gave it
                $new = array_diff_key(array_diff(self::peopleIn($after, 'places', $round), self::peopleIn($before, 'places', $round)), self::peopleIn($before, 'places', $round));

                if ($new !== []) {
                    // Everybody waiting has a place kept for them
                    $waiting = array_intersect(self::peopleIn($before, 'waits', $round), self::peopleIn($after, 'waits', $round));
                    self::assertLessThanOrEqual($capacity, count(self::peopleIn($after, 'places', $round)) + count($waiting), $this->tell('Somebody new passes the people waiting for ' . $round . ', or it has more people than places'));
                }
            }
        }
    }

    /**
     * @param array<string, Row> $people
     *
     * @return Step what is done in words, the message (null = nothing to do now), what it may do
     */
    private function nextStep(array $people): array
    {
        [$who, $playerId] = $this->oneOf(array_map(static fn (string $name, string $id): array => [$name, $id], array_keys(self::PLAYERS), array_values(self::PLAYERS)));
        $own = array_filter($people, static fn (array $row): bool => $row['player'] === $playerId);
        $row = $people !== [] ? $this->oneOf(array_values($people)) : null;
        $listed = $this->oneOf(array_keys(self::NAMES));
        $listedId = self::NAMES[$listed];
        $releases = $this->number(0, 1) === 1;
        $yes = $releases ? ' (yes to a paid one)' : '';
        $rounds = array_keys(array_filter(self::ROUNDS, fn (string $name, string $id): bool => $id !== self::EXTRA || $this->hasExtra, ARRAY_FILTER_USE_BOTH));
        $roundId = $this->oneOf($rounds);
        $round = self::ROUNDS[$roundId];
        $some = array_values(array_filter($rounds, fn (): bool => $this->number(0, 1) === 1));
        $names = static fn (array $ids): string => $ids === [] ? $round : implode(' + ', array_intersect_key(self::ROUNDS, array_flip($ids)));
        $pays = $releases ? ['pay-'] : [];

        return match ($this->number(1, $this->takesGuests ? 27 : 22)) {
            1, 2, 3, 4 => $this->isByRound
                ? [$who . ' chooses ' . $names($some), new ChooseRegistrationRounds(self::EVENT, $playerId, $some !== [] ? $some : [$roundId]), ['self']]
                : [$who . ' registers', new JoinCompetition(self::EVENT, $playerId), []],
            5, 6 => [$who . ' gives back ' . $names($some) . $yes, $this->isByRound && $some !== [] ? new ChooseRegistrationRounds(self::EVENT, $playerId, [], $some, releasePaid: $releases) : null, ['self', 'wait-', ...$pays]],
            7 => [$who . ' does not go', $own !== [] ? new LeaveCompetition(self::EVENT, $playerId) : null, ['wait-', 'pay-']],
            8 => [$who . ' is not on the list, chooses ' . $round . $yes, $this->isByRound ? new ChooseRegistrationRounds(self::EVENT, $playerId, [$roundId], releasePaid: $releases, notOnTheList: true) : null, ['self', 'wait-', ...$pays]],
            9 => [$who . ' picks ' . $listed . $yes, new JoinCompetition(self::EVENT, $playerId, $listedId, $releases), ['wait-', ...$pays]],
            10 => [$who . ' opens the link of ' . $listed . $yes, new ClaimParticipantByToken(self::EVENT, 'Sequence' . $listed . 'Token', $playerId, switch: true, releasesOwnRegistration: $releases), ['wait-', ...$pays]],
            11 => [$who . ' accepts the invitation as ' . $listed, $this->invitation($listedId, $playerId), $this->isByRound ? [] : ['pay-']],
            12 => [$who . ' says "Not me"', isset($people[$listedId]) && $people[$listedId]['player'] === $playerId ? new LeaveCompetition(self::EVENT, $playerId, $listedId) : null, ['wait-']],
            13, 14 => $this->organiser($row, $roundId, [RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlace, RoundRegistrationAction::GivePlaceAndMarkPaid]),
            15, 16 => $this->organiser($row, $roundId, [RoundRegistrationAction::MarkPaid, RoundRegistrationAction::MarkPaid, RoundRegistrationAction::UnmarkPaid]),
            17 => $this->organiser($row, $roundId, [RoundRegistrationAction::CheckIn, RoundRegistrationAction::UndoCheckIn]),
            18, 19 => $this->sheet($row, $roundId, $rounds),
            20 => [$listed . ' is removed from the list or comes back', $this->removal($listedId, $people), ['wait-', 'pay-']],
            21 => [$this->isByRound ? 'the choice is switched off' : 'the choice is switched on', fn () => $this->switchTo($this->isByRound === false), []],
            23, 24, 25, 26, 27 => $this->guest($this->oneOf(self::GUESTS), $who, $playerId, $some, $roundId, $releases),
            default => $this->hasExtra
                ? ['Extra is deleted', new DeleteCompetitionRound(self::EXTRA, self::EVENT), ['wait-', 'round-']]
                : ['Extra is added', new AddCompetitionRound(Uuid::fromString(self::EXTRA), self::EVENT, 'Extra', 60, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('+62 days'), 'Europe/Prague', null, null), []],
        };
    }

    /**
     * Somebody without an account: registers and confirms, changes their rounds or cancels by the link, or an account takes
     * the registration over
     *
     * @param list<string> $some
     *
     * @return Step
     */
    private function guest(string $guest, string $who, string $playerId, array $some, string $roundId, bool $releases): array
    {
        $rounds = $some !== [] ? $some : [$roundId];
        $names = implode(' + ', array_intersect_key(self::ROUNDS, array_flip($rounds)));
        $yes = $releases ? ' (yes to a paid one)' : '';
        $pays = $releases ? ['pay-'] : [];
        $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE name = ?', [$guest]);

        if (is_string($id) === false) {
            return [$guest . ' registers without an account for ' . $names, function () use ($guest, $rounds): void {
                $this->messageBus->dispatch(new RequestGuestRegistration(self::EVENT, $guest, null, strtolower($guest) . '@example.com', 'en', $this->isByRound ? $rounds : []));
                $id = $this->database->fetchOne('SELECT id FROM guest_registration WHERE name = ?', [$guest]);
                self::assertIsString($id);
                $this->messageBus->dispatch(new ConfirmGuestRegistration(self::EVENT, $id));
            }, ['self']];
        }

        $token = $this->database->fetchOne('SELECT cp.claim_token FROM guest_registration gr INNER JOIN competition_participant cp ON cp.id = gr.participant_id WHERE gr.id = ?', [$id]);

        return match ($this->number(1, 6)) {
            1, 2 => [$guest . ' adds ' . $names, $this->isByRound ? new ChangeGuestRegistration(self::EVENT, $id, $guest, null, $rounds) : null, ['self']],
            3 => [$guest . ' gives back ' . $names . $yes, $this->isByRound ? new ChangeGuestRegistration(self::EVENT, $id, $guest, null, [], $rounds, releasePaid: $releases) : null, ['self', 'wait-', ...$pays]],
            4 => [$guest . ' cancels' . $yes, new CancelGuestRegistration(self::EVENT, $id, $releases), ['wait-', ...$pays]],
            default => [$who . ' connects the registration of ' . $guest . $yes, is_string($token) ? new ClaimParticipantByToken(self::EVENT, $token, $playerId, switch: true, releasesOwnRegistration: $releases) : null, ['wait-', ...$pays]],
        };
    }

    /**
     * @param null|Row $row
     * @param non-empty-list<RoundRegistrationAction> $actions
     *
     * @return Step
     */
    private function organiser(null|array $row, string $roundId, array $actions): array
    {
        $action = $this->oneOf($actions);
        $isForAll = $this->number(0, 1) === 1;

        if ($row === null) {
            return ['', null];
        }

        $may = $action === RoundRegistrationAction::UnmarkPaid ? ['pay-'] : [];

        if ($this->isByRound) {
            return [$action->value . ' ' . $row['name'] . ($isForAll ? '' : ' in ' . self::ROUNDS[$roundId]), new ManageRoundRegistration(self::EVENT, $row['id'], $action, $isForAll ? null : $roundId), $may];
        }

        return [$action->value . ' ' . $row['name'] . ' for the event', match ($action) {
            RoundRegistrationAction::MarkPaid, RoundRegistrationAction::GivePlaceAndMarkPaid => new MarkParticipantPaid(self::EVENT, $row['id'], promoteFromWaitlist: true),
            RoundRegistrationAction::UnmarkPaid => new UnmarkParticipantPaid(self::EVENT, $row['id']),
            RoundRegistrationAction::CheckIn => new CheckInParticipant(self::EVENT, $row['id']),
            RoundRegistrationAction::UndoCheckIn => new UndoParticipantCheckIn(self::EVENT, $row['id']),
            RoundRegistrationAction::GivePlace => null,
        }, $may];
    }

    /**
     * One person in or out of a round, or moved from one to another
     *
     * @param null|Row $row
     * @param non-empty-list<string> $rounds
     *
     * @return Step
     */
    private function sheet(null|array $row, string $roundId, array $rounds): array
    {
        $other = $this->oneOf($rounds);

        if ($row === null) {
            return ['', null];
        }

        $isIn = in_array(self::ROUNDS[$roundId], $row['places'], true);
        $change = SheetChange::place($row['id'], $roundId, $isIn ? 'in' : 'out', $isIn ? 'out' : 'in');
        $another = null;
        $said = 'the sheet: ' . $row['name'] . ($isIn ? ' out of ' : ' into ') . self::ROUNDS[$roundId];

        if ($isIn && $other !== $roundId && in_array(self::ROUNDS[$other], $row['places'], true) === false) {
            $another = SheetChange::place($row['id'], $other, 'out', 'in');
            $said .= ' and into ' . self::ROUNDS[$other];
        }

        return [$said, $this->sheetOf($change, $another), []];
    }

    /**
     * @param array<string, Row> $people
     */
    private function removal(string $participantId, array $people): ApplyParticipantSheetChanges
    {
        return $this->sheetOf(isset($people[$participantId]) ? SheetChange::remove($participantId) : SheetChange::restore($participantId));
    }

    private function sheetOf(SheetChange $change, null|SheetChange $another = null): ApplyParticipantSheetChanges
    {
        return new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()->toString(), [new SheetChangeGroup('g1', $another === null ? [$change] : [$change, $another])]);
    }

    /**
     * A partner named them in a round the row is in already (a pair's join form)
     */
    private function invitation(string $participantId, string $playerId): null|AnswerCompetitionJoinInvite
    {
        $entryId = $this->database->fetchOne('SELECT cpr.id FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cp.id = ? AND cp.deleted_at IS NULL ORDER BY cpr.round_id LIMIT 1', [$participantId]);

        if ($entryId === false) {
            return null;
        }

        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_join_invite', ['id' => $id, 'participant_round_id' => $entryId, 'invited_player_id' => $playerId, 'created_at' => TestClock::sqlParameter()]);

        return new AnswerCompetitionJoinInvite(self::EVENT, $id, $playerId, accept: true);
    }

    private function switchTo(bool $isByRound): void
    {
        $this->byRound([new RoundPlaces(self::FIRST, self::CAPACITY[self::FIRST], false), new RoundPlaces(self::SECOND, self::CAPACITY[self::SECOND], false)], capacity: 4, on: $isByRound, withoutAccount: $this->takesGuests);
        $this->isByRound = $isByRound;
    }

    /**
     * @return null|string why the site refused it
     */
    private function play(object $message): null|string
    {
        try {
            $message instanceof \Closure ? $message() : $this->messageBus->dispatch($message);
        } catch (\Throwable $refused) {
            while ($refused instanceof HandlerFailedException && $refused->getPrevious() !== null) {
                $refused = $refused->getPrevious();
            }

            if ($refused instanceof HttpExceptionInterface === false && str_starts_with($refused::class, 'SpeedPuzzling\Web\Exceptions\\') === false) {
                throw new \RuntimeException($this->tell('The last step after these failed'), previous: $refused);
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

        return null;
    }

    /**
     * @return array<string, Row> everybody on the list as the database holds them
     */
    private function people(): array
    {
        /** @var list<array{id: string, player_id: null|string, name: string, registration_status: null|string, places: string, waits: string, paid: string, chosen: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cp.id, cp.player_id, cp.name, cp.registration_status,
    (SELECT COALESCE(json_agg(cpr.round_id ORDER BY cpr.round_id), '[]') FROM competition_participant_round cpr WHERE cpr.participant_id = cp.id) AS places,
    (SELECT COALESCE(json_agg(crr.round_id ORDER BY crr.round_id), '[]') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.status = 'waitlisted' AND NOT EXISTS (SELECT 1 FROM competition_participant_round held WHERE held.participant_id = cp.id AND held.round_id = crr.round_id)) AS waits,
    (SELECT COALESCE(json_agg(crr.round_id ORDER BY crr.round_id), '[]') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.status = 'paid') AS paid,
    (SELECT COALESCE(json_agg(crr.round_id ORDER BY crr.round_id), '[]') FROM competition_round_registration crr WHERE crr.participant_id = cp.id AND crr.status IS NOT NULL AND crr.registered_at IS NOT NULL AND cp.source <> 'self_joined') AS chosen
FROM competition_participant cp
WHERE cp.competition_id = :eventId AND cp.deleted_at IS NULL
ORDER BY cp.id
SQL, ['eventId' => self::EVENT]);
        $people = [];

        foreach ($rows as $row) {
            $people[$row['id']] = [
                'id' => $row['id'],
                'player' => $row['player_id'],
                'name' => (array_search($row['player_id'], self::PLAYERS, true) ?: 'nobody') . ' as ' . $row['name'],
                'status' => $row['registration_status'],
                'places' => self::roundNames($row['places']),
                'waits' => self::roundNames($row['waits']),
                'paid' => self::roundNames($row['paid']),
                'chosen' => self::roundNames($row['chosen']),
            ];
        }

        return $people;
    }

    /**
     * @return list<string>
     */
    private static function roundNames(string $json): array
    {
        $ids = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($ids);

        return array_values(array_map(static fn (mixed $id): string => self::ROUNDS[is_string($id) ? $id : ''] ?? 'another round', $ids));
    }

    /**
     * @param array<string, Row> $people
     * @param bool $isApart paid for the event is a payment besides those of the rounds - not one that sums them up
     */
    private static function payments(array $people, bool $isApart): int
    {
        return array_sum(array_map(static fn (array $row): int => count($row['paid']) + ($row['status'] === 'paid' && ($isApart || $row['paid'] === []) ? 1 : 0), $people));
    }

    /**
     * @param array<string, Row> $people
     * @param 'places'|'waits' $what
     *
     * @return array<string, string> row => its player, or the row itself when it is nobody's
     */
    private static function peopleIn(array $people, string $what, string $round): array
    {
        $in = array_filter($people, static fn (array $row): bool => in_array($round, $row[$what], true));

        return array_map(static fn (array $row): string => $row['player'] ?? $row['id'], $in);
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
        $now = array_map(
            static fn (array $row): string => sprintf('  %s: %s, in %s, waits for %s, paid %s', $row['name'], $row['status'] ?? '-', implode('+', $row['places']) ?: '-', implode('+', $row['waits']) ?: '-', implode('+', $row['paid']) ?: '-'),
            array_values($this->people()),
        );

        return $what . "\nThe steps:\n  " . implode("\n  ", $this->story) . "\nNow:\n" . implode("\n", $now);
    }
}
