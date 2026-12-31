<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet;

use SpeedPuzzling\Web\Entity\ParticipantSheetChangeReceipt;
use SpeedPuzzling\Web\Message\TakeBackTeammateWish;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetTeamWish;
use SpeedPuzzling\Web\Results\SheetChangeOutcome;
use SpeedPuzzling\Web\Results\SheetWarning;
use SpeedPuzzling\Web\Tests\MessageHandler\TeammateWishTestCase;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\TeamWishState;

/**
 * The organisers' yes and no to somebody asked for on a free place of a pair or team, in the participants sheet
 * (docs/features/competitions-management/registration.md "Own questions").
 */
final class AnswerTeamWishTest extends TeammateWishTestCase
{
    private const string PERSON = '018d0005-0000-0000-0000-0000000000d1';
    private const string IN_TEAM = 'team:' . self::TEAM;
    private const string OTHER_TEAM = '018d0005-0000-0000-0000-0000000000d2';

    public function testAYesPutsATypedNameInAndTheUndoAsksAgain(): void
    {
        $this->aTeam(size: 4);
        $this->asks(self::ADMIN, 'Alex Rowe');
        // The other one typed the same: one yes answers both
        $this->asks(self::FAVORITES, 'Alex  rowe');
        $wish = $this->idOfWish();
        self::assertSame(['Alex Rowe', 'Alex rowe'], $this->inTheSheet());
        $version = $this->version();

        self::assertSame(['applied', 'applied', 'applied'], $this->changes(
            SheetChange::newParticipant(self::PERSON, 'Alex Rowe', null, null),
            SheetChange::place(self::PERSON, self::SECOND, 'out', self::IN_TEAM),
            SheetChange::teamWish($wish, 'waiting', 'added', self::PERSON),
        ));
        self::assertNotSame($version, $this->version());
        self::assertSame([], $this->inTheSheet());
        self::assertSame([], $this->read(self::ADMIN));
        self::assertSame(['unchanged'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'added', self::PERSON)));

