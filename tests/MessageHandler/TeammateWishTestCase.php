<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\AskForTeammate;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Results\TeammateWish;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;

/** A team with ADMIN and FAVORITES in it, REGULAR (NAME) is asked for */
abstract class TeammateWishTestCase extends RoundRegistrationTestCase
{
    protected const string NAME = PlayerFixture::PLAYER_REGULAR_NAME;
    protected const string TEAM = '018d0005-0000-0000-0000-0000000000c1';

    protected function aTeam(int $size = 3): void
    {
        $this->byRound();
        $this->database->executeStatement("UPDATE competition_round SET category = 'team', team_size = ? WHERE id = ?", [$size, self::SECOND]);
        $this->forget();
        $this->messageBus->dispatch(new AddRegistrationQuestion(self::EVENT, Uuid::uuid7(), RegistrationQuestionKind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [self::SECOND])));
        $this->database->insert('competition_team', ['id' => self::TEAM, 'round_id' => self::SECOND, 'name' => 'Edge Pieces']);

        foreach ([self::ADMIN, self::FAVORITES] as $playerId) {
            $this->choose($playerId, [self::SECOND]);
            $this->puts($playerId);
        }
    }

    protected function hasRoomFor(int $size): void
    {
        $this->database->executeStatement('UPDATE competition_round SET team_size = ? WHERE id = ?', [$size, self::SECOND]);
    }

    protected function puts(string $playerId): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE participant_id = ? AND round_id = ?', [self::TEAM, $this->rowOf($playerId), self::SECOND]);
    }

    protected function asks(string $playerId, string $name, null|string $picked = null): void
    {
        $this->forget();
        $this->messageBus->dispatch(new AskForTeammate(self::EVENT, $playerId, null, self::SECOND, $name, $picked));
    }

    /**
     * @return list<array{null|string, bool}> name, declined - as the person reads them
     *
     * @phpstan-impure
     */
    protected function read(string $playerId): array
    {
        $teams = self::getContainer()->get(GetPersonsTeams::class)->ofPlayer(self::EVENT, $playerId);

        return array_map(static fn (TeammateWish $wish): array => [$wish->name, $wish->isDeclined], $teams[self::SECOND]->wishes ?? []);
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    protected function wishes(): array
    {
        return array_map(
            static fn (array $row): array => [$row['name'], $row['player_id']],
            $this->database->fetchAllAssociative('SELECT name, player_id FROM competition_team_wish ORDER BY asked_at, id'),
        );
    }

    protected function idOfWish(): string
    {
        $id = $this->database->fetchOne('SELECT id FROM competition_team_wish ORDER BY asked_at, id LIMIT 1');
        self::assertIsString($id);

        return $id;
    }

    protected function number(string $sql): int
    {
        $number = $this->database->fetchOne($sql);
        self::assertIsInt($number);

        return $number;
    }

    protected function forget(): void
    {
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }
}
