<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingWhoIsWho;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingWait;

final class RankingWhoIsWhoTest extends TestCase
{
    private const string ONE = 'person-1';
    private const string TWO = 'person-2';

    public function testTheSameAccountIsTheSamePersonWhateverTheName(): void
    {
        $who = new RankingWhoIsWho();
        $who->addPerson(self::ONE, 'account-a');
        $who->belongs(self::ONE, self::line('Robin Vale', 'spring', playerId: 'account-a'));

        $answer = $who->of(self::line('Robin Marsh', 'autumn', playerId: 'account-a', country: 'de'));

        self::assertSame(self::ONE, $answer->personId);
        self::assertSame(RankingMatch::Account, $answer->match);
    }

    public function testTwoAccountsAreNeverOnePerson(): void
    {
        $who = new RankingWhoIsWho();
        $who->addPerson(self::ONE, 'account-a');
        $who->belongs(self::ONE, self::line('Robin Vale', 'spring', playerId: 'account-a'));

        self::assertTrue($who->of(self::line('Robin Vale', 'autumn', playerId: 'account-b'))->isNew());
    }

    public function testAFullNameWithNothingAgainstItIsJoinedAndMarked(): void
    {
        $who = self::knowing(self::line('Robin Vale', 'spring', country: 'cz'));

        $answer = $who->of(self::line('ROBIN  Vale', 'autumn'));

        self::assertSame(self::ONE, $answer->personId);
        self::assertSame(RankingMatch::Name, $answer->match);
        // An initial is enough
        self::assertSame(RankingMatch::Name, self::knowing(self::line('Robin V.', 'spring'))->of(self::line('Robin V.', 'autumn'))->match);
    }

    public function testAFirstNameAloneIsNeverJoinedByItself(): void
    {
        $answer = self::knowing(self::line('Anna', 'spring'))->of(self::line('Anna', 'autumn'));

        self::assertNull($answer->personId);
        self::assertSame(RankingWait::FirstNameOnly, $answer->wait);
        self::assertSame(self::ONE, $answer->likelyPersonId);
    }

    public function testAnotherCountryOrEmailWaits(): void
    {
        $who = self::knowing(self::line('Robin Vale', 'spring', country: 'cz', email: 'robin@example.com'));

        self::assertSame(RankingWait::OtherCountry, $who->of(self::line('Robin Vale', 'autumn', country: 'de'))->wait);
        self::assertSame(RankingWait::OtherContact, $who->of(self::line('Robin Vale', 'autumn', email: 'other@example.com'))->wait);
        // Not known on one side = nothing against it
        self::assertSame(RankingMatch::Name, $who->of(self::line('Robin Vale', 'autumn'))->match);
    }

    public function testTheSameEmailOrTicketJoinsAlsoASharedOrShortName(): void
    {
        $who = new RankingWhoIsWho(['robin vale' => true, 'anna' => true]);
        $who->belongs(self::ONE, self::line('Robin Vale', 'spring', email: 'robin@example.com'));
        $who->belongs(self::TWO, self::line('Robin Vale', 'spring', scope: 'other', email: 'second@example.com'));
        $who->belongs('person-3', self::line('Anna', 'spring', ticket: 'ticket-77'));

        self::assertSame(self::TWO, $who->of(self::line('Robin Vale', 'autumn', email: 'second@example.com'))->personId);
        self::assertSame(RankingMatch::Contact, $who->of(self::line('Robin Vale', 'autumn', email: 'robin@example.com'))->match);
        self::assertSame('person-3', $who->of(self::line('Anna', 'autumn', ticket: 'ticket-77'))->personId);
        // One e-mail of a family: another name is another person
        self::assertTrue($who->of(self::line('Kim Vale', 'autumn', email: 'robin@example.com'))->isNew());
    }