        // The page's undo of the yes
        self::assertSame(['applied', 'applied'], $this->changes(
            SheetChange::place(self::PERSON, self::SECOND, self::IN_TEAM, 'out'),
            SheetChange::remove(self::PERSON),
        ));
        self::assertSame(['Alex Rowe', 'Alex rowe'], $this->inTheSheet());
        self::assertSame([['Alex Rowe', false], [null, false]], $this->read(self::ADMIN));
    }

    public function testAYesToAnAccountLinksIt(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);

        self::assertSame(['applied', 'applied', 'applied', 'applied'], $this->changes(
            SheetChange::newParticipant(self::PERSON, self::NAME, null, null),
            SheetChange::player(self::PERSON, null, self::REGULAR),
            SheetChange::place(self::PERSON, self::SECOND, 'out', self::IN_TEAM),
            SheetChange::teamWish($this->idOfWish(), 'waiting', 'added', self::PERSON),
        ));
        self::assertSame([], $this->inTheSheet());
        self::assertSame(self::PERSON, $this->rowOf(self::REGULAR));
    }

    public function testANoStaysAndClosesNothingForThePerson(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $wish = $this->idOfWish();
        $version = $this->version();

        self::assertSame(['applied'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'declined', null)));
        self::assertNotSame($version, $this->version());
        self::assertSame([], $this->inTheSheet());
        self::assertSame([[self::NAME, true]], $this->read(self::ADMIN));
        self::assertSame(['unchanged'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'declined', null)));
        // Never undone
        self::assertSame(['conflict:changed_meanwhile'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'added', $this->rowOf(self::ADMIN))));

        // Alone, and put in by hand
        $this->choose(self::REGULAR, [self::SECOND]);
        self::assertSame(['applied'], $this->changes(SheetChange::place($this->rowOf(self::REGULAR), self::SECOND, 'in', self::IN_TEAM)));
    }

    public function testAYesWhenThePlaceWasTakenMeanwhile(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, 'Alex Rowe');
        $this->choose(self::REGULAR, [self::SECOND]);
        $this->puts(self::REGULAR);

        $outcomes = $this->sheetOutcomes(
            SheetChange::newParticipant(self::PERSON, 'Alex Rowe', null, null),
            SheetChange::place(self::PERSON, self::SECOND, 'out', self::IN_TEAM),
            SheetChange::teamWish($this->idOfWish(), 'waiting', 'added', self::PERSON),
        );
        self::assertSame(['skipped', 'skipped', 'refused:wish_team_full'], self::words($outcomes));
        self::assertSame('registration_teammate.sheet.reason.wish_team_full', $outcomes[2]->messageKey());
        self::assertSame(['team' => 'Edge Pieces'], $outcomes[2]->parameters);
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Alex Rowe'"));
        self::assertCount(1, $this->inTheSheet());
    }

    /** Places left are why there is something to answer - said of a team they were taken from, not of the one they were asked for */
    public function testAYesDoesNotWarnThatPlacesAreLeft(): void
    {
        $this->aTeam(size: 5);
        $this->database->insert('competition_team', ['id' => self::OTHER_TEAM, 'round_id' => self::SECOND, 'name' => 'Corner Club']);
        $this->choose(self::REGULAR, [self::SECOND]);
        $regular = $this->rowOf(self::REGULAR);
        $this->listed('Kim Novak');
        self::assertSame(['applied', 'applied'], $this->changes(
            SheetChange::place($regular, self::SECOND, 'in', 'team:' . self::OTHER_TEAM),
            SheetChange::place(self::LISTED, self::SECOND, 'out', 'team:' . self::OTHER_TEAM),
        ));
        $this->asks(self::ADMIN, 'Alex Rowe');
        $wish = $this->idOfWish();

        self::assertSame([], $this->warnedTeams(
            SheetChange::newParticipant(self::PERSON, 'Alex Rowe', null, null),
            SheetChange::place(self::PERSON, self::SECOND, 'out', self::IN_TEAM),
            SheetChange::teamWish($wish, 'waiting', 'added', self::PERSON),
        ));

        $this->asks(self::ADMIN, self::NAME, self::REGULAR);
        $wish = $this->database->fetchOne('SELECT id FROM competition_team_wish WHERE player_id = ?', [self::REGULAR]);
        self::assertIsString($wish);
        self::assertSame([self::OTHER_TEAM], $this->warnedTeams(
            SheetChange::place($regular, self::SECOND, 'team:' . self::OTHER_TEAM, self::IN_TEAM),
            SheetChange::teamWish($wish, 'waiting', 'added', $regular),
        ));
        self::assertSame([self::TEAM], $this->warnedTeams(SheetChange::place($regular, self::SECOND, self::IN_TEAM, 'in')), 'Canary: by hand it is said');
    }

    public function testAYesHoldsOnlyWithSomebodyPutIn(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, 'Alex Rowe');
        $wish = $this->idOfWish();
        $this->choose(self::REGULAR, [self::SECOND]);

        self::assertSame(['refused:wish_nobody_added'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'added', null)));
        self::assertSame(['refused:wish_nobody_added'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'added', $this->rowOf(self::REGULAR))));
        self::assertSame(['refused:invalid_change'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'waiting', null)));

        $this->forget();
        $this->messageBus->dispatch(new TakeBackTeammateWish(self::EVENT, self::ADMIN, null, $wish));
        self::assertSame(['refused:wish_not_found'], $this->changes(SheetChange::teamWish($wish, 'waiting', 'declined', null)));
    }

    /** The undo of a deleted pair or team brings back who was in it, not whom they asked for */
    public function testTheUndoOfANewTeamKeepsItOnceSomebodyWasPutInWhomItsPeopleAskedFor(): void
    {
        $this->aTeam(size: 4);
        $this->asks(self::ADMIN, 'Alex Rowe');
        $this->changes(
            SheetChange::newParticipant(self::PERSON, 'Alex Rowe', null, null),
            SheetChange::place(self::PERSON, self::SECOND, 'out', self::IN_TEAM),
            SheetChange::teamWish($this->idOfWish(), 'waiting', 'added', self::PERSON),
        );
        $name = $this->database->fetchOne('SELECT name FROM competition_team WHERE id = ?', [self::TEAM]);
        self::assertIsString($name);

        self::assertSame(['skipped', 'skipped', 'conflict:changed_meanwhile'], $this->changes(
            ...array_map(static fn (string $member): SheetChange => SheetChange::place($member, self::SECOND, self::IN_TEAM, 'in'), [$this->rowOf(self::ADMIN), $this->rowOf(self::FAVORITES)]),
            ...[SheetChange::takeBackNewTeam(self::TEAM, $name, noTable: true)],
        ));
        self::assertSame(3, $this->number("SELECT COUNT(*) FROM competition_participant_round WHERE team_id = '" . self::TEAM . "'"));
        self::assertSame([], $this->inTheSheet(), 'The yes stands');
    }

    public function testADeletedTeamTakesItsWishesAlong(): void
    {
        $this->aTeam(size: 4);
        $this->asks(self::ADMIN, 'Alex Rowe');
        $members = [$this->rowOf(self::ADMIN), $this->rowOf(self::FAVORITES)];

        self::assertSame(['applied', 'applied', 'applied'], $this->changes(
            ...array_map(static fn (string $member): SheetChange => SheetChange::place($member, self::SECOND, self::IN_TEAM, 'in'), $members),
            ...[SheetChange::deleteTeam(self::TEAM)],
        ));
        self::assertSame(['applied', 'applied', 'applied'], $this->changes(
            SheetChange::newTeam(self::TEAM, self::SECOND, 'Edge Pieces'),
            ...array_map(static fn (string $member): SheetChange => SheetChange::place($member, self::SECOND, 'in', self::IN_TEAM), $members),
        ));
        self::assertSame([], $this->inTheSheet());
        self::assertSame([], $this->read(self::ADMIN));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM competition_team_wish'));
    }

    public function testTheReceiptOfAnAnswerHasNoName(): void
    {
        $this->aTeam();
        $this->asks(self::ADMIN, 'Alex Rowe');
        $this->changes(SheetChange::teamWish($this->idOfWish(), 'waiting', 'declined', null));

        $this->forget();
        $receipts = self::getContainer()->get('doctrine.orm.entity_manager')->getRepository(ParticipantSheetChangeReceipt::class)->findAll();
        $kept = json_encode(array_map(static fn (ParticipantSheetChangeReceipt $receipt): array => [$receipt->changes, $receipt->outcomes], $receipts), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('teamWish', $kept);
        self::assertStringNotContainsString('Alex', $kept);
    }

    /**
     * @return list<string>
     */
    private function inTheSheet(): array
    {
        $waiting = array_filter(
            self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, self::ADMIN)->wishes,
            static fn (ParticipantsSheetTeamWish $wish): bool => $wish->state === TeamWishState::Waiting,
        );

        return array_values(array_map(static fn (ParticipantsSheetTeamWish $wish): string => $wish->name, $waiting));
    }

    private function version(): string
    {
        return self::getContainer()->get(GetParticipantsSheetVersion::class)->ofCompetition(self::EVENT);
    }

    /**
     * @return list<string>
     */
    private function changes(SheetChange ...$changes): array
    {
        return self::words($this->sheetOutcomes(...$changes));
    }

    /**
     * @return list<null|string> the pairs and teams whose number of people is said to be off
     */
    private function warnedTeams(SheetChange ...$changes): array
    {
        $this->forget();
        $applied = $this->sheet(...$changes);
        self::assertInstanceOf(AppliedParticipantSheetChanges::class, $applied);
        self::assertSame([], array_diff(self::words($applied->groups[0]->changes), ['applied']));

        return array_column(array_filter($applied->groups[0]->warnings, static fn (SheetWarning $warning): bool => $warning->code === SheetWarning::TEAM_SIZE_OFF), 'teamId');
    }

    /**
     * @return list<SheetChangeOutcome>
     */
    private function sheetOutcomes(SheetChange ...$changes): array
    {
        $this->forget();
        $applied = $this->sheet(...$changes);
        self::assertInstanceOf(AppliedParticipantSheetChanges::class, $applied);

        return $applied->groups[0]->changes;
    }

    /**
     * @param list<SheetChangeOutcome> $outcomes
     *
     * @return list<string>
     */
    private static function words(array $outcomes): array
    {
        return array_map(static fn (SheetChangeOutcome $outcome): string => $outcome->status->value . ($outcome->reason !== null ? ':' . $outcome->reason : ''), $outcomes);
    }
}
