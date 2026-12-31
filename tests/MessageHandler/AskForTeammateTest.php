<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\TeammateWishRefused;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\DeclineBeingNamed;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\TakeBackTeammateWish;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\TeammateWishRefusal;

/**
 * "Add" on a free place of a pair or team (docs/features/competitions-management/registration.md "Own questions"): the organisers decide,
 * nobody is put in here. A team of three with ADMIN and FAVORITES in it, REGULAR (John Doe) is asked for.
 */
final class AskForTeammateTest extends TeammateWishTestCase
{
    public function testOneIsAskedForAndOnlyWhoeverAskedReadsTheName(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);

        self::assertSame([[self::NAME, false]], $this->read(self::ADMIN));
        self::assertSame([[null, false]], $this->read(self::FAVORITES));
        self::assertSame([[self::NAME, self::REGULAR]], $this->wishes());
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE team_id = \'' . self::TEAM . "'"), 'Nobody is in it yet');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM notification WHERE target_competition_participant_id IS NOT NULL AND player_id = '" . self::REGULAR . "'"));

        // Asked for twice by the same one: still one
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        self::assertCount(1, $this->wishes());

        // The only free place - the answer is the same for the right name, or it would tell whom the other one asked for
        $this->assertNotAsked(TeammateWishRefusal::AllAskedFor, self::FAVORITES, 'Alex Rowe');
        $this->assertNotAsked(TeammateWishRefusal::AllAskedFor, self::FAVORITES, self::NAME, self::REGULAR);

        // Not theirs to take back
        $wish = $this->idOfWish();
        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::FAVORITES, null, $wish));
        self::assertCount(1, $this->wishes());
        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::ADMIN, null, $wish));
        self::assertSame([], $this->wishes());
        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::ADMIN, null, $wish));
    }

    public function testTheSameTypedNameIsOneWishOfWhoeverAsked(): void
    {
        $this->aTeam(size: 6);
        $this->asks(self::ADMIN, ' Alex Rowe ');
        $this->asks(self::ADMIN, 'alex rowe');
        self::assertSame([['Alex Rowe', null]], $this->wishes());

        // Similar is somebody else
        $this->asks(self::ADMIN, 'Alex Rowes');
        self::assertCount(2, $this->wishes());

        // Of somebody else it takes a place like any other name: with places left, their number would tell
        $this->asks(self::FAVORITES, 'Alex Rowe');
        self::assertCount(3, $this->wishes());
    }

    public function testTheSameNameTypedAndPickedIsOneWish(): void
    {
        $this->aTeam(size: 6);
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $this->asks(self::ADMIN, mb_strtoupper(self::NAME));
        self::assertSame([[self::NAME, self::REGULAR]], $this->wishes(), 'Typed again, the account stays');

        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::ADMIN, null, $this->idOfWish()));
        $this->asks(self::ADMIN, self::NAME);
        self::assertSame([[self::NAME, null]], $this->wishes());
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        self::assertSame([[self::NAME, self::REGULAR]], $this->wishes(), 'Picked the second time');

        // Two accounts of one name are two people
        $this->database->executeStatement('UPDATE player SET name = ? WHERE id = ?', [self::NAME, self::FAVORITES]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = ?', [$this->rowOf(self::FAVORITES)]);
        $this->asks(self::ADMIN, self::NAME, self::FAVORITES);
        self::assertSame([[self::NAME, self::REGULAR], [self::NAME, self::FAVORITES]], $this->wishes());
    }

    public function testAnAccountTheOrganisersRefusedDoesNotComeBackByItsTypedName(): void
    {
        $this->aTeam(size: 6);
        $this->asks(self::ADMIN, self::NAME);
        $typed = $this->idOfWish();
        $this->database->executeStatement('UPDATE competition_team_wish SET name = ? WHERE id = ?', ['Somebody else', $typed]);
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $this->database->executeStatement('UPDATE competition_team_wish SET declined_at = asked_at WHERE id <> ?', [$typed]);
        $this->database->executeStatement('UPDATE competition_team_wish SET name = ? WHERE id = ?', [self::NAME, $typed]);

        $this->assertNotAsked(TeammateWishRefusal::Declined, self::ADMIN, self::NAME, self::REGULAR);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_team_wish WHERE player_id IS NULL'));
    }

    /**
     * The search offers somebody who blocked the one who asks, as every page shows them. What is answered, and what the page shows after it,
     * is the same for everybody picked: a block, a private profile and "This is not me" are never told.
     */
    public function testTheAnswerNeverTellsWhetherTheAccountWasKept(): void
    {
        $this->aTeam(size: 6);
        $this->choose(self::REGULAR, [self::SECOND]);
        $asRegular = "UPDATE competition_team_wish SET player_id = '" . self::REGULAR . "'";
        $befores = [
            'nobody asked for' => [],
            'typed before' => ["UPDATE competition_team_wish SET player_id = NULL"],
            'another account of that name' => ["UPDATE competition_team_wish SET player_id = '" . PlayerFixture::PLAYER_WITH_STRIPE . "'"],
            'picked before' => [$asRegular],
            'not added by the organisers' => [$asRegular, 'UPDATE competition_team_wish SET declined_at = asked_at'],
            'in it already' => [],
        ];
        $kinds = [
            'offered' => [],
            'blocked' => ["INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), '" . self::REGULAR . "', '" . self::ADMIN . "', " . TestClock::SQL_NOW . ", 'self')"],
            'private' => ["UPDATE player SET is_private = true WHERE id = '" . self::REGULAR . "'"],
            'not me' => ["INSERT INTO competition_registration_name_declined (id, competition_id, named_by_id, player_id, declined_at) VALUES (gen_uuid_v7(), '" . self::EVENT . "', '" . self::ADMIN . "', '" . self::REGULAR . "', " . TestClock::SQL_NOW . ')'],
        ];
        $answers = [];
        $kept = [];

        foreach ($befores as $before => $made) {
            foreach ($kinds as $kind => $is) {
                foreach (['DELETE FROM competition_team_wish', 'DELETE FROM user_block', 'DELETE FROM competition_registration_name_declined', "UPDATE player SET is_private = false WHERE id = '" . self::REGULAR . "'"] as $sql) {
                    $this->database->executeStatement($sql);
                }

                $this->database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = ?', [$this->rowOf(self::REGULAR)]);
                $before === 'in it already' && $this->puts(self::REGULAR);
                $made !== [] && $this->asks(self::ADMIN, self::NAME);

                foreach ([...$made, ...$is] as $sql) {
                    $this->database->executeStatement($sql);
                }

                // And once more
                $answers[$before][$kind] = [$this->answerAboutRegular(), $this->answerAboutRegular()];
                $kept[$before][$kind] = $this->number("SELECT COUNT(*) FROM competition_team_wish WHERE player_id = '" . self::REGULAR . "'");
            }

            self::assertSame(array_fill_keys(array_keys($kinds), array_first($answers[$before])), $answers[$before], $before);
        }

        self::assertSame(['offered' => 1, 'blocked' => 0, 'private' => 0, 'not me' => 0], $kept['nobody asked for'], 'Canary: only one of them is kept');
        self::assertCount(1, (array) $answers['typed before']['blocked'][1]);
        self::assertCount(2, (array) $answers['another account of that name']['blocked'][1]);
        self::assertSame(TeammateWishRefusal::Declined, $answers['not added by the organisers']['blocked'][1]);
        self::assertSame(TeammateWishRefusal::AlreadyIn, $answers['in it already']['blocked'][1]);
    }

    /**
     * Refused ones too - so picked after that they are asked for again, where before they were refused. Accepted: a person's own word weighs
     * more than the same answer in a case that needs all three (registration.md "Asked for on a free place").
     */
    public function testNotMeTakesTheAccountOffEveryWishOfWhoeverAskedAlsoTheRefusedOnes(): void
    {
        $this->aTeam(size: 6);
        $people = Uuid::uuid7();
        $this->messageBus->dispatch(new AddRegistrationQuestion(self::EVENT, $people, RegistrationQuestionKind::People, new RegistrationQuestionDraft('Who with?', maxPeople: 2)));
        $this->forget();
        $this->messageBus->dispatch(new ChangeRegistrationAnswers(
            self::EVENT,
            self::ADMIN,
            new RegistrationOwnAnswers([$people->toString() => new RegistrationOwnAnswer(people: [new RegistrationNamedPerson(self::NAME, self::REGULAR)])]),
            new RegistrationOwnAnswers([$people->toString() => new RegistrationOwnAnswer()]),
        ));
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $refused = $this->idOfWish();
        $this->database->executeStatement('UPDATE competition_team_wish SET declined_at = asked_at');
        $this->asks(self::ADMIN, 'Johnny');
        $this->database->executeStatement('UPDATE competition_team_wish SET player_id = ? WHERE id <> ?', [self::REGULAR, $refused]);
        $this->asks(self::FAVORITES, self::NAME, self::REGULAR);
        self::assertSame([[self::NAME, self::REGULAR], ['Johnny', self::REGULAR], [self::NAME, self::REGULAR]], $this->wishes(), 'Canary: refused, waiting, and of somebody else');

        $this->forget();
        $this->messageBus->dispatch(new DeclineBeingNamed(self::EVENT, self::REGULAR, $this->rowOf(self::ADMIN)));
        self::assertSame([[self::NAME, null], ['Johnny', null], [self::NAME, self::REGULAR]], $this->wishes(), 'It was said to one of them');
        self::assertSame([[self::NAME, true], ['Johnny', false], [null, false]], $this->read(self::ADMIN), 'Whoever asked reads the same as before');

        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        self::assertSame([self::NAME, null], $this->wishes()[3]);
    }

    public function testAnAccountStaysOnlyWhenItWasOfferedByTheseWords(): void
    {
        $this->aTeam(size: 6);
        $this->asks(self::ADMIN, 'Somebody else', self::REGULAR);

        $this->database->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ?, 'self')", [Uuid::uuid7()->toString(), self::REGULAR, self::ADMIN, $this->now()->format('Y-m-d H:i:s')]);
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);

        // "This is not me" to that asker alone
        $this->database->executeStatement('DELETE FROM user_block');
        $this->database->insert('competition_registration_name_declined', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'named_by_id' => self::FAVORITES, 'player_id' => self::REGULAR, 'declined_at' => $this->now()->format('Y-m-d H:i:s')]);
        $this->asks(self::FAVORITES, 'JOHN DOE', self::REGULAR);

        self::assertSame([['Somebody else', null], [self::NAME, null], ['JOHN DOE', null]], $this->wishes());
    }

    public function testWhatIsRefused(): void
    {
        $this->aTeam(size: 4);
        $this->assertNotAsked(TeammateWishRefusal::NameMissing, self::ADMIN, '  ');
        $this->assertNotAsked(TeammateWishRefusal::NameTooLong, self::ADMIN, str_repeat('a', 101));
        $this->assertNotAsked(TeammateWishRefusal::NotInTeam, self::REGULAR, 'Alex Rowe');

        // The organisers put them in meanwhile
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->puts(self::REGULAR);
        $this->assertNotAsked(TeammateWishRefusal::AlreadyIn, self::ADMIN, self::NAME, self::REGULAR);

        // Or somebody else on the last place
        $this->hasRoomFor(3);
        $this->assertNotAsked(TeammateWishRefusal::Taken, self::ADMIN, 'Alex Rowe');

        $this->hasRoomFor(4);
        $this->startsAt(self::SECOND, '-1 hour');
        $this->assertNotAsked(TeammateWishRefusal::Closed, self::ADMIN, 'Alex Rowe');
        $this->startsAt(self::SECOND, '+61 days');
        $this->database->executeStatement('UPDATE competition_registration_question SET put_aside_at = ?', [$this->now()->format('Y-m-d H:i:s')]);
        $this->assertNotAsked(TeammateWishRefusal::Closed, self::ADMIN, 'Alex Rowe');
        self::assertSame([], $this->wishes());
    }

    public function testAfterANoTheSameAccountIsRefusedAndAnybodyElseIsAskedForAtOnce(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $this->database->executeStatement('UPDATE competition_team_wish SET declined_at = asked_at');

        self::assertSame([[self::NAME, true]], $this->read(self::ADMIN));
        self::assertSame([], $this->read(self::FAVORITES), 'Nothing of it for the others');
        $this->assertNotAsked(TeammateWishRefusal::Declined, self::ADMIN, self::NAME, self::REGULAR);

        // Not theirs to undo
        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::ADMIN, null, $this->idOfWish()));
        self::assertCount(1, $this->wishes());

        $this->asks(self::ADMIN, 'Alex Rowe');
        self::assertSame([[self::NAME, true], ['Alex Rowe', false]], $this->read(self::ADMIN));

        // The other one is not told of the no: only that the place is asked for
        $this->assertNotAsked(TeammateWishRefusal::AllAskedFor, self::FAVORITES, self::NAME, self::REGULAR);

        // Nothing stands in the way of the person: they register, and are put in by hand
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->puts(self::REGULAR);
        self::assertSame([[null, false]], $this->read(self::REGULAR), 'The other wish, and never that they were asked for or refused themselves');
    }

    public function testItIsOverWhenWhoeverAskedLeavesOrThePersonIsIn(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertCount(1, $this->read(self::FAVORITES), 'Canary: registered is not in it yet');
        $this->puts(self::REGULAR);
        self::assertSame([], $this->read(self::FAVORITES));

        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::REGULAR)]);
        self::assertCount(1, $this->read(self::FAVORITES), 'Canary: taken out again');
        $this->messageBus->dispatch(new LeaveCompetition(self::EVENT, self::ADMIN));
        self::assertSame([], $this->read(self::FAVORITES));
    }

    public function testItGoesWithEitherAccountAndSixtyDaysAfterTheEvent(): void
    {
        $this->aTeam(size: 5);
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $this->asks(self::ADMIN, 'Alex Rowe');
        $this->asks(self::FAVORITES, 'Kim Novak');

        $this->forget();
        $this->messageBus->dispatch(new DeletePlayer(self::REGULAR));
        self::assertSame([['Alex Rowe', null], ['Kim Novak', null]], $this->wishes());
        $this->forget();
        $this->messageBus->dispatch(new DeletePlayer(self::FAVORITES));
        self::assertSame([['Alex Rowe', null]], $this->wishes());

        foreach ([59 => 1, 62 => 0] as $daysAgo => $left) {
            $this->database->executeStatement('UPDATE competition SET date_from = ' . TestClock::SQL_TODAY . " - $daysAgo, date_to = NULL WHERE id = ?", [self::EVENT]);
            $this->forget();
            $this->messageBus->dispatch(new EraseParticipantEmails());
            self::assertCount($left, $this->wishes());
        }
    }

    /**
     * @return list<array{null|string, bool}>|TeammateWishRefusal what the page shows then, or why not
     *
     * @phpstan-impure
     */
    private function answerAboutRegular(): array|TeammateWishRefusal
    {
        try {
            $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        } catch (TeammateWishRefused $refused) {
            return $refused->refusal;
        }

        return $this->read(self::ADMIN);
    }

    private function assertNotAsked(TeammateWishRefusal $refusal, string $playerId, string $name, null|string $picked = null): void
    {
        try {
            $this->asks($playerId, $name, $picked);
        } catch (TeammateWishRefused $refused) {
            self::assertSame($refusal, $refused->refusal);

            return;
        }

        self::fail('Must be refused: ' . $refusal->value);
    }
}