    public function testOneNameTwiceInOneEventIsTwoPeopleAndWaitsFromThenOn(): void
    {
        $first = self::line('Robin Vale', 'spring', scope: 'a');
        $second = self::line('Robin Vale', 'spring', scope: 'b');
        $who = new RankingWhoIsWho();
        $who->see($first);
        $who->see($second);

        self::assertSame(['robin vale'], $who->newlyShared());
        self::assertTrue($who->of($first)->isNew());
        $who->belongs(self::ONE, $first);
        self::assertTrue($who->of($second)->isNew());
        $who->belongs(self::TWO, $second);

        $next = $who->of(self::line('Robin Vale', 'autumn'));
        self::assertSame(RankingWait::SharedName, $next->wait);
        self::assertNotNull($next->likelyPersonId);
        // The same participant in another round of the event is known all the same
        self::assertSame(RankingMatch::SameEntry, $who->of(self::line('Robin Vale', 'spring', scope: 'b'))->match);
    }

    public function testWhoeverHasAnAccountAndTwoOfOneNameInOneEventAreAskedFirst(): void
    {
        $lines = [
            'winter' => self::line('Robin Vale', 'a winter'),
            'spring b' => self::line('Robin Vale', 'spring', scope: 'b'),
            'spring a' => self::line('Robin Vale', 'spring', scope: 'a'),
            'account' => self::line('Robin Vale', 'summer', playerId: 'account-a'),
        ];

        self::assertSame(['account', 'spring a', 'spring b', 'winter'], array_keys(RankingWhoIsWho::inOrder($lines)));
    }

    public function testTheSameAccountTwiceInOneEventIsNoProofOfTwoPeople(): void
    {
        $who = new RankingWhoIsWho();
        $who->see(self::line('Robin Vale', 'spring', scope: 'a', playerId: 'account-a'));
        $who->see(self::line('Robin Vale', 'spring', scope: 'b', playerId: 'account-a'));

        self::assertSame([], $who->newlyShared());
    }

    public function testTwoRoundsAtTheSameTimeAreTwoPeople(): void
    {
        $who = new RankingWhoIsWho();
        $here = self::line('Robin Vale', 'north', from: 1000, until: 2000);
        $who->see($here);
        $who->see(self::line('Robin Vale', 'south', from: 2000, until: 3000));
        self::assertSame([], $who->newlyShared());

        $there = self::line('Robin Vale', 'east', from: 1500, until: 2500);
        $who->see($there);
        self::assertSame(['robin vale'], $who->newlyShared());

        $who->belongs(self::ONE, $here);
        self::assertTrue($who->of($there)->isNew());
    }

    public function testTheOrganisersAnswerComesFirst(): void
    {
        $who = new RankingWhoIsWho(['robin vale' => true], ['spot-9' => self::TWO, RankingWhoIsWho::nameScope('anna') => 'person-3']);
        $who->belongs(self::ONE, self::line('Robin Vale', 'spring'));
        $who->belongs(self::TWO, self::line('Robin Vale', 'spring', scope: 'other'));
        $who->belongs('person-3', self::line('Anna', 'spring'));

        self::assertSame(self::TWO, $who->of(self::line('Robin Vale', 'autumn', scope: 'spot-9'))->personId);
        // The name itself was answered, so the next event is known too
        self::assertSame(RankingMatch::Organiser, $who->of(self::line('Anna', 'autumn'))->match);
        // An answer never puts two accounts together
        $who->addPerson(self::TWO, 'account-a');
        self::assertTrue($who->of(self::line('Robin Vale', 'autumn', scope: 'spot-9', playerId: 'account-b'))->isNew());
    }

    private static function knowing(RankingEvidence $line): RankingWhoIsWho
    {
        $who = new RankingWhoIsWho();
        $who->see($line);
        $who->belongs(self::ONE, $line);

        return $who;
    }

    private static function line(string $name, string $event, null|string $scope = null, null|string $playerId = null, null|string $country = null, null|string $email = null, null|string $ticket = null, null|int $from = null, null|int $until = null): RankingEvidence
    {
        return new RankingEvidence($event . $scope . $name, $scope ?? $event . '-' . $name, $name, ParticipantNameKey::of($name), $event, $playerId, $country, $email, $ticket, $from, $until);
    }
}
